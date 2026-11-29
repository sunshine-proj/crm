<?php

namespace App\Controller;

use App\Entity\OnlineOrder;
use App\Entity\ReturnRequest;
use App\Entity\User;
use App\Repository\OnlineOrderRepository;
use App\Repository\ReturnRequestRepository;
use App\Repository\WarehouseRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use App\Service\Returns\ReturnService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Returns of online orders (module ecommerce): customer service asks for, approves, rejects, refunds and exchanges
 * them; the warehouse receives them (ROLE_INVENTORY). Returns outside the window need an e-commerce manager.
 */
#[Route('/api/ecommerce', name: 'api_ecommerce_returns_')]
final class ReturnController extends AbstractController
{
    public function __construct(
        private readonly ReturnService $service,
        private readonly ReturnRequestRepository $returns,
        private readonly OnlineOrderRepository $orders,
        private readonly WarehouseRepository $warehouses,
        private readonly InvoiceMoney $money,
    ) {
    }

    #[Route('/returns', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function list(Request $request): JsonResponse
    {
        if (!$this->isGranted('ROLE_CUSTOMER_SERVICE') && !$this->isGranted('ROLE_INVENTORY')) {
            return $this->json(['error' => 'Customer service or warehouse staff only.'], Response::HTTP_FORBIDDEN);
        }
        $status = $request->query->get('status');

        return $this->json(array_map($this->view(...), $this->returns->findBy(is_string($status) && in_array($status, ReturnRequest::STATUSES, true) ? ['status' => $status] : [], ['id' => 'DESC'], 200)));
    }

    #[Route('/orders/{id<\d+>}/returns', name: 'order', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function forOrder(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $order = $this->order($id);

            return ['returnable' => $this->service->returnable($order), 'window_ends_on' => $this->service->windowEndsOn($order)->format('Y-m-d'), 'returns' => array_map($this->view(...), $this->returns->findBy(['order' => $order], ['id' => 'ASC']))];
        });
    }

    /** {reason, note, resolution (refund|exchange), refund_shipping, lines: [{sku, quantity}], override_reason?} */
    #[Route('/orders/{id<\d+>}/returns', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function create(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->view($this->service->request($this->order($id), $this->body($request), $this->actor(), $this->isGranted('ROLE_ECOMMERCE_MANAGER'))), Response::HTTP_CREATED);
    }

    #[Route('/returns/{id<\d+>}/approve', name: 'approve', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function approve(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->view($this->service->approve($this->find($id), $this->actor())));
    }

    #[Route('/returns/{id<\d+>}/reject', name: 'reject', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function reject(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->view($this->service->reject($this->find($id), $this->actor())));
    }

    /** {warehouse_id, lines: [{product_id, quantity, condition: sellable|damaged}]} */
    #[Route('/returns/{id<\d+>}/receive', name: 'receive', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function receive(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $body = $this->body($request);
            $warehouse = is_int($body['warehouse_id'] ?? null) ? $this->warehouses->find($body['warehouse_id']) : null;

            return $this->view($this->service->receive($this->find($id), $warehouse ?? throw EcommerceRefused::invalid('Choose the warehouse the return arrived in.'), is_array($body['lines'] ?? null) ? array_values($body['lines']) : [], new \DateTimeImmutable('today'), $this->actor()));
        });
    }

    #[Route('/returns/{id<\d+>}/refund', name: 'refund', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function refund(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->view($this->service->refund($this->find($id), $this->actor(), $this->isGranted('ROLE_FINANCE'))));
    }

    /** {lines: [{sku, quantity}]}: the replacement order, at no charge. */
    #[Route('/returns/{id<\d+>}/exchange', name: 'exchange', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function exchange(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->view($this->service->exchange($this->find($id), is_array($this->body($request)['lines'] ?? null) ? array_values($this->body($request)['lines']) : [], $this->actor())));
    }

    /** @return array<string, mixed> */
    private function view(ReturnRequest $return): array
    {
        $plan = $return->getStatus() === 'received' && $return->getResolution() === 'refund' ? $this->service->plan($return) : null;

        return [
            'id' => $return->getId(), 'number' => $return->getNumber(), 'order_id' => $return->getOrder()->getId(), 'external_order_id' => $return->getOrder()->getExternalOrderId(),
            'reason' => $return->getReason(), 'note' => $return->getNote(), 'resolution' => $return->getResolution(), 'refund_shipping' => $return->refundsShipping(), 'status' => $return->getStatus(),
            'lines' => $return->getLines(), 'window_ends_on' => $return->getWindowEndsOn()->format('Y-m-d'), 'window_override' => $return->getWindowOverride(),
            'requested_by' => $return->getRequestedBy(), 'decided_by' => $return->getDecidedBy(), 'currency' => $return->getOrder()->getCurrency(),
            'refund_due' => $plan === null ? null : $this->money->formatMinor($plan['refund_minor']),
            'refund' => $return->getRefundMinor() === null ? null : ['amount' => $this->money->formatMinor($return->getRefundMinor()), 'status' => $return->getRefund()?->getStatus()],
            'credit_note' => $return->getCreditNote() === null ? null : ['id' => $return->getCreditNote()->getId(), 'number' => $return->getCreditNote()->getCreditNoteNumber()],
            'replacement_order_id' => $return->getReplacementOrder()?->getId(), 'created_at' => $return->getCreatedAt()->format(\DateTimeInterface::ATOM),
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

    private function order(int $id): OnlineOrder
    {
        return $this->orders->find($id) ?? throw EcommerceRefused::notFound('Online order not found.');
    }

    private function find(int $id): ReturnRequest
    {
        return $this->returns->find($id) ?? throw EcommerceRefused::notFound('Return not found.');
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
