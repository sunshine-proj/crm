<?php

namespace App\Controller;

use App\Entity\OnlineOrder;
use App\Entity\OrderPayment;
use App\Entity\PaymentDispute;
use App\Entity\PaymentProviderConfig;
use App\Entity\PaymentRefund;
use App\Entity\Payout;
use App\Entity\User;
use App\Repository\BankStatementLineRepository;
use App\Repository\OnlineOrderRepository;
use App\Repository\OrderPaymentRepository;
use App\Repository\PaymentDisputeRepository;
use App\Repository\PaymentProviderConfigRepository;
use App\Repository\PaymentRefundRepository;
use App\Repository\PayoutLineRepository;
use App\Repository\PayoutRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use App\Service\Payments\PaymentService;
use App\Service\Payments\PayoutService;
use App\Service\Payments\StripeClient;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Online payments (module payments): payments, refunds and chargebacks of orders for customer service, refund
 * approval and payouts for finance, Stripe credentials for administrators, and Stripe's webhook (no user session,
 * verified by its signature).
 */
#[Route('/api', name: 'api_payments_')]
final class PaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentService $service,
        private readonly PayoutService $payoutService,
        private readonly \App\Service\Returns\ReturnService $returns,
        private readonly StripeClient $stripe,
        private readonly SecretBox $secrets,
        private readonly OrderPaymentRepository $payments,
        private readonly PaymentRefundRepository $refunds,
        private readonly PaymentDisputeRepository $disputes,
        private readonly PayoutRepository $payouts,
        private readonly PayoutLineRepository $payoutLines,
        private readonly PaymentProviderConfigRepository $configs,
        private readonly OnlineOrderRepository $orders,
        private readonly BankStatementLineRepository $bankLines,
        private readonly InvoiceMoney $money,
        private readonly \App\Service\Construction\ConstructionMoney $signed,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    #[Route('/payments/config', name: 'config', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function config(): JsonResponse
    {
        return $this->json($this->configView());
    }

    #[Route('/payments/config/stripe', name: 'config_stripe', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function configureStripe(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $body = $this->body($request);
            [$publishable, $secret, $webhook] = [trim((string) ($body['publishable_key'] ?? '')), trim((string) ($body['secret_key'] ?? '')), trim((string) ($body['webhook_secret'] ?? ''))];
            $config = $this->configs->findOneBy(['provider' => 'stripe']) ?? new PaymentProviderConfig('stripe');
            EcommerceRefused::guard(fn (): PaymentProviderConfig => $config->configure($publishable, $this->secrets->seal($secret), $secret, $this->secrets->seal($webhook), $webhook, $this->actor()));
            $this->entityManager->persist($config);
            $this->entityManager->flush();
            $this->auditLogger->notice('Stripe credentials changed.', ['live' => $config->isLive(), 'actor' => $this->actor()]);

            return $this->configView();
        });
    }

    #[Route('/payments/orders/{id<\d+>}', name: 'order', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function order(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->orderView($this->findOrder($id)));
    }

    /** Starts a payment for an order (for example a card payment link for a phone order): {method}. */
    #[Route('/payments/orders/{id<\d+>}/start', name: 'start', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function start(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->service->start($this->findOrder($id), (string) ($this->body($request)['method'] ?? ''), $this->actor()), Response::HTTP_CREATED);
    }

    /** Captures an authorized card payment now (before the order ships). */
    #[Route('/payments/{id<\d+>}/capture', name: 'capture', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function capture(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $payment = $this->findPayment($id);
            if ($payment->getProvider() !== 'stripe' || $payment->getStatus() !== 'authorized') {
                throw new EcommerceRefused('Only an authorized card payment can be captured.');
            }
            $intent = $this->stripe->capture($payment->getProviderReference(), $payment->getAmountMinor(), sprintf('capture-%d', $payment->getId()));
            if (($intent['status'] ?? null) === 'succeeded') {
                $this->service->captured($payment, (int) ($intent['amount_received'] ?? $payment->getAmountMinor()), null, $this->actor());
                $this->entityManager->flush();
            }

            return $this->orderView($payment->getOrder());
        });
    }

    /** {amount, reason}: refunded at once up to the limit (or by finance), otherwise waiting for finance approval. */
    #[Route('/payments/{id<\d+>}/refunds', name: 'refund', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function refund(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $payment = $this->findPayment($id);
            $body = $this->body($request);
            $amount = is_string($body['amount'] ?? null) ? $this->money->parseMinor($body['amount']) : null;
            if ($amount === null) {
                throw EcommerceRefused::invalid('The amount is a decimal with at most two places.');
            }
            $this->entityManager->wrapInTransaction(fn () => $this->service->requestRefund($payment, $amount, (string) ($body['reason'] ?? ''), $this->actor(), $this->isGranted('ROLE_FINANCE')));

            return $this->orderView($payment->getOrder());
        }, Response::HTTP_CREATED);
    }

    #[Route('/payments/refunds', name: 'refunds', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function refunds(Request $request): JsonResponse
    {
        $status = $request->query->get('status');
        $criteria = is_string($status) && in_array($status, PaymentRefund::STATUSES, true) ? ['status' => $status] : [];

        return $this->json(array_map($this->refundView(...), $this->refunds->findBy($criteria, ['id' => 'DESC'], 200)));
    }

    #[Route('/payments/refunds/{id<\d+>}/approve', name: 'refund_approve', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function approve(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $refund = $this->entityManager->wrapInTransaction(fn () => $this->service->approveRefund($this->findRefund($id), $this->actor()));
            // A refund for a return gets its credit note once the money has gone back.
            $this->returns->afterRefundDecision($refund, $this->actor());

            return $this->refundView($refund);
        });
    }

    #[Route('/payments/refunds/{id<\d+>}/reject', name: 'refund_reject', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function reject(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->refundView($this->service->rejectRefund($this->findRefund($id), $this->actor())));
    }

    #[Route('/payments/disputes', name: 'disputes', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function disputes(): JsonResponse
    {
        return $this->json(array_map(fn (PaymentDispute $dispute): array => [
            'id' => $dispute->getId(), 'order_id' => $dispute->getPayment()->getOrder()->getId(), 'external_order_id' => $dispute->getPayment()->getOrder()->getExternalOrderId(),
            'reference' => $dispute->getProviderReference(), 'amount' => $this->money->formatMinor($dispute->getAmountMinor()), 'currency' => $dispute->getPayment()->getCurrency(),
            'reason' => $dispute->getReason(), 'status' => $dispute->getStatus(), 'respond_by' => $dispute->getRespondBy()?->format(\DateTimeInterface::ATOM), 'created_at' => $dispute->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ], $this->disputes->findBy([], ['id' => 'DESC'], 200)));
    }

    #[Route('/payments/payouts', name: 'payouts', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function payouts(): JsonResponse
    {
        return $this->json(array_map($this->payoutView(...), $this->payouts->findBy([], ['arrivalDate' => 'DESC', 'id' => 'DESC'], 200)));
    }

    #[Route('/payments/payouts/{id<\d+>}/match', name: 'payout_match', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function match(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $payout = $this->payouts->find($id) ?? throw EcommerceRefused::notFound('Payout not found.');
            $lineId = $this->body($request)['bank_line_id'] ?? null;
            $line = is_int($lineId) ? $this->bankLines->find($lineId) : null;
            $this->payoutService->match($payout, $line ?? throw EcommerceRefused::invalid('Choose the bank statement line (bank_line_id).'), $this->actor());

            return $this->payoutView($payout);
        });
    }

    #[Route('/payments/payouts/auto-match', name: 'payout_auto_match', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function autoMatch(): JsonResponse
    {
        return $this->json($this->payoutService->autoMatchAll());
    }

    /** Stripe's webhook endpoint: configure https://<host>/api/connectors/payments/stripe in the Stripe dashboard. */
    #[Route('/connectors/payments/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function stripeWebhook(Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 524288) {
            return $this->json(['error' => 'The body is too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            return $this->json($this->service->handleStripeWebhook($request->getContent(), $request->headers->get('Stripe-Signature')));
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
    }

    /** @return array<string, mixed> */
    private function orderView(OnlineOrder $order): array
    {
        $payments = $this->payments->findBy(['order' => $order], ['id' => 'ASC']);

        return [
            'order_id' => $order->getId(), 'methods' => $this->service->methods(),
            'payments' => array_map(fn (OrderPayment $payment): array => [
                'id' => $payment->getId(), 'provider' => $payment->getProvider(), 'reference' => $payment->getProviderReference(), 'status' => $payment->getStatus(), 'method' => $payment->getMethod(),
                'amount' => $this->money->formatMinor($payment->getAmountMinor()), 'captured' => $this->money->formatMinor($payment->getCapturedMinor()), 'refunded' => $this->money->formatMinor($payment->getRefundedMinor()),
                'fee' => $this->money->formatMinor($payment->getFeeMinor()), 'currency' => $payment->getCurrency(), 'failure' => $payment->getFailureMessage(),
                'settled' => $payment->getSettledPayment() !== null, 'captured_at' => $payment->getCapturedAt()?->format(\DateTimeInterface::ATOM),
                'refunds' => array_map($this->refundView(...), $this->refunds->findBy(['payment' => $payment], ['id' => 'ASC'])),
            ], $payments),
            'disputes' => array_map(fn (PaymentDispute $dispute): array => ['id' => $dispute->getId(), 'amount' => $this->money->formatMinor($dispute->getAmountMinor()), 'reason' => $dispute->getReason(), 'status' => $dispute->getStatus()], $payments === [] ? [] : $this->disputes->findBy(['payment' => $payments])),
        ];
    }

    /** @return array<string, mixed> */
    private function refundView(PaymentRefund $refund): array
    {
        return [
            'id' => $refund->getId(), 'payment_id' => $refund->getPayment()->getId(), 'order_id' => $refund->getPayment()->getOrder()->getId(), 'external_order_id' => $refund->getPayment()->getOrder()->getExternalOrderId(),
            'amount' => $this->money->formatMinor($refund->getAmountMinor()), 'currency' => $refund->getPayment()->getCurrency(), 'reason' => $refund->getReason(), 'status' => $refund->getStatus(),
            'requested_by' => $refund->getRequestedBy(), 'decided_by' => $refund->getDecidedBy(), 'reference' => $refund->getProviderReference(), 'failure' => $refund->getFailureMessage(),
            'credit_note_id' => $refund->getCreditNote()?->getId(), 'created_at' => $refund->getCreatedAt()->format(\DateTimeInterface::ATOM), 'completed_at' => $refund->getCompletedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function payoutView(Payout $payout): array
    {
        $lines = $this->payoutLines->findBy(['payout' => $payout], ['id' => 'ASC']);
        $sum = static fn (string $kind): int => array_sum(array_map(static fn ($line): int => $line->getGrossMinor(), array_filter($lines, static fn ($line): bool => $line->getKind() === $kind)));

        return [
            'id' => $payout->getId(), 'reference' => $payout->getProviderReference(), 'amount' => $this->signed->format($payout->getAmountMinor()), 'currency' => $payout->getCurrency(),
            'arrival_date' => $payout->getArrivalDate()->format('Y-m-d'), 'fees' => $this->signed->format($payout->getFeesMinor()),
            'charges' => $this->signed->format($sum('charge')), 'refunds' => $this->signed->format($sum('refund')), 'chargebacks' => $this->signed->format($sum('chargeback')), 'adjustments' => $this->signed->format($sum('adjustment')),
            'bank_line_id' => $payout->getBankLine()?->getId(), 'matched' => $payout->getBankLine() !== null,
            'lines' => array_map(fn ($line): array => ['kind' => $line->getKind(), 'reference' => $line->getProviderReference(), 'order_id' => $line->getPayment()?->getOrder()->getId(), 'gross' => $this->signed->format($line->getGrossMinor()), 'fee' => $this->signed->format($line->getFeeMinor()), 'net' => $this->signed->format($line->getNetMinor())], $lines),
        ];
    }

    /** @return array<string, mixed> */
    private function configView(): array
    {
        $config = $this->configs->findOneBy(['provider' => 'stripe']);

        return [
            'methods' => $this->service->methods(), 'webhook_path' => '/api/connectors/payments/stripe',
            'stripe' => $config === null ? null : ['publishable_key' => $config->getPublishableKey(), 'secret_key_hint' => $config->getSecretKeyHint(), 'webhook_secret_hint' => $config->getWebhookSecretHint(), 'live' => $config->isLive(), 'updated_at' => $config->getUpdatedAt()->format(\DateTimeInterface::ATOM), 'updated_by' => $config->getUpdatedBy()],
        ];
    }

    /** @param callable(): array<mixed> $operation */
    private function respond(callable $operation, int $status = Response::HTTP_OK): JsonResponse
    {
        try {
            return $this->json($operation(), $status);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);

        return is_array($body) ? $body : throw EcommerceRefused::invalid('Send a JSON object.');
    }

    private function findOrder(int $id): OnlineOrder
    {
        return $this->orders->find($id) ?? throw EcommerceRefused::notFound('Online order not found.');
    }

    private function findPayment(int $id): OrderPayment
    {
        return $this->payments->find($id) ?? throw EcommerceRefused::notFound('Payment not found.');
    }

    private function findRefund(int $id): PaymentRefund
    {
        return $this->refunds->find($id) ?? throw EcommerceRefused::notFound('Refund not found.');
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
