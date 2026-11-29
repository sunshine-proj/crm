<?php

namespace App\Controller;

use App\Entity\FulfilmentPartner;
use App\Entity\SalesDocument;
use App\Repository\FulfilmentPartnerRepository;
use App\Repository\ProductRepository;
use App\Repository\SalesDocumentRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\StockReservations;
use App\Service\Fulfilment\FulfilmentService;
use App\Service\Sales\SalesDispatch;
use App\Service\Sales\ShipmentRecorder;
use App\Service\Security\SecretBox;
use App\Service\StockLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What 3PL and dropship partners send back (module fulfilment, no user session, signed with the partner's secret
 * like the channel connector): shipment confirmations, recorded and dispatched from the partner's warehouse, and
 * stock levels, which set that warehouse's stock (never below what is reserved for online orders).
 */
#[Route('/api/connectors/fulfilment/{code}', name: 'api_connectors_fulfilment_', requirements: ['code' => '[A-Za-z0-9_-]{1,32}'])]
final class FulfilmentConnectorController extends AbstractController
{
    public function __construct(
        private readonly FulfilmentPartnerRepository $partners,
        private readonly SalesDocumentRepository $salesOrders,
        private readonly ProductRepository $products,
        private readonly ShipmentRecorder $recorder,
        private readonly SalesDispatch $dispatch,
        private readonly FulfilmentService $fulfilment,
        private readonly StockLedger $stock,
        private readonly StockReservations $reservations,
        private readonly SecretBox $secrets,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'limiter.connector')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** {order_number, shipped_at?, carrier?, tracking_number?, tracking_url?, lines: [{sku, quantity}]} */
    #[Route('/shipments', name: 'shipments', methods: ['POST'])]
    public function shipment(string $code, Request $request): JsonResponse
    {
        return $this->signed($code, $request, function (FulfilmentPartner $partner, array $body): JsonResponse {
            $order = $this->salesOrders->findOneBy(['documentNumber' => is_string($body['order_number'] ?? null) ? $body['order_number'] : '', 'type' => 'sales_order']);
            if (!$order instanceof SalesDocument) {
                throw EcommerceRefused::notFound('No sales order with this number.');
            }
            $lines = [];
            foreach (is_array($body['lines'] ?? null) ? $body['lines'] : [] as $line) {
                $product = is_array($line) && is_string($line['sku'] ?? null) ? $this->products->findOneBy(['sku' => $line['sku']]) : null;
                $lines[] = ['product_id' => $product?->getId(), 'quantity' => is_array($line) ? ($line['quantity'] ?? null) : null];
            }
            $shippedAt = is_string($body['shipped_at'] ?? null) ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $body['shipped_at']) ?: new \DateTimeImmutable('today')) : new \DateTimeImmutable('today');
            $actor = 'partner:'.$partner->getCode();
            $shipment = $this->entityManager->wrapInTransaction(function () use ($order, $lines, $shippedAt, $body, $partner, $actor) {
                try {
                    $shipment = $this->recorder->record($order, $lines, $shippedAt, is_string($body['reference'] ?? null) ? mb_substr($body['reference'], 0, 64) : null, $actor, ['carrier' => is_string($body['carrier'] ?? null) ? mb_substr($body['carrier'], 0, 32) : $partner->getCode(), 'tracking_number' => is_string($body['tracking_number'] ?? null) ? $body['tracking_number'] : null, 'tracking_url' => is_string($body['tracking_url'] ?? null) ? $body['tracking_url'] : null]);
                    $this->dispatch->dispatch($shipment, $partner->getWarehouse(), $shippedAt, $actor);
                } catch (\InvalidArgumentException $exception) {
                    throw EcommerceRefused::invalid($exception->getMessage());
                } catch (\DomainException $exception) {
                    throw new EcommerceRefused($exception->getMessage());
                }
                $this->fulfilment->tracked($order, $shipment);

                return $shipment;
            });

            return $this->json(['shipment_id' => $shipment->getId(), 'order_number' => $order->getDocumentNumber()], Response::HTTP_CREATED);
        });
    }

    /** {items: [{sku, quantity}]}: the partner's stock now; the difference is booked as an adjustment. */
    #[Route('/stock', name: 'stock', methods: ['POST'])]
    public function stock(string $code, Request $request): JsonResponse
    {
        return $this->signed($code, $request, function (FulfilmentPartner $partner, array $body): JsonResponse {
            $warehouse = $partner->getWarehouse();
            $results = [];
            foreach (array_slice(is_array($body['items'] ?? null) ? $body['items'] : [], 0, 5000) as $item) {
                $sku = is_array($item) && is_string($item['sku'] ?? null) ? $item['sku'] : '';
                $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;
                $product = $sku === '' ? null : $this->products->findOneBy(['sku' => $sku]);
                if ($product === null || !is_int($quantity) || $quantity < 0 || $product->getKind() !== 'physical') {
                    $results[] = ['sku' => $sku, 'status' => 'refused', 'message' => 'Unknown physical product or quantity not a whole number.'];
                    continue;
                }
                try {
                    $delta = $this->entityManager->wrapInTransaction(function () use ($product, $warehouse, $quantity, $partner): int {
                        $this->entityManager->lock($warehouse, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                        $delta = $quantity - $this->stock->onHand($product, $warehouse);
                        if ($delta !== 0) {
                            $this->stock->record($product, $warehouse, $delta > 0 ? 'adjustment_in' : 'adjustment_out', $delta, 'adjustment', null, new \DateTimeImmutable('today'), 'Stock level from '.$partner->getName());
                            if ($delta < 0) {
                                $this->reservations->assertCovered($product, $warehouse, -$delta);
                            }
                            $this->entityManager->flush();
                        }

                        return $delta;
                    });
                    $results[] = ['sku' => $sku, 'status' => 'ok', 'change' => $delta];
                } catch (\DomainException|\InvalidArgumentException $exception) {
                    $results[] = ['sku' => $sku, 'status' => 'refused', 'message' => $exception->getMessage()];
                    if (!$this->entityManager->isOpen()) {
                        break;
                    }
                }
            }

            return $this->json(['items' => $results]);
        });
    }

    /** @param callable(FulfilmentPartner, array<string, mixed>): JsonResponse $handle */
    private function signed(string $code, Request $request, callable $handle): JsonResponse
    {
        $partner = $this->partners->findOneBy(['code' => strtoupper($code), 'active' => true]);
        if ($partner === null) {
            return $this->json(['error' => 'Signature check failed.'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->limiter->create('partner-'.$partner->getId())->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many requests; slow down.'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60']);
        }
        $content = $request->getContent();
        if (strlen($content) > 1048576) {
            return $this->json(['error' => 'The body is larger than 1 MB.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            $secret = $this->secrets->open($partner->getSealedSecret());
        } catch (\RuntimeException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNAUTHORIZED);
        }
        if (!SecretBox::verify($secret, $request->headers->get('X-Crm-Signature'), $content, time())) {
            return $this->json(['error' => 'Signature check failed.'], Response::HTTP_UNAUTHORIZED);
        }
        $body = json_decode($content, true);
        if (!is_array($body)) {
            return $this->json(['error' => 'The body is not a JSON object.'], Response::HTTP_BAD_REQUEST);
        }
        try {
            return $handle($partner, $body);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
    }
}
