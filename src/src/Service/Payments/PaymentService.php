<?php

namespace App\Service\Payments;

use App\Entity\CreditNote;
use App\Entity\OnlineOrder;
use App\Entity\OrderPayment;
use App\Entity\Payment;
use App\Entity\PaymentDispute;
use App\Entity\PaymentRefund;
use App\Entity\ProviderEvent;
use App\Repository\OrderPaymentRepository;
use App\Repository\PaymentDisputeRepository;
use App\Repository\ProviderEventRepository;
use App\Service\Ecommerce\EcommerceEvents;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderInvoicing;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\FinancePostingService;
use App\Service\InvoiceMoney;
use App\Service\InvoiceSettlement;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Payments of online orders (module payments): card payments through Stripe payment intents created on the server,
 * captured at once or when the order has shipped (setting), bank transfer and cash on delivery recorded by hand,
 * refunds (above the limit only after a second, finance approval), disputes, and the provider's webhook events,
 * each processed once by its event id. Captured money settles the order's issued invoice as an ordinary Payment:
 * card money through the payment provider clearing account, manual payments through cash, gift cards from the gift
 * card liability. An order may be paid partly with gift cards and the rest by another method (`due()`).
 */
final class PaymentService
{
    public function __construct(
        private readonly OrderPaymentRepository $payments,
        private readonly ProviderEventRepository $providerEvents,
        private readonly PaymentDisputeRepository $disputes,
        private readonly StripeClient $stripe,
        private readonly PayoutService $payouts,
        private readonly OnlineOrderService $orders,
        private readonly OnlineOrderInvoicing $invoicing,
        private readonly InvoiceSettlement $settlement,
        private readonly FinancePostingService $postings,
        private readonly EcommerceEvents $events,
        private readonly InvoiceMoney $money,
        private readonly ModuleGate $modules,
        private readonly GiftCards $giftCards,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->modules->isEnabled('payments');
    }

    /** What is left to pay on the order: its total less money captured and not refunded (gift cards spent on it). */
    public function due(OnlineOrder $order): int
    {
        $paid = 0;
        foreach ($this->payments->findBy(['order' => $order]) as $payment) {
            if (in_array($payment->getStatus(), ['captured', 'refunded', 'disputed'], true)) {
                $paid += $payment->netMinor();
            }
        }

        return max(0, $order->getTotalMinor() - $paid);
    }

    public function findGiftCard(string $code): ?\App\Entity\GiftCard
    {
        return $this->giftCards->find($code);
    }

    public function acceptsGiftCards(): bool
    {
        return $this->isEnabled() && $this->giftCards->isEnabled();
    }

    /**
     * Pays the order, or part of it, from a gift card: as much of what is due as the card holds. The card row is
     * locked, so two orders cannot spend the same balance. Open payments for the old amount are cancelled; the rest is
     * paid by another method afterwards. When the card covers everything the order is paid.
     *
     * @return array{payment: OrderPayment, amount_minor: int, due_minor: int, balance_minor: int}
     */
    public function redeemGiftCard(OnlineOrder $order, mixed $code, string $actor): array
    {
        if (!$this->acceptsGiftCards()) {
            throw new EcommerceRefused('Gift cards are not accepted.');
        }
        if ($order->isGiftCardSale()) {
            throw EcommerceRefused::invalid('Gift cards cannot pay for gift cards.');
        }
        if (!is_string($code) || trim($code) === '') {
            throw EcommerceRefused::invalid('Give the gift card code.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($order, $code, $actor): array {
            $this->entityManager->lock($order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            if ($order->isCancelled() || $order->getPaymentStatus() === 'paid') {
                throw new EcommerceRefused('This order is cancelled or paid already.');
            }
            $card = $this->giftCards->findForUpdate($code);
            if ($card === null) {
                $this->auditLogger->warning('Unknown gift card code tried.', ['online_order_id' => $order->getId(), 'actor' => $actor]);

                throw EcommerceRefused::invalid('This gift card code is not valid.');
            }
            $refusal = $card->refusal(new \DateTimeImmutable());
            if ($refusal !== null || $card->getCurrency() !== $order->getCurrency()) {
                throw EcommerceRefused::invalid($refusal ?? sprintf('This gift card is in %s; the order is in %s.', $card->getCurrency(), $order->getCurrency()));
            }
            $due = $this->due($order);
            if ($due < 1) {
                throw new EcommerceRefused('Nothing is left to pay on this order.');
            }
            $amount = min($card->getBalanceMinor(), $due);
            foreach ($this->payments->findBy(['order' => $order]) as $existing) {
                if ($existing->isOpen()) {
                    $existing->getProvider() === 'stripe' ? $this->cancelIntent($existing) : $existing->cancel();
                }
            }
            $payment = (new OrderPayment($order, 'gift_card', sprintf('GC%d-%d-%d', $card->getId(), $order->getId(), $this->payments->count(['order' => $order]) + 1), $amount))->fromGiftCard($card);
            $this->entityManager->persist($payment);
            $this->entityManager->flush();
            $this->giftCards->debit($card, $amount, $payment, $actor);
            $payment->capture($amount, 'gift_card', new \DateTimeImmutable());
            $this->orders->event($order, 'payment_captured', sprintf('%s %s paid with gift card …%s%s.', $this->money->formatMinor($amount), $order->getCurrency(), $card->getLastFour(), $amount < $due ? sprintf('; %s still to pay', $this->money->formatMinor($due - $amount)) : ''), $actor);
            $this->entityManager->flush();
            if ($amount === $due) {
                $this->orders->markPaid($order, $payment->getProviderReference(), null, $actor);
            }
            $this->settle($order, $actor);
            $this->entityManager->flush();
            $this->auditLogger->info('Gift card spent on an order.', ['online_order_id' => $order->getId(), 'gift_card_id' => $card->getId(), 'amount_minor' => $amount, 'actor' => $actor]);

            return ['payment' => $payment, 'amount_minor' => $amount, 'due_minor' => $due - $amount, 'balance_minor' => $card->getBalanceMinor()];
        });
    }

    /** @return list<string> methods a storefront may offer now */
    public function methods(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        return array_values(array_filter([
            $this->stripe->isConfigured() ? 'card' : null,
            $this->modules->setting('payments', 'bank_transfer') === true ? 'bank_transfer' : null,
            $this->modules->setting('payments', 'cash_on_delivery') === true ? 'cash_on_delivery' : null,
        ]));
    }

    /**
     * Starts paying an order: a Stripe payment intent for card (its client secret goes to the shopper's browser only),
     * or an open manual payment with instructions.
     *
     * @return array{method: string, client_secret?: string, publishable_key?: ?string, instructions?: string}
     */
    public function start(OnlineOrder $order, string $method, string $actor): array
    {
        if (!in_array($method, $this->methods(), true)) {
            throw EcommerceRefused::invalid(sprintf('Payment method must be one of: %s.', implode(', ', $this->methods()) ?: 'none (payments are not set up)'));
        }
        if ($order->isCancelled() || $order->getPaymentStatus() === 'paid') {
            throw new EcommerceRefused('This order is cancelled or paid already.');
        }
        $due = $this->due($order);
        if ($due < 1) {
            throw new EcommerceRefused('Nothing is left to pay on this order.');
        }
        foreach ($this->payments->findBy(['order' => $order]) as $existing) {
            if ($existing->isOpen()) {
                $existing->getProvider() === 'stripe' ? $this->cancelIntent($existing) : $existing->cancel();
            }
        }
        if ($method === 'card') {
            $intent = $this->stripe->createPaymentIntent($due, $order->getCurrency(), $this->modules->setting('payments', 'capture_on_shipment') === true, ['order_id' => (string) $order->getId(), 'order_number' => (string) $order->getSalesOrder()->getDocumentNumber()], sprintf('order-%d-intent-%d', $order->getId(), $this->payments->count(['order' => $order])));
            $payment = new OrderPayment($order, 'stripe', (string) ($intent['id'] ?? ''), $due);
            $this->entityManager->persist($payment);
            $this->orders->event($order, 'payment_started', sprintf('Card payment of %s %s started (%s).', $this->money->formatMinor($due), $order->getCurrency(), $payment->getProviderReference()), $actor);
            $this->entityManager->flush();

            return ['method' => 'card', 'client_secret' => (string) ($intent['client_secret'] ?? ''), 'publishable_key' => $this->stripe->publishableKey()];
        }
        $provider = $method === 'bank_transfer' ? 'bank_transfer' : 'cash_on_delivery';
        $reference = (string) $order->getSalesOrder()->getDocumentNumber();
        $payment = new OrderPayment($order, $provider, $reference.'-'.($this->payments->count(['order' => $order]) + 1), $due);
        $this->entityManager->persist($payment);
        $this->orders->event($order, 'payment_started', $provider === 'bank_transfer' ? 'Waiting for the bank transfer.' : 'To be paid in cash on delivery.', $actor);
        $this->entityManager->flush();
        $instructions = $provider === 'bank_transfer'
            ? sprintf('Transfer %s %s with reference %s. %s', $this->money->formatMinor($due), $order->getCurrency(), $reference, (string) $this->organizationPaymentInstructions())
            : sprintf('Pay %s %s in cash when the parcel arrives.', $this->money->formatMinor($due), $order->getCurrency());

        return ['method' => $method, 'instructions' => trim($instructions)];
    }

    /**
     * Customer service saw the money arrive (bank transfer) or the courier collected it: the open manual payment is
     * captured and the order marked paid.
     */
    public function recordManual(OnlineOrder $order, mixed $reference, mixed $paidAt, string $actor): OnlineOrder
    {
        $this->entityManager->wrapInTransaction(function () use ($order, $reference, $paidAt, $actor): void {
            $due = $this->due($order);
            $this->orders->markPaid($order, $reference, $paidAt, $actor);
            if ($due < 1) {
                $this->settle($order, $actor);

                return;
            }
            $open = null;
            foreach ($this->payments->findBy(['order' => $order]) as $payment) {
                if ($payment->isOpen() && $payment->getProvider() !== 'stripe') {
                    $open = $payment;
                }
            }
            if ($open === null) {
                $open = new OrderPayment($order, 'bank_transfer', mb_substr((string) $order->getPaymentReference(), 0, 100).'#'.$order->getId().'-'.($this->payments->count(['order' => $order]) + 1), $due);
                $this->entityManager->persist($open);
            }
            $open->capture(min($due, $open->getAmountMinor()), $open->getProvider(), $order->getPaidAt() ?? new \DateTimeImmutable());
            $this->entityManager->flush();
            $this->settle($order, $actor);
        });

        return $order;
    }

    /** A Stripe payment succeeded: capture it, mark the order paid and settle its invoice. */
    public function captured(OrderPayment $payment, int $amountMinor, ?string $method, string $actor): void
    {
        if (!$payment->capture($amountMinor, $method, new \DateTimeImmutable())) {
            return;
        }
        $order = $payment->getOrder();
        $this->orders->event($order, 'payment_captured', sprintf('%s %s captured by card (%s).', $this->money->formatMinor($amountMinor), $payment->getCurrency(), $payment->getProviderReference()), $actor);
        if ($order->getPaymentStatus() !== 'paid' && !$order->isCancelled()) {
            $this->entityManager->flush();
            $this->orders->markPaid($order, $payment->getProviderReference(), null, $actor);
        }
        $this->entityManager->flush();
        $this->settle($order, $actor);
    }

    /** Captures authorized card payments once the order has shipped, when the setting asks for it. */
    public function captureOnShipment(OnlineOrder $order, string $actor): void
    {
        if (!$this->isEnabled() || $this->modules->setting('payments', 'capture_on_shipment') !== true) {
            return;
        }
        foreach ($this->payments->findBy(['order' => $order, 'provider' => 'stripe', 'status' => 'authorized']) as $payment) {
            try {
                $intent = $this->stripe->capture($payment->getProviderReference(), $payment->getAmountMinor(), sprintf('capture-%d', $payment->getId()));
                if (($intent['status'] ?? null) === 'succeeded') {
                    $this->captured($payment, (int) ($intent['amount_received'] ?? $payment->getAmountMinor()), null, $actor);
                }
            } catch (EcommerceRefused $refused) {
                $this->orders->event($order, 'capture_failed', 'The card payment could not be captured: '.$refused->getMessage(), $actor);
            }
        }
    }

    /** When an order is cancelled: open payments are cancelled, captured ones refunded (subject to the refund rules). */
    public function orderCancelled(OnlineOrder $order, string $actor, bool $isFinance): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $this->ensureRecorded($order);
        foreach ($this->payments->findBy(['order' => $order]) as $payment) {
            if ($payment->isOpen()) {
                $payment->getProvider() === 'stripe' ? $this->cancelIntent($payment) : $payment->cancel();
            } elseif ($payment->netMinor() > 0 && $payment->getStatus() !== 'disputed') {
                $this->requestRefund($payment, $payment->netMinor(), 'Order cancelled: '.$order->getCancelReason(), $actor, $isFinance);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * An order marked paid without a payment record here (paid on the channel, or recorded before payments were on)
     * gets one, so its money can settle the invoice and be refunded like any other.
     */
    public function ensureRecorded(OnlineOrder $order): void
    {
        if ($order->getPaymentStatus() !== 'paid' || $this->payments->count(['order' => $order]) > 0) {
            return;
        }
        $payment = new OrderPayment($order, 'external', mb_substr((string) $order->getPaymentReference(), 0, 100).'#'.$order->getId(), max(1, $order->getTotalMinor()));
        if ($order->getTotalMinor() > 0) {
            $payment->capture($order->getTotalMinor(), 'external', $order->getPaidAt() ?? new \DateTimeImmutable());
        }
        $this->entityManager->persist($payment);
        $this->entityManager->flush();
    }

    /**
     * Captured money settles the order's issued invoice: one Payment per order payment, up to the balance due. Card
     * money goes through the payment provider clearing account until the payout reaches the bank.
     */
    public function settle(OnlineOrder $order, string $actor): void
    {
        $this->ensureRecorded($order);
        $invoice = $this->invoicing->existing($order);
        if ($invoice === null || !in_array($invoice->getStatus(), ['issued', 'partially_paid'], true)) {
            return;
        }
        foreach ($this->payments->findBy(['order' => $order], ['id' => 'ASC']) as $orderPayment) {
            $amount = min($orderPayment->netMinor(), $this->settlement->balanceDueMinor($invoice));
            if ($orderPayment->getSettledPayment() !== null || $amount < 1 || !in_array($orderPayment->getStatus(), ['captured', 'refunded'], true)) {
                continue;
            }
            $date = ($orderPayment->getCapturedAt() ?? new \DateTimeImmutable())->setTime(0, 0);
            $role = self::moneyRole($orderPayment);
            try {
                $this->postings->assertCanPost($date, [$role, 'accounts_receivable']);
            } catch (\DomainException $exception) {
                $this->orders->event($order, 'settlement_pending', 'The payment could not settle the invoice yet: '.$exception->getMessage(), $actor);
                continue;
            }
            $receipt = new Payment($invoice, $amount, $date, mb_substr($orderPayment->getProviderReference(), 0, 120));
            $this->entityManager->persist($receipt);
            $this->entityManager->flush();
            $this->settlement->refreshStatus($invoice);
            $orderPayment->settleWith($receipt);
            $this->postings->post('customer_receipt', (int) $receipt->getId(), $date, $invoice->getCurrency(), 'Online payment for '.$invoice->getInvoiceNumber(), [
                ['role' => $role, 'debit_minor' => $amount, 'credit_minor' => 0, 'memo' => match ($role) { 'cash' => 'Customer receipt', 'gift_card_liability' => 'Paid with a gift card', default => 'Held by the payment provider' }],
                ['role' => 'accounts_receivable', 'debit_minor' => 0, 'credit_minor' => $amount, 'memo' => 'Invoice receivable settlement'],
            ]);
        }
    }

    /**
     * Gives money back. Up to the payments refund limit anyone in customer service may refund; above it the refund
     * waits for a finance user other than the requester. Finance users refund directly. Money spent from a gift card
     * goes back onto the card, which needs no approval.
     */
    public function requestRefund(OrderPayment $payment, int $amountMinor, string $reason, string $actor, bool $isFinance, ?CreditNote $creditNote = null): PaymentRefund
    {
        $pending = 0;
        foreach ($this->entityManager->getRepository(PaymentRefund::class)->findBy(['payment' => $payment, 'status' => 'pending_approval']) as $waiting) {
            $pending += $waiting->getAmountMinor();
        }
        if ($amountMinor < 1 || $amountMinor > $payment->netMinor() - $pending) {
            throw EcommerceRefused::invalid(sprintf('At most %s can be refunded on this payment.', $this->money->formatMinor(max(0, $payment->netMinor() - $pending))));
        }
        $order = $payment->getOrder();
        if ($order->isGiftCardSale()) {
            // The customer must not keep both the money and the cards: only what was taken off cancelled cards goes back.
            $given = 0;
            foreach ($this->payments->findBy(['order' => $order]) as $other) {
                $given += $other->getRefundedMinor();
                foreach ($this->entityManager->getRepository(PaymentRefund::class)->findBy(['payment' => $other, 'status' => 'pending_approval']) as $waiting) {
                    $given += $waiting->getAmountMinor();
                }
            }
            if ($given + $amountMinor > $this->giftCards->voidedFor($order)) {
                throw new EcommerceRefused('Cancel the gift cards of this order first (finance); only what was taken off them can be refunded.');
            }
        }
        $limit = (int) $this->modules->setting('payments', 'refund_limit') * 100;
        $refund = EcommerceRefused::guard(static fn (): PaymentRefund => new PaymentRefund($payment, $amountMinor, $reason, $actor, !$isFinance && $amountMinor > $limit && $payment->getProvider() !== 'gift_card'));
        $refund->forCreditNote($creditNote);
        $this->entityManager->persist($refund);
        if ($refund->getStatus() === 'pending_approval') {
            $this->orders->event($payment->getOrder(), 'refund_requested', sprintf('Refund of %s %s waits for finance approval.', $this->money->formatMinor($amountMinor), $payment->getCurrency()), $actor);
            $this->entityManager->flush();

            return $refund;
        }
        $this->execute($refund, $actor);

        return $refund;
    }

    public function approveRefund(PaymentRefund $refund, string $actor): PaymentRefund
    {
        EcommerceRefused::guard(static fn (): PaymentRefund => $refund->approve($actor));
        $this->execute($refund, $actor);

        return $refund;
    }

    public function rejectRefund(PaymentRefund $refund, string $actor): PaymentRefund
    {
        EcommerceRefused::guard(static fn (): PaymentRefund => $refund->reject($actor));
        $this->orders->event($refund->getPayment()->getOrder(), 'refund_rejected', sprintf('Refund of %s rejected by %s.', $this->money->formatMinor($refund->getAmountMinor()), $actor), $actor);
        $this->entityManager->flush();

        return $refund;
    }

    /**
     * Handles one Stripe webhook delivery: verifies the signature, processes each event id once (a replay answers
     * "duplicate" and changes nothing), and records what was done.
     *
     * @return array{outcome: string, message: string}
     */
    public function handleStripeWebhook(string $payload, ?string $signature): array
    {
        $secret = $this->stripe->isConfigured() ? $this->stripe->webhookSecret() : null;
        if ($secret === null || !StripeClient::verifySignature($secret, $signature, $payload, time())) {
            throw new EcommerceRefused('Signature check failed.', 401);
        }
        $event = json_decode($payload, true);
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)) {
            throw EcommerceRefused::invalid('Not a Stripe event.');
        }
        if ($this->providerEvents->findOneBy(['provider' => 'stripe', 'eventId' => $event['id']]) !== null) {
            return ['outcome' => 'duplicate', 'message' => 'Already processed.'];
        }
        try {
            $result = $this->entityManager->wrapInTransaction(function () use ($event): array {
                $result = $this->dispatch($event['type'], is_array($event['data']['object'] ?? null) ? $event['data']['object'] : []);
                $this->entityManager->persist(new ProviderEvent('stripe', $event['id'], $event['type'], $result['outcome'], $result['message']));
                $this->entityManager->flush();

                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            return ['outcome' => 'duplicate', 'message' => 'Processed by a parallel delivery.'];
        }
        $this->auditLogger->info('Payment provider event processed.', ['provider' => 'stripe', 'event_id' => $event['id'], 'type' => $event['type'], 'outcome' => $result['outcome']]);

        return $result;
    }

    /**
     * @param array<string, mixed> $object
     * @return array{outcome: string, message: string}
     */
    private function dispatch(string $type, array $object): array
    {
        $actor = 'stripe';
        if (str_starts_with($type, 'payment_intent.')) {
            $payment = $this->payments->findOneBy(['provider' => 'stripe', 'providerReference' => (string) ($object['id'] ?? '')]);
            if ($payment === null) {
                return ['outcome' => 'ignored', 'message' => 'No order payment for this payment intent.'];
            }
            $method = is_string($object['payment_method_types'][0] ?? null) ? $object['payment_method_types'][0] : null;
            switch ($type) {
                case 'payment_intent.succeeded':
                    $this->captured($payment, (int) ($object['amount_received'] ?? $payment->getAmountMinor()), $method, $actor);

                    return ['outcome' => 'processed', 'message' => 'Payment captured.'];
                case 'payment_intent.amount_capturable_updated':
                    $payment->authorize($method);
                    $this->orders->event($payment->getOrder(), 'payment_authorized', 'Card payment authorized; it is captured when the order ships.', $actor);

                    return ['outcome' => 'processed', 'message' => 'Payment authorized.'];
                case 'payment_intent.payment_failed':
                    $payment->fail(is_string($object['last_payment_error']['message'] ?? null) ? $object['last_payment_error']['message'] : 'The payment failed.');
                    $this->orders->event($payment->getOrder(), 'payment_failed', 'Card payment failed: '.$payment->getFailureMessage(), $actor);

                    return ['outcome' => 'processed', 'message' => 'Payment failed.'];
                case 'payment_intent.canceled':
                    $payment->cancel();

                    return ['outcome' => 'processed', 'message' => 'Payment cancelled.'];
            }

            return ['outcome' => 'ignored', 'message' => 'Event not used.'];
        }
        if ($type === 'charge.refunded') {
            $payment = $this->payments->findOneBy(['provider' => 'stripe', 'providerReference' => (string) ($object['payment_intent'] ?? '')]);
            $refunded = (int) ($object['amount_refunded'] ?? 0);
            if ($payment === null || $refunded <= $payment->getRefundedMinor()) {
                return ['outcome' => 'ignored', 'message' => 'Refund already recorded.'];
            }
            // Refunded outside the system (for example in the Stripe dashboard): record it.
            $refund = new PaymentRefund($payment, $refunded - $payment->getRefundedMinor(), 'Refunded in Stripe', $actor, false);
            $this->entityManager->persist($refund);
            $this->complete($refund, null, $actor);

            return ['outcome' => 'processed', 'message' => 'Refund made outside the system recorded.'];
        }
        if (str_starts_with($type, 'charge.dispute.')) {
            return $this->dispute($type, $object, $actor);
        }
        if ($type === 'payout.paid') {
            $payout = $this->payouts->importStripe($object);

            return ['outcome' => 'processed', 'message' => sprintf('Payout %s recorded%s.', $payout->getProviderReference(), $payout->getBankLine() !== null ? ' and matched to the bank statement' : '')];
        }

        return ['outcome' => 'ignored', 'message' => 'Event not used.'];
    }

    /**
     * @param array<string, mixed> $object
     * @return array{outcome: string, message: string}
     */
    private function dispute(string $type, array $object, string $actor): array
    {
        $payment = $this->payments->findOneBy(['provider' => 'stripe', 'providerReference' => (string) ($object['payment_intent'] ?? '')]);
        if ($payment === null) {
            return ['outcome' => 'ignored', 'message' => 'No order payment for this dispute.'];
        }
        $reference = (string) ($object['id'] ?? '');
        $dispute = $this->disputes->findOneBy(['providerReference' => $reference]);
        if ($dispute === null) {
            $respondBy = is_int($object['evidence_details']['due_by'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($object['evidence_details']['due_by']) : null;
            $dispute = new PaymentDispute($payment, $reference, (int) ($object['amount'] ?? $payment->netMinor()), (string) ($object['reason'] ?? ''), $respondBy);
            $this->entityManager->persist($dispute);
            $payment->dispute();
            $this->orders->event($payment->getOrder(), 'dispute_opened', sprintf('Chargeback of %s opened (%s).', $this->money->formatMinor($dispute->getAmountMinor()), $dispute->getReason()), $actor);
        }
        $status = (string) ($object['status'] ?? 'under_review');
        $wasClosed = $dispute->isClosed();
        $dispute->update(in_array($status, ['won', 'lost'], true) ? $status : ($status === 'needs_response' || $status === 'warning_needs_response' ? 'needs_response' : 'under_review'));
        if (!$wasClosed && $dispute->isClosed()) {
            $won = $dispute->getStatus() === 'won';
            $payment->closeDispute($won, $dispute->getAmountMinor());
            $this->orders->event($payment->getOrder(), 'dispute_closed', $won ? 'Chargeback won: the payment stands.' : 'Chargeback lost: the money went back to the card holder.', $actor);
            if (!$won && $payment->getSettledPayment() !== null) {
                $date = new \DateTimeImmutable('today');
                $this->postings->post('payment_chargeback', (int) $dispute->getId(), $date, $payment->getCurrency(), 'Chargeback lost on '.$payment->getProviderReference(), [
                    ['role' => 'payment_fees', 'debit_minor' => $dispute->getAmountMinor(), 'credit_minor' => 0, 'memo' => 'Chargeback loss'],
                    ['role' => 'payment_clearing', 'debit_minor' => 0, 'credit_minor' => $dispute->getAmountMinor(), 'memo' => 'Taken back by the card holder\'s bank'],
                ]);
            }
        }
        $this->entityManager->flush();

        return ['outcome' => 'processed', 'message' => 'Dispute '.$dispute->getStatus().'.'];
    }

    private function execute(PaymentRefund $refund, string $actor): void
    {
        $payment = $refund->getPayment();
        $reference = null;
        if ($payment->getProvider() === 'stripe') {
            $this->entityManager->flush();
            try {
                $result = $this->stripe->refund($payment->getProviderReference(), $refund->getAmountMinor(), sprintf('refund-%d', $refund->getId()));
                $reference = is_string($result['id'] ?? null) ? $result['id'] : null;
                if (in_array($result['status'] ?? null, ['failed', 'canceled'], true)) {
                    throw new EcommerceRefused('Stripe did not make the refund.');
                }
            } catch (EcommerceRefused $refused) {
                $refund->failed($refused->getMessage());
                $this->orders->event($payment->getOrder(), 'refund_failed', 'The refund failed: '.$refused->getMessage(), $actor);
                $this->entityManager->flush();

                throw $refused;
            }
        }
        $this->complete($refund, $reference, $actor);
    }

    private function complete(PaymentRefund $refund, ?string $reference, string $actor): void
    {
        $payment = $refund->getPayment();
        EcommerceRefused::guard(static fn (): OrderPayment => $payment->refund($refund->getAmountMinor()));
        if ($payment->getProvider() === 'gift_card') {
            $this->giftCards->credit($payment, $refund->getAmountMinor(), $refund->getReason(), $actor);
        }
        $refund->completed($reference, new \DateTimeImmutable());
        $this->entityManager->flush();
        $order = $payment->getOrder();
        $this->orders->event($order, 'refunded', sprintf('Refunded %s %s (%s).', $this->money->formatMinor($refund->getAmountMinor()), $payment->getCurrency(), $refund->getReason()), $actor);
        $this->events->publish($order->getChannel(), 'refund.created', ['order_id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'amount' => $this->money->formatMinor($refund->getAmountMinor()), 'currency' => $payment->getCurrency(), 'reason' => $refund->getReason()]);
        if ($payment->getSettledPayment() !== null) {
            $this->settlement->refreshStatus($payment->getSettledPayment()->getInvoice());
            // The money leaves the provider (or the bank) and the customer's balance is owed again until a credit note.
            $this->postings->post('payment_refund', (int) $refund->getId(), new \DateTimeImmutable('today'), $payment->getCurrency(), 'Refund to the customer for '.$order->getExternalOrderId(), [
                ['role' => 'accounts_receivable', 'debit_minor' => $refund->getAmountMinor(), 'credit_minor' => 0, 'memo' => 'Refund owed back to the customer'],
                ['role' => self::moneyRole($payment), 'debit_minor' => 0, 'credit_minor' => $refund->getAmountMinor(), 'memo' => $payment->getProvider() === 'gift_card' ? 'Refund back to the gift card' : 'Refund paid out'],
            ]);
        }
        $this->entityManager->flush();
        $this->auditLogger->info('Online payment refunded.', ['order_payment_id' => $payment->getId(), 'refund_id' => $refund->getId(), 'actor' => $actor]);
    }

    /** Where an order payment's money sits: card money with the provider, gift cards as the liability, the rest cash. */
    public static function moneyRole(OrderPayment $payment): string
    {
        return match ($payment->getProvider()) {
            'stripe' => 'payment_clearing',
            'gift_card' => 'gift_card_liability',
            default => 'cash',
        };
    }

    private function cancelIntent(OrderPayment $payment): void
    {
        try {
            $this->stripe->cancel($payment->getProviderReference(), sprintf('cancel-%d', $payment->getId()));
        } catch (EcommerceRefused) {
            // An intent that already ended cannot be cancelled; it is closed here either way.
        }
        $payment->cancel();
    }

    private function organizationPaymentInstructions(): ?string
    {
        return $this->entityManager->getRepository(\App\Entity\OrganizationSettings::class)->find(1)?->getPaymentInstructions();
    }
}
