<?php

namespace App\Service\Payments;

use App\Entity\GiftCard;
use App\Entity\GiftCardTransaction;
use App\Entity\OnlineOrder;
use App\Entity\OrderPayment;
use App\Repository\GiftCardRepository;
use App\Repository\GiftCardTransactionRepository;
use App\Service\Ecommerce\EcommerceEvents;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\FinancePostingService;
use App\Service\InvoiceMoney;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Gift cards (module payments, setting `gift_cards`): issuing them when their order is paid or when finance sells one
 * by hand, finding a card by its code under a row lock, crediting refunds, expiry with the breakage posted as revenue,
 * cancelling, and the liability still owed. Spending a card is an order payment (PaymentService::redeemGiftCard()).
 *
 * Codes are 16 characters from an alphabet without look-alikes (80 bits). Only an HMAC of the normalised code is
 * stored, so a code cannot be read back: it is returned once when it is made, and a channel gets it through the
 * signed `gift_card.issued` webhook to pass on to its customer.
 *
 * Postings (skipped while accounting is off): a card sold in an order is booked by its invoice (gift card liability
 * instead of revenue); a card sold by hand debits cash (`gift_card_issue`); spending settles the receivable from the
 * liability; expiry moves the rest to revenue (`gift_card_expiry`); cancelling a card sold by hand pays it back from
 * cash (`gift_card_void`), while a card sold in an order is credited on its invoice.
 */
final class GiftCards
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private readonly string $key;

    public function __construct(
        private readonly GiftCardRepository $cards,
        private readonly GiftCardTransactionRepository $transactions,
        private readonly ModuleGate $modules,
        private readonly EcommerceEvents $events,
        private readonly FinancePostingService $postings,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
        #[Autowire('%kernel.secret%')] string $applicationSecret,
    ) {
        $this->key = hash_hmac('sha256', 'crm-gift-card-code-v1', $applicationSecret, true);
    }

    public function isEnabled(): bool
    {
        return $this->modules->isEnabled('payments') && $this->modules->setting('payments', 'gift_cards') === true;
    }

    public function hash(string $code): string
    {
        return hash_hmac('sha256', self::normalise($code), $this->key);
    }

    /** Upper case without spaces and dashes, so "abcd-efgh ..." finds the same card. */
    public static function normalise(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $code));
    }

    /** The card with this code, locked for the caller's transaction; null when there is none. */
    public function findForUpdate(string $code): ?GiftCard
    {
        $normalised = self::normalise($code);
        if (preg_match('/^['.self::ALPHABET.']{16}$/D', $normalised) !== 1) {
            return null;
        }
        $card = $this->cards->findOneBy(['codeHash' => $this->hash($normalised)]);
        if ($card !== null) {
            $this->entityManager->lock($card, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($card);
        }

        return $card;
    }

    public function find(string $code): ?GiftCard
    {
        $normalised = self::normalise($code);

        return preg_match('/^['.self::ALPHABET.']{16}$/D', $normalised) === 1 ? $this->cards->findOneBy(['codeHash' => $this->hash($normalised)]) : null;
    }

    /**
     * Issues the cards a paid gift card order bought: one per unit, worth the unit price. Runs once per order.
     *
     * @return list<array{card: GiftCard, code: string}>
     */
    public function issueForOrder(OnlineOrder $order, string $actor): array
    {
        if (!$order->isGiftCardSale() || $this->cards->count(['order' => $order]) > 0) {
            return [];
        }
        $issued = [];
        foreach ($order->getSalesOrder()->getItems() as $line) {
            for ($unit = 0; $unit < $line['quantity']; ++$unit) {
                if ($line['unit_price_minor'] < 1) {
                    continue;
                }
                $issued[] = $this->make($line['unit_price_minor'], $order->getCurrency(), 'order', $order, (string) $order->getExternalOrderId(), $actor, 'Sold in order '.$order->getExternalOrderId());
            }
        }
        $this->entityManager->flush();
        foreach ($issued as ['card' => $card, 'code' => $code]) {
            $this->announce($card, $code, $order);
        }
        $this->entityManager->persist(new \App\Entity\OnlineOrderEvent($order, 'gift_cards_issued', sprintf('Issued %d gift card(s): %s.', count($issued), implode(', ', array_map(fn (array $made): string => sprintf('…%s (%s)', $made['card']->getLastFour(), $this->money->formatMinor($made['card']->getInitialMinor())), $issued))), $actor));
        $this->auditLogger->info('Gift cards issued for an order.', ['online_order_id' => $order->getId(), 'cards' => array_map(static fn (array $made): ?int => $made['card']->getId(), $issued), 'actor' => $actor]);

        return $issued;
    }

    /**
     * Finance sells a card by hand (at a counter, or paid by bank transfer): the money is in cash, the card a liability.
     *
     * @return array{card: GiftCard, code: string}
     */
    public function issueManual(int $valueMinor, string $currency, ?\DateTimeImmutable $expiresOn, ?string $reference, string $actor): array
    {
        if (!$this->isEnabled()) {
            throw new EcommerceRefused('Gift cards are off; turn them on in the payments module settings.');
        }
        if ($valueMinor < 1 || $valueMinor > 100_000_000) {
            throw EcommerceRefused::invalid('The value is a positive amount up to 1 000 000.');
        }
        $today = new \DateTimeImmutable('today');
        if ($expiresOn !== null && $expiresOn < $today) {
            throw EcommerceRefused::invalid('The expiry date lies in the past.');
        }
        EcommerceRefused::guard(fn () => $this->postings->assertCanPost($today, ['cash', 'gift_card_liability']));

        return $this->entityManager->wrapInTransaction(function () use ($valueMinor, $currency, $expiresOn, $reference, $actor, $today): array {
            $made = $this->make($valueMinor, strtoupper($currency), 'manual', null, $reference, $actor, 'Sold by hand'.($reference !== null && trim($reference) !== '' ? ' ('.trim($reference).')' : ''), $expiresOn);
            $this->entityManager->flush();
            $card = $made['card'];
            $this->postings->post('gift_card_issue', (int) $card->getId(), $today, $card->getCurrency(), sprintf('Gift card …%s sold', $card->getLastFour()), [
                ['role' => 'cash', 'debit_minor' => $card->getInitialMinor(), 'credit_minor' => 0, 'memo' => 'Gift card sold'],
                ['role' => 'gift_card_liability', 'debit_minor' => 0, 'credit_minor' => $card->getInitialMinor(), 'memo' => 'Owed to the card holder'],
            ]);
            $this->auditLogger->info('Gift card issued by hand.', ['gift_card_id' => $card->getId(), 'actor' => $actor]);

            return $made;
        });
    }

    /** Spends from a locked card for an order payment. */
    public function debit(GiftCard $card, int $amountMinor, OrderPayment $payment, string $actor): void
    {
        EcommerceRefused::guard(static fn (): GiftCard => $card->debit($amountMinor, new \DateTimeImmutable()));
        $this->entityManager->persist(new GiftCardTransaction($card, 'redeem', -$amountMinor, $payment, 'Spent on order '.$payment->getOrder()->getExternalOrderId(), $actor));
    }

    /** A refunded gift card payment puts its money back on the card. */
    public function credit(OrderPayment $payment, int $amountMinor, string $reason, string $actor): void
    {
        $card = $payment->getGiftCard() ?? throw new \LogicException('A gift card payment names its card.');
        // Its own (possibly nested) transaction, so the row lock holds whichever path refunds.
        $this->entityManager->wrapInTransaction(function () use ($card, $amountMinor, $payment, $reason, $actor): void {
            $this->entityManager->lock($card, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($card);
            EcommerceRefused::guard(static fn (): GiftCard => $card->credit($amountMinor));
            $this->entityManager->persist(new GiftCardTransaction($card, 'refund', $amountMinor, $payment, 'Refund: '.$reason, $actor));
            $this->entityManager->flush();
        });
    }

    /**
     * Cancels a card and takes its balance off. A card sold by hand is paid back from cash here; for a card sold in an
     * order finance refunds that order's payment and credits its invoice (see PaymentService::requestRefund()).
     */
    public function void(GiftCard $card, string $reason, string $actor): GiftCard
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw EcommerceRefused::invalid('Give the reason for cancelling the gift card.');
        }
        $today = new \DateTimeImmutable('today');
        if ($card->getOrigin() === 'manual' && $card->getBalanceMinor() > 0) {
            EcommerceRefused::guard(fn () => $this->postings->assertCanPost($today, ['cash', 'gift_card_liability']));
        }

        return $this->entityManager->wrapInTransaction(function () use ($card, $reason, $actor, $today): GiftCard {
            $this->entityManager->lock($card, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($card);
            $written = EcommerceRefused::guard(static fn (): int => $card->void());
            if ($written > 0) {
                $transaction = new GiftCardTransaction($card, 'void', -$written, null, 'Cancelled: '.$reason, $actor);
                $this->entityManager->persist($transaction);
                $this->entityManager->flush();
                if ($card->getOrigin() === 'manual') {
                    $this->postings->post('gift_card_void', (int) $transaction->getId(), $today, $card->getCurrency(), sprintf('Gift card …%s cancelled', $card->getLastFour()), [
                        ['role' => 'gift_card_liability', 'debit_minor' => $written, 'credit_minor' => 0, 'memo' => 'No longer owed on the card'],
                        ['role' => 'cash', 'debit_minor' => 0, 'credit_minor' => $written, 'memo' => 'Paid back to the card holder'],
                    ]);
                }
            }
            if ($card->getOrder() !== null) {
                $this->entityManager->persist(new \App\Entity\OnlineOrderEvent($card->getOrder(), 'gift_card_voided', sprintf('Gift card …%s cancelled (%s): %s taken off.', $card->getLastFour(), $reason, $this->money->formatMinor($written)), $actor));
            }
            $this->entityManager->flush();
            $this->auditLogger->notice('Gift card cancelled.', ['gift_card_id' => $card->getId(), 'amount_minor' => $written, 'actor' => $actor]);

            return $card;
        });
    }

    /** Cancelling an unpaid-for or refunded gift card order cancels its cards, unless one was spent already. */
    public function voidForCancelledOrder(OnlineOrder $order, string $actor): void
    {
        $cards = $this->cards->findBy(['order' => $order]);
        foreach ($cards as $card) {
            if (!$card->isUnused() && $card->getStatus() !== 'voided') {
                throw new EcommerceRefused(sprintf('Gift card …%s of this order was spent already; the order cannot be cancelled.', $card->getLastFour()));
            }
        }
        foreach ($cards as $card) {
            if ($card->getStatus() !== 'voided') {
                $this->void($card, 'Order cancelled', $actor);
            }
        }
    }

    /** What the cards of a gift card order have had taken off by cancelling: the most its payments may refund. */
    public function voidedFor(OnlineOrder $order): int
    {
        $total = 0;
        foreach ($this->cards->findBy(['order' => $order]) as $card) {
            foreach ($this->transactions->findBy(['card' => $card, 'type' => 'void']) as $transaction) {
                $total -= $transaction->getAmountMinor();
            }
        }

        return $total;
    }

    /** A new code for a card whose code was lost; the old one stops working. */
    public function replaceCode(GiftCard $card, string $actor): string
    {
        $code = self::generate();
        EcommerceRefused::guard(fn (): GiftCard => $card->replaceCode($this->hash($code), substr($code, -4)));
        if ($card->getOrder() !== null) {
            $this->announce($card, $code, $card->getOrder());
        }
        $this->entityManager->flush();
        $this->auditLogger->notice('Gift card code replaced.', ['gift_card_id' => $card->getId(), 'actor' => $actor]);

        return $code;
    }

    /**
     * Expires cards past their date: the rest of the balance is written off to revenue (breakage). Safe to run often.
     *
     * @return int cards expired
     */
    public function expire(\DateTimeImmutable $today, string $actor = 'scheduled job'): int
    {
        if (!$this->modules->isEnabled('payments')) {
            return 0;
        }
        $due = $this->entityManager->createQueryBuilder()->select('card')->from(GiftCard::class, 'card')
            ->andWhere('card.status IN (:open)')->andWhere('card.expiresOn < :today')
            ->setParameter('open', ['active', 'disabled'])->setParameter('today', $today->setTime(0, 0), \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('card.id', 'ASC')->setMaxResults(500)->getQuery()->getResult();
        $count = 0;
        foreach ($due as $card) {
            try {
                $expired = $this->entityManager->wrapInTransaction(function () use ($card, $today, $actor): bool {
                    $this->entityManager->lock($card, LockMode::PESSIMISTIC_WRITE);
                    $this->entityManager->refresh($card);
                    if (!in_array($card->getStatus(), ['active', 'disabled'], true) || !$card->isExpiredOn($today)) {
                        return false;
                    }
                    $written = $card->expire();
                    if ($written > 0) {
                        $transaction = new GiftCardTransaction($card, 'expire', -$written, null, 'Expired on '.$card->getExpiresOn()?->format('Y-m-d'), $actor);
                        $this->entityManager->persist($transaction);
                        $this->entityManager->flush();
                        $this->postings->post('gift_card_expiry', (int) $transaction->getId(), $today, $card->getCurrency(), sprintf('Gift card …%s expired', $card->getLastFour()), [
                            ['role' => 'gift_card_liability', 'debit_minor' => $written, 'credit_minor' => 0, 'memo' => 'Unspent balance of an expired gift card'],
                            ['role' => 'revenue', 'debit_minor' => 0, 'credit_minor' => $written, 'memo' => 'Gift card breakage'],
                        ]);
                    }
                    $this->entityManager->flush();

                    return true;
                });
                $count += $expired ? 1 : 0;
            } catch (\DomainException $exception) {
                // An unmapped account or closed period: the card stays open and is tried again next run.
                $this->auditLogger->warning('Gift card could not expire yet.', ['gift_card_id' => $card->getId(), 'reason' => $exception->getMessage()]);
                if (!$this->entityManager->isOpen()) {
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * What is owed on gift cards, and how that compares with the ledger. The ledger lags the cards in three places:
     * cards sold in an order are booked by its invoice (not issued yet: not booked), cancelled cards of an invoiced
     * order are booked off by its credit note (not made yet: still booked), and spending is booked when the spending
     * order's invoice is settled (not yet: still booked).
     *
     * @return array<string, mixed>
     */
    public function liability(string $currency): array
    {
        $outstanding = 0;
        $notInvoiced = 0;
        $cards = 0;
        $voidedByOrder = [];
        foreach ($this->cards->findBy(['currency' => $currency]) as $card) {
            $outstanding += $card->getBalanceMinor();
            $cards += $card->getBalanceMinor() > 0 ? 1 : 0;
            $order = $card->getOrder();
            if ($order === null) {
                continue;
            }
            $voided = -array_sum(array_map(static fn (GiftCardTransaction $transaction): int => $transaction->getAmountMinor(), $this->transactions->findBy(['card' => $card, 'type' => 'void'])));
            if ($this->issuedInvoice($order) === null) {
                $notInvoiced += $card->getInitialMinor() - $voided;
            } else {
                $voidedByOrder[(int) $order->getId()] = ($voidedByOrder[(int) $order->getId()] ?? 0) + $voided;
            }
        }
        $notCredited = 0;
        foreach ($voidedByOrder as $orderId => $voided) {
            $invoice = $this->issuedInvoice($this->entityManager->find(OnlineOrder::class, $orderId));
            $credited = array_sum(array_map(static fn (\App\Entity\CreditNote $note): int => $note->getNetMinor(), $this->entityManager->getRepository(\App\Entity\CreditNote::class)->findBy(['invoice' => $invoice])));
            $notCredited += max(0, $voided - $credited);
        }
        $unsettled = 0;
        foreach ($this->entityManager->getRepository(OrderPayment::class)->findBy(['provider' => 'gift_card', 'currency' => $currency, 'settledPayment' => null]) as $payment) {
            $unsettled += $payment->netMinor();
        }
        $expected = $outstanding - $notInvoiced + $notCredited + $unsettled;
        $ledger = $this->ledgerBalance($currency);

        return [
            'currency' => $currency, 'cards_with_balance' => $cards, 'outstanding_minor' => $outstanding,
            'sold_not_invoiced_minor' => $notInvoiced, 'cancelled_not_credited_minor' => $notCredited, 'spent_not_settled_minor' => $unsettled,
            'expected_ledger_minor' => $expected, 'ledger_minor' => $ledger, 'difference_minor' => $ledger === null ? null : $ledger - $expected,
        ];
    }

    /** @return array{card: GiftCard, code: string} */
    private function make(int $valueMinor, string $currency, string $origin, ?OnlineOrder $order, ?string $reference, string $actor, string $note, ?\DateTimeImmutable $expiresOn = null): array
    {
        $months = (int) $this->modules->setting('payments', 'gift_card_validity_months');
        $expiresOn ??= $months > 0 ? new \DateTimeImmutable(sprintf('today +%d months', $months)) : null;
        do {
            $code = self::generate();
        } while ($this->cards->count(['codeHash' => $this->hash($code)]) > 0);
        $card = EcommerceRefused::guard(fn (): GiftCard => new GiftCard($this->hash($code), substr($code, -4), $currency, $valueMinor, $origin, $order, $reference, $expiresOn, $actor));
        $this->entityManager->persist($card);
        $this->entityManager->persist(new GiftCardTransaction($card, 'issue', $valueMinor, null, $note, $actor));

        return ['card' => $card, 'code' => $code];
    }

    private function announce(GiftCard $card, string $code, OnlineOrder $order): void
    {
        $this->events->publish($order->getChannel(), 'gift_card.issued', [
            'order_id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'gift_card_id' => $card->getId(),
            'code' => self::format($code), 'value' => $this->money->formatMinor($card->getInitialMinor()), 'balance' => $this->money->formatMinor($card->getBalanceMinor()),
            'currency' => $card->getCurrency(), 'expires_on' => $card->getExpiresOn()?->format('Y-m-d'),
        ]);
    }

    /** "ABCD-EFGH-JKLM-NPQR" */
    public static function format(string $code): string
    {
        return implode('-', str_split(self::normalise($code), 4));
    }

    private static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 16; ++$i) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    private function issuedInvoice(?OnlineOrder $order): ?\App\Entity\Invoice
    {
        $invoice = $order === null ? null : $this->entityManager->getRepository(\App\Entity\Invoice::class)->findOneBy(['salesOrder' => $order->getSalesOrder()]);

        return $invoice !== null && $invoice->getStatus() !== 'draft' ? $invoice : null;
    }

    private function ledgerBalance(string $currency): ?int
    {
        if (!$this->modules->isEnabled('accounting')) {
            return null;
        }
        $account = $this->postings->accountMappings()['gift_card_liability'] ?? null;
        if ($account === null) {
            return null;
        }

        $sums = $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(line.creditMinor), 0) AS credits', 'COALESCE(SUM(line.debitMinor), 0) AS debits')
            ->from(\App\Entity\JournalEntryLine::class, 'line')->join('line.entry', 'entry')
            ->andWhere('IDENTITY(line.account) = :account')->andWhere('entry.currency = :currency')
            ->setParameter('account', $account)->setParameter('currency', $currency)
            ->getQuery()->getSingleResult();

        return (int) $sums['credits'] - (int) $sums['debits'];
    }
}
