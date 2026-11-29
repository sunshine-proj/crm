<?php

namespace App\Service\Payments;

use App\Entity\BankStatementLine;
use App\Entity\Payout;
use App\Entity\PayoutLine;
use App\Repository\BankStatementLineRepository;
use App\Repository\OrderPaymentRepository;
use App\Repository\PayoutRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\FinancePostingService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Provider payouts: a paid payout is split into its balance transactions (charges, refunds, chargebacks, fees,
 * adjustments), the fees are put on their order payments, the payout is posted (bank debited with the payout, fees
 * as an expense, the clearing account credited with both), and it is matched to the bank statement line that
 * received it: by hand, or automatically when exactly one open line has the amount and currency within seven days.
 */
final class PayoutService
{
    public const MATCH_WINDOW_DAYS = 7;

    public function __construct(
        private readonly PayoutRepository $payouts,
        private readonly OrderPaymentRepository $payments,
        private readonly BankStatementLineRepository $bankLines,
        private readonly StripeClient $stripe,
        private readonly FinancePostingService $postings,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $object a Stripe payout */
    public function importStripe(array $object): Payout
    {
        $reference = (string) ($object['id'] ?? '');
        $existing = $this->payouts->findOneBy(['provider' => 'stripe', 'providerReference' => $reference]);
        if ($existing !== null) {
            return $existing;
        }
        $arrival = is_int($object['arrival_date'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($object['arrival_date'])->setTime(0, 0) : new \DateTimeImmutable('today');
        $payout = new Payout('stripe', $reference, (int) ($object['amount'] ?? 0), (string) ($object['currency'] ?? 'eur'), $arrival);
        $this->entityManager->persist($payout);
        foreach ($this->stripe->payoutTransactions($reference) as $transaction) {
            $type = (string) ($transaction['type'] ?? '');
            if ($type === 'payout') {
                continue;
            }
            $source = $transaction['source'] ?? null;
            $intent = is_array($source) ? ($source['payment_intent'] ?? null) : null;
            $payment = is_string($intent) ? $this->payments->findOneBy(['provider' => 'stripe', 'providerReference' => $intent]) : null;
            $kind = match (true) {
                in_array($type, ['charge', 'payment'], true) => 'charge',
                in_array($type, ['refund', 'payment_refund'], true) => 'refund',
                str_contains($type, 'dispute') || (($transaction['reporting_category'] ?? '') === 'dispute') => 'chargeback',
                in_array($type, ['stripe_fee', 'application_fee', 'tax_fee'], true) => 'fee',
                default => 'adjustment',
            };
            $fee = (int) ($transaction['fee'] ?? 0);
            $gross = (int) ($transaction['amount'] ?? 0);
            $net = (int) ($transaction['net'] ?? $gross - $fee);
            $this->entityManager->persist(new PayoutLine($payout, $kind, $payment, (string) ($transaction['id'] ?? ''), $gross, $fee, $net));
            // A fee is a cost: on charges it is the fee column, a fee transaction carries it as a negative amount.
            $cost = $kind === 'fee' ? -$gross : $fee;
            $payout->addFees($cost);
            $payment?->addFee($fee);
        }
        $this->entityManager->flush();
        $lines = self::postingLines($payout);
        if ($lines !== []) {
            $this->postings->post('provider_payout', (int) $payout->getId(), $payout->getArrivalDate(), $payout->getCurrency(), 'Payout '.$reference, $lines);
        }
        $this->autoMatch($payout);
        $this->entityManager->flush();

        return $payout;
    }

    /**
     * The payout's journal lines: the bank gets the payout (or pays it, when negative), the fees are an expense, and
     * the clearing account is cleared by both. Zero lines are left out.
     *
     * @return list<array{role: string, debit_minor: int, credit_minor: int, memo: string}>
     */
    public static function postingLines(Payout $payout): array
    {
        $signed = [
            ['cash', $payout->getAmountMinor(), 'Payout'],
            ['payment_fees', $payout->getFeesMinor(), 'Payment provider fees'],
            ['payment_clearing', -($payout->getAmountMinor() + $payout->getFeesMinor()), 'Cleared by the payout'],
        ];
        $lines = [];
        foreach ($signed as [$role, $amount, $memo]) {
            if ($amount !== 0) {
                $lines[] = ['role' => $role, 'debit_minor' => max(0, $amount), 'credit_minor' => max(0, -$amount), 'memo' => $memo];
            }
        }

        return $lines;
    }

    public function match(Payout $payout, BankStatementLine $line, string $actor): void
    {
        if ($payout->getBankLine() !== null) {
            throw new EcommerceRefused('This payout is already matched.');
        }
        if ($line->getAmountMinor() !== $payout->getAmountMinor() || $line->getCurrency() !== $payout->getCurrency()) {
            throw new EcommerceRefused('The statement line has a different amount or currency than the payout.');
        }
        EcommerceRefused::guard(static fn () => $line->matchTo(BankStatementLine::PROVIDER_PAYOUT, (int) $payout->getId(), $actor));
        $payout->matchTo($line);
        $this->entityManager->flush();
    }

    /** Matches the payout when exactly one open bank line fits. */
    public function autoMatch(Payout $payout): bool
    {
        if ($payout->getBankLine() !== null) {
            return true;
        }
        $candidates = $this->bankLines->findOpenCredits($payout->getCurrency(), $payout->getAmountMinor(), $payout->getArrivalDate()->modify('-'.self::MATCH_WINDOW_DAYS.' days'), $payout->getArrivalDate()->modify('+'.self::MATCH_WINDOW_DAYS.' days'));
        if (count($candidates) !== 1) {
            return false;
        }
        $candidates[0]->matchTo(BankStatementLine::PROVIDER_PAYOUT, (int) $payout->getId(), 'payout reconciliation (auto)');
        $payout->matchTo($candidates[0]);

        return true;
    }

    /** @return array{matched: int, left_open: int} */
    public function autoMatchAll(): array
    {
        $result = ['matched' => 0, 'left_open' => 0];
        foreach ($this->payouts->findBy(['bankLine' => null], ['id' => 'ASC']) as $payout) {
            $this->autoMatch($payout) ? ++$result['matched'] : ++$result['left_open'];
        }
        $this->entityManager->flush();

        return $result;
    }
}
