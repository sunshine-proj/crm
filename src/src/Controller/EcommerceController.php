<?php

namespace App\Controller;

use App\Entity\OnlineOrder;
use App\Entity\SalesChannel;
use App\Entity\User;
use App\Repository\ChannelListingRepository;
use App\Repository\OnlineOrderRepository;
use App\Repository\ProductRepository;
use App\Repository\SalesChannelRepository;
use App\Service\Ecommerce\ChannelService;
use App\Service\Ecommerce\EcommercePresenter;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * E-commerce: sales channels and their prices (e-commerce managers), and online orders from them (customer service,
 * which e-commerce managers inherit). Shipping, dispatch and invoicing of an online order use its sales order.
 */
#[Route('/api/ecommerce', name: 'api_ecommerce_')]
#[IsGranted('ROLE_CUSTOMER_SERVICE')]
final class EcommerceController extends AbstractController
{
    public function __construct(
        private readonly ChannelService $channels,
        private readonly OnlineOrderService $orders,
        private readonly EcommercePresenter $presenter,
        private readonly SalesChannelRepository $channelRepository,
        private readonly ChannelListingRepository $listingRepository,
        private readonly OnlineOrderRepository $orderRepository,
        private readonly ProductRepository $productRepository,
        private readonly \App\Service\Payments\PaymentService $payments,
    ) {
    }

    #[Route('/channels', name: 'channels_list', methods: ['GET'])]
    public function channels(): JsonResponse
    {
        return $this->json(array_map($this->presenter->channel(...), $this->channelRepository->findBy([], ['name' => 'ASC'])));
    }

    #[Route('/channels', name: 'channels_create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function createChannel(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->channel($this->channels->save(null, $this->body($request))), JsonResponse::HTTP_CREATED);
    }

    #[Route('/channels/{id<\d+>}', name: 'channels_update', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function updateChannel(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->channel($this->channels->save($this->channel($id), $this->body($request))));
    }

    #[Route('/channels/{id<\d+>}/listings', name: 'listings_list', methods: ['GET'])]
    public function listings(int $id): JsonResponse
    {
        return $this->respond(fn (): array => array_map(fn ($listing): array => $this->presenter->listing($listing, true), $this->listingRepository->findBy(['channel' => $this->channel($id)], ['id' => 'ASC'])));
    }

    #[Route('/channels/{id<\d+>}/listings/{product<\d+>}', name: 'listings_save', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function saveListing(int $id, int $product, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $product, $request): array {
            $body = $this->body($request);
            $item = $this->productRepository->find($product) ?? throw EcommerceRefused::notFound('Product not found.');

            return $this->presenter->listing($this->channels->list($this->channel($id), $item, $body['price'] ?? null, $body['published'] ?? false, $body['safety_stock'] ?? 0, is_array($body['sale'] ?? null) ? $body['sale'] : null), true);
        });
    }

    /** What a connector pushes to the channel: published products with their price and sellable stock. */
    #[Route('/channels/{id<\d+>}/availability', name: 'availability', methods: ['GET'])]
    public function availability(int $id): JsonResponse
    {
        return $this->respond(fn (): array => array_map(fn ($listing): array => $this->presenter->listing($listing, true), array_values(array_filter($this->listingRepository->findBy(['channel' => $this->channel($id), 'published' => true], ['id' => 'ASC']), static fn ($listing): bool => $listing->getProduct()->isActive()))));
    }

    #[Route('/channels/{id<\d+>}/orders', name: 'orders_import', methods: ['POST'])]
    public function import(int $id, Request $request): JsonResponse
    {
        try {
            $result = $this->orders->import($this->channel($id), $this->body($request), $this->actor());
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return $this->json($this->presenter->orderDetail($result['order']) + ['duplicate' => !$result['created']], $result['created'] ? JsonResponse::HTTP_CREATED : JsonResponse::HTTP_OK);
    }

    #[Route('/orders', name: 'orders_list', methods: ['GET'])]
    public function orders(Request $request): JsonResponse
    {
        $criteria = [];
        if (($channel = $request->query->get('channel_id')) !== null && ctype_digit((string) $channel)) {
            $criteria['channel'] = (int) $channel;
        }
        if (($customer = $request->query->get('customer_id')) !== null && ctype_digit((string) $customer)) {
            $criteria['customer'] = (int) $customer;
        }
        $status = $request->query->get('status');
        if ($status !== null && !in_array($status, OnlineOrder::STATUSES, true)) {
            return $this->json(['error' => 'Status must be open or cancelled.'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if ($status !== null) {
            $criteria['status'] = $status;
        }
        $payment = $request->query->get('payment_status');
        if ($payment !== null && !in_array($payment, OnlineOrder::PAYMENT_STATUSES, true)) {
            return $this->json(['error' => 'Payment status must be pending or paid.'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if ($payment !== null) {
            $criteria['paymentStatus'] = $payment;
        }

        return $this->json(array_map($this->presenter->order(...), $this->orderRepository->findBy($criteria, ['placedAt' => 'DESC', 'id' => 'DESC'], 200)));
    }

    #[Route('/orders/{id<\d+>}', name: 'orders_show', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->orderDetail($this->order($id)));
    }

    #[Route('/orders/{id<\d+>}/payment', name: 'orders_payment', methods: ['POST'])]
    public function pay(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $body = $this->body($request);

            $order = $this->order($id);
            // With online payments on, a payment received by hand also closes the open transfer or cash payment.
            return $this->presenter->orderDetail($this->payments->isEnabled()
                ? $this->payments->recordManual($order, $body['reference'] ?? null, $body['paid_at'] ?? null, $this->actor())
                : $this->orders->markPaid($order, $body['reference'] ?? null, $body['paid_at'] ?? null, $this->actor()));
        });
    }

    #[Route('/orders/{id<\d+>}/allocate', name: 'orders_allocate', methods: ['POST'])]
    public function allocate(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->orderDetail($this->orders->allocate($this->order($id), $this->actor())));
    }

    #[Route('/orders/{id<\d+>}/delivered', name: 'orders_delivered', methods: ['POST'])]
    public function delivered(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->orderDetail($this->orders->markDelivered($this->order($id), $this->body($request)['delivered_at'] ?? null, $this->actor())));
    }

    #[Route('/orders/{id<\d+>}/cancel', name: 'orders_cancel', methods: ['POST'])]
    public function cancel(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $order = $this->orders->cancel($this->order($id), $this->body($request)['reason'] ?? null, $this->actor());
            $this->payments->orderCancelled($order, $this->actor(), $this->isGranted('ROLE_FINANCE'));

            return $this->presenter->orderDetail($order);
        });
    }

    /** @param callable(): array<mixed> $operation */
    private function respond(callable $operation, int $status = JsonResponse::HTTP_OK): JsonResponse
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
        if (!is_array($body)) {
            throw EcommerceRefused::invalid('Send a JSON object.');
        }

        return $body;
    }

    private function channel(int $id): SalesChannel
    {
        return $this->channelRepository->find($id) ?? throw EcommerceRefused::notFound('Sales channel not found.');
    }

    private function order(int $id): OnlineOrder
    {
        return $this->orderRepository->find($id) ?? throw EcommerceRefused::notFound('Online order not found.');
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
