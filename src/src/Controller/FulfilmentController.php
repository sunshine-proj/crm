<?php

namespace App\Controller;

use App\Entity\ChannelWarehouse;
use App\Entity\FulfilmentPartner;
use App\Entity\PickList;
use App\Entity\SalesDocument;
use App\Entity\ShippingMethod;
use App\Entity\ShippingRate;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Repository\ChannelWarehouseRepository;
use App\Repository\FulfilmentPartnerRepository;
use App\Repository\OutboxMessageRepository;
use App\Repository\PickListRepository;
use App\Repository\SalesChannelRepository;
use App\Repository\SalesDocumentRepository;
use App\Repository\ShippingMethodRepository;
use App\Repository\ShippingRateRepository;
use App\Repository\WarehouseRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Fulfilment\CarrierRegistry;
use App\Service\Fulfilment\FulfilmentService;
use App\Service\InvoiceMoney;
use App\Service\Security\SecretBox;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fulfilment (module fulfilment): the packing queue, pick lists, scan checks and packing for warehouse staff
 * (ROLE_INVENTORY); shipping methods, rates and further channel warehouses for e-commerce managers; 3PL and dropship
 * partners for administrators.
 */
#[Route('/api/fulfilment', name: 'api_fulfilment_')]
final class FulfilmentController extends AbstractController
{
    public function __construct(
        private readonly FulfilmentService $fulfilment,
        private readonly CarrierRegistry $carriers,
        private readonly WarehouseRepository $warehouses,
        private readonly SalesDocumentRepository $salesOrders,
        private readonly PickListRepository $pickLists,
        private readonly ShippingMethodRepository $methods,
        private readonly ShippingRateRepository $rates,
        private readonly ChannelWarehouseRepository $channelWarehouses,
        private readonly SalesChannelRepository $channels,
        private readonly FulfilmentPartnerRepository $partners,
        private readonly OutboxMessageRepository $outbox,
        private readonly SecretBox $secrets,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/warehouses/{id<\d+>}/queue', name: 'queue', methods: ['GET'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function queue(int $id): JsonResponse
    {
        return $this->respond(fn (): array => array_map(fn (array $entry): array => [
            'sales_order_id' => $entry['order']->getId(), 'order_number' => $entry['order']->getDocumentNumber(), 'client' => $entry['order']->getClient()->getTitle(),
            'online_order_id' => $entry['online']?->getId(), 'external_order_id' => $entry['online']?->getExternalOrderId(), 'customer_name' => $entry['online']?->getCustomerName(),
            'shipping_address' => $entry['online']?->getShippingAddress(), 'placed_at' => ($entry['online']?->getPlacedAt() ?? $entry['order']->getCreatedAt())->format(\DateTimeInterface::ATOM),
            'lines' => $entry['lines'],
        ], $this->fulfilment->queue($this->warehouse($id))));
    }

    #[Route('/pick-lists', name: 'pick_lists', methods: ['GET'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function pickLists(Request $request): JsonResponse
    {
        $criteria = ctype_digit((string) $request->query->get('warehouse_id')) ? ['warehouse' => (int) $request->query->get('warehouse_id')] : [];

        return $this->json(array_map($this->pickListView(...), $this->pickLists->findBy($criteria + ['status' => ['open', 'picked']], ['id' => 'DESC'], 100)));
    }

    /** {warehouse_id, sales_order_ids: []} */
    #[Route('/pick-lists', name: 'pick_lists_create', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function createPickList(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $body = $this->body($request);
            $warehouse = $this->warehouse(is_int($body['warehouse_id'] ?? null) ? $body['warehouse_id'] : 0);

            return $this->pickListView($this->fulfilment->createPickList($warehouse, is_array($body['sales_order_ids'] ?? null) ? $body['sales_order_ids'] : [], $this->actor()));
        }, Response::HTTP_CREATED);
    }

    /** {picked: {product_id: quantity}} (products left out were picked in full) */
    #[Route('/pick-lists/{id<\d+>}/picked', name: 'pick_lists_picked', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function picked(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $list = $this->pickLists->find($id) ?? throw EcommerceRefused::notFound('Pick list not found.');
            $picked = $this->body($request)['picked'] ?? [];

            return $this->pickListView($this->fulfilment->picked($list, is_array($picked) ? $picked : [], $this->actor()));
        });
    }

    #[Route('/orders/{id<\d+>}', name: 'order', methods: ['GET'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function order(int $id): JsonResponse
    {
        return $this->respond(fn (): array => ['sales_order_id' => $id, 'order_number' => $this->salesOrder($id)->getDocumentNumber(), 'lines' => $this->fulfilment->openLines($this->salesOrder($id)), 'carriers' => $this->carriers->names()]);
    }

    /** Checks one scan against the order: {code, scanned: [codes so far]}. */
    #[Route('/orders/{id<\d+>}/scan', name: 'scan', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function scan(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $body = $this->body($request);

            return $this->fulfilment->scan($this->salesOrder($id), is_string($body['code'] ?? null) ? $body['code'] : '', array_values(array_filter(is_array($body['scanned'] ?? null) ? $body['scanned'] : [], 'is_string')));
        });
    }

    /** {warehouse_id, scans: [codes], carrier, tracking_number, tracking_url, weight_grams, length_mm, width_mm, height_mm} */
    #[Route('/orders/{id<\d+>}/pack', name: 'pack', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function pack(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $body = $this->body($request);
            $shipment = $this->fulfilment->pack($this->salesOrder($id), $this->warehouse(is_int($body['warehouse_id'] ?? null) ? $body['warehouse_id'] : 0), is_array($body['scans'] ?? null) ? $body['scans'] : [], $body, $this->actor());

            return ['shipment_id' => $shipment->getId(), 'reference' => $shipment->getReference(), 'carrier' => $shipment->getCarrier(), 'tracking_number' => $shipment->getTrackingNumber(), 'tracking_url' => $shipment->getTrackingUrl(), 'items' => $shipment->getItems(), 'left' => $this->fulfilment->openLines($this->salesOrder($id))];
        }, Response::HTTP_CREATED);
    }

    #[Route('/shipping-methods', name: 'methods', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function methods(): JsonResponse
    {
        return $this->json(['carriers' => $this->carriers->names(), 'methods' => array_map($this->methodView(...), $this->methods->findBy([], ['position' => 'ASC', 'id' => 'ASC']))]);
    }

    /** {code, name, carrier, channel_id?, active, position, rates: [{countries, min_weight_grams, max_weight_grams, min_order, max_order, price}]} */
    #[Route('/shipping-methods', name: 'methods_save', methods: ['PUT'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function saveMethod(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $body = $this->body($request);
            $carrier = is_string($body['carrier'] ?? null) ? $body['carrier'] : 'manual';
            EcommerceRefused::guard(fn () => $this->carriers->get($carrier));
            $channel = null;
            if (($body['channel_id'] ?? null) !== null) {
                $channel = is_int($body['channel_id']) ? $this->channels->find($body['channel_id']) : null;
                $channel ?? throw EcommerceRefused::invalid('The channel does not exist.');
            }
            $currency = $channel?->getCurrency() ?? (is_string($body['currency'] ?? null) ? strtoupper($body['currency']) : 'EUR');
            $code = is_string($body['code'] ?? null) ? strtolower(trim($body['code'])) : '';

            return $this->entityManager->wrapInTransaction(function () use ($body, $code, $carrier, $channel, $currency): array {
                $method = $this->methods->findOneBy(['code' => $code]);
                if ($method === null) {
                    $method = EcommerceRefused::guard(static fn (): ShippingMethod => new ShippingMethod($code, (string) ($body['name'] ?? ''), $carrier, $channel));
                    $this->entityManager->persist($method);
                }
                EcommerceRefused::guard(static fn (): ShippingMethod => $method->define($code, (string) ($body['name'] ?? ''), $carrier, $channel, ($body['active'] ?? true) === true, is_int($body['position'] ?? null) ? $body['position'] : 0));
                foreach ($this->rates->findBy(['method' => $method]) as $old) {
                    $this->entityManager->remove($old);
                }
                $this->entityManager->flush();
                $rates = is_array($body['rates'] ?? null) ? array_values($body['rates']) : [];
                if ($rates === [] || count($rates) > 100) {
                    throw EcommerceRefused::invalid('Give the method 1 to 100 rates.');
                }
                foreach ($rates as $index => $rate) {
                    $rate = is_array($rate) ? $rate : [];
                    $minor = fn (string $key, bool $required): ?int => ($rate[$key] ?? null) === null || $rate[$key] === '' ? ($required ? throw EcommerceRefused::invalid(sprintf('Rate %d needs a price.', $index + 1)) : null) : ($this->money->parseMinor((string) $rate[$key]) ?? throw EcommerceRefused::invalid(sprintf('Rate %d: %s is an amount.', $index + 1, $key)));
                    $whole = static fn (string $key): ?int => ($rate[$key] ?? null) === null ? null : (is_int($rate[$key]) ? $rate[$key] : throw EcommerceRefused::invalid(sprintf('Rate %d: %s is a whole number.', $index + 1, $key)));
                    $this->entityManager->persist(EcommerceRefused::guard(static fn (): ShippingRate => new ShippingRate($method, is_array($rate['countries'] ?? null) ? $rate['countries'] : [], $whole('min_weight_grams') ?? 0, $whole('max_weight_grams'), $minor('min_order', false) ?? 0, $minor('max_order', false), (int) $minor('price', true), $currency)));
                }
                $this->entityManager->flush();

                return $this->methodView($method);
            });
        });
    }

    #[Route('/channels/{id<\d+>}/warehouses', name: 'channel_warehouses', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function channelWarehouses(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->channelWarehouseView($id));
    }

    /** {warehouses: [{warehouse_id, priority}]}: the further warehouses after the main one. */
    #[Route('/channels/{id<\d+>}/warehouses', name: 'channel_warehouses_save', methods: ['PUT'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function saveChannelWarehouses(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $channel = $this->channels->find($id) ?? throw EcommerceRefused::notFound('Sales channel not found.');
            $rows = $this->body($request)['warehouses'] ?? [];

            return $this->entityManager->wrapInTransaction(function () use ($channel, $rows, $id): array {
                foreach ($this->channelWarehouses->findBy(['channel' => $channel]) as $old) {
                    $this->entityManager->remove($old);
                }
                $this->entityManager->flush();
                foreach (is_array($rows) ? array_values($rows) : [] as $row) {
                    $warehouse = is_array($row) && is_int($row['warehouse_id'] ?? null) ? $this->warehouses->find($row['warehouse_id']) : null;
                    if ($warehouse === null || !$warehouse->isActive()) {
                        throw EcommerceRefused::invalid('Choose active warehouses.');
                    }
                    $this->entityManager->persist(EcommerceRefused::guard(static fn (): ChannelWarehouse => new ChannelWarehouse($channel, $warehouse, is_int($row['priority'] ?? null) ? $row['priority'] : 10)));
                }
                try {
                    $this->entityManager->flush();
                } catch (UniqueConstraintViolationException) {
                    throw EcommerceRefused::invalid('A warehouse is listed twice.');
                }

                return $this->channelWarehouseView($id);
            });
        });
    }

    #[Route('/partners', name: 'partners', methods: ['GET'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function partners(): JsonResponse
    {
        return $this->json(array_map($this->partnerView(...), $this->partners->findBy([], ['code' => 'ASC'])));
    }

    /** {code, name, kind (3pl|dropship), warehouse_id, url}; the signing secret is returned once. */
    #[Route('/partners', name: 'partners_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function createPartner(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $body = $this->body($request);
            $warehouse = $this->warehouse(is_int($body['warehouse_id'] ?? null) ? $body['warehouse_id'] : 0);
            $plain = SecretBox::generate('fpsec_');
            $partner = EcommerceRefused::guard(fn (): FulfilmentPartner => new FulfilmentPartner((string) ($body['code'] ?? ''), (string) ($body['name'] ?? ''), (string) ($body['kind'] ?? ''), $warehouse, (string) ($body['url'] ?? ''), $this->secrets->seal($plain), $plain));
            $this->entityManager->persist($partner);
            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                throw new EcommerceRefused('Another partner uses this code or warehouse.');
            }

            return ['secret' => $plain, 'note' => 'Copy the signing secret now; it is not shown again.'] + $this->partnerView($partner);
        }, Response::HTTP_CREATED);
    }

    #[Route('/partners/{id<\d+>}', name: 'partners_update', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function updatePartner(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $partner = $this->partners->find($id) ?? throw EcommerceRefused::notFound('Partner not found.');
            $body = $this->body($request);
            EcommerceRefused::guard(static fn (): FulfilmentPartner => $partner->define((string) ($body['code'] ?? $partner->getCode()), (string) ($body['name'] ?? $partner->getName()), (string) ($body['kind'] ?? $partner->getKind()), (string) ($body['url'] ?? $partner->getUrl()), ($body['active'] ?? true) === true));
            $this->entityManager->flush();

            return $this->partnerView($partner);
        });
    }

    /** @return array<string, mixed> */
    private function pickListView(PickList $list): array
    {
        return [
            'id' => $list->getId(), 'warehouse_id' => $list->getWarehouse()->getId(), 'warehouse_code' => $list->getWarehouse()->getCode(), 'status' => $list->getStatus(),
            'orders' => array_map(fn (int $id): array => ['id' => $id, 'order_number' => $this->salesOrders->find($id)?->getDocumentNumber()], $list->getOrderIds()),
            'lines' => $list->getLines(), 'created_by' => $list->getCreatedBy(), 'picked_by' => $list->getPickedBy(), 'created_at' => $list->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function methodView(ShippingMethod $method): array
    {
        return [
            'id' => $method->getId(), 'code' => $method->getCode(), 'name' => $method->getName(), 'carrier' => $method->getCarrier(), 'channel_id' => $method->getChannel()?->getId(), 'active' => $method->isActive(), 'position' => $method->getPosition(),
            'rates' => array_map(fn (ShippingRate $rate): array => [
                'countries' => $rate->getCountries(), 'min_weight_grams' => $rate->getMinWeightGrams(), 'max_weight_grams' => $rate->getMaxWeightGrams(),
                'min_order' => $this->money->formatMinor($rate->getMinOrderMinor()), 'max_order' => $rate->getMaxOrderMinor() === null ? null : $this->money->formatMinor($rate->getMaxOrderMinor()),
                'price' => $this->money->formatMinor($rate->getPriceMinor()), 'currency' => $rate->getCurrency(),
            ], $this->rates->findBy(['method' => $method], ['id' => 'ASC'])),
        ];
    }

    /** @return array<string, mixed> */
    private function channelWarehouseView(int $id): array
    {
        $channel = $this->channels->find($id) ?? throw EcommerceRefused::notFound('Sales channel not found.');

        return ['channel_id' => $id, 'main' => ['id' => $channel->getWarehouse()->getId(), 'code' => $channel->getWarehouse()->getCode()], 'further' => array_map(static fn (ChannelWarehouse $row): array => ['warehouse_id' => $row->getWarehouse()->getId(), 'code' => $row->getWarehouse()->getCode(), 'priority' => $row->getPriority()], $this->channelWarehouses->findBy(['channel' => $channel], ['priority' => 'ASC', 'id' => 'ASC']))];
    }

    /** @return array<string, mixed> */
    private function partnerView(FulfilmentPartner $partner): array
    {
        $messages = $this->outbox->findBy(['partner' => $partner], ['id' => 'DESC'], 20);

        return [
            'id' => $partner->getId(), 'code' => $partner->getCode(), 'name' => $partner->getName(), 'kind' => $partner->getKind(), 'warehouse_id' => $partner->getWarehouse()->getId(), 'warehouse_code' => $partner->getWarehouse()->getCode(),
            'url' => $partner->getUrl(), 'secret_hint' => $partner->getSecretHint(), 'active' => $partner->isActive(), 'connector_url' => '/api/connectors/fulfilment/'.$partner->getCode(),
            'requests' => array_map(static fn ($message): array => ['id' => $message->getId(), 'status' => $message->getStatus(), 'attempts' => $message->getAttempts(), 'order_number' => $message->getPayload()['data']['order_number'] ?? null, 'last_error' => $message->getLastError()], $messages),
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

    private function warehouse(int $id): Warehouse
    {
        $warehouse = $this->warehouses->find($id);

        return $warehouse !== null && $warehouse->isActive() ? $warehouse : throw EcommerceRefused::invalid('Choose an active warehouse.');
    }

    private function salesOrder(int $id): SalesDocument
    {
        $order = $this->salesOrders->find($id);

        return $order !== null && $order->getType() === 'sales_order' ? $order : throw EcommerceRefused::notFound('Sales order not found.');
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
