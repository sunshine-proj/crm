<?php

namespace App\Service\Sales;

use App\Entity\SalesDocument;
use App\Entity\Shipment;
use App\Repository\OnlineOrderRepository;
use App\Repository\ShipmentRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderInvoicing;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Payments\PaymentService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Records a shipment of a sales order: lines no larger than what is still unshipped, bundles with the components they
 * were sold with, and the order's status (partly shipped, shipped). For an online order it writes the timeline,
 * captures card payments held for shipment and creates the invoice when the settings ask for it.
 */
final class ShipmentRecorder
{
    public function __construct(
        private readonly ShipmentRepository $shipments,
        private readonly OnlineOrderRepository $onlineOrders,
        private readonly OnlineOrderService $onlineOrderService,
        private readonly OnlineOrderInvoicing $invoicing,
        private readonly PaymentService $payments,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array<int, int> quantity still to ship per product id */
    public function unshipped(SalesDocument $order): array
    {
        $left = [];
        foreach ($order->getItems() as $line) {
            $left[$line['product_id']] = ($left[$line['product_id']] ?? 0) + $line['quantity'];
        }
        foreach ($this->shipments->findForOrder((int) $order->getId()) as $shipment) {
            foreach ($shipment->getItems() as $line) {
                $left[$line['product_id']] = ($left[$line['product_id']] ?? 0) - $line['quantity'];
            }
        }

        return array_filter($left, static fn (int $quantity): bool => $quantity > 0);
    }

    /**
     * @param list<mixed> $requested [{product_id, quantity}]
     * @param array{carrier?: string, tracking_number?: ?string, tracking_url?: ?string, weight_grams?: ?int, dimensions?: array<string, ?int>}|null $parcel
     * @throws \InvalidArgumentException for malformed lines (400)
     * @throws \DomainException for lines the order cannot ship (409)
     */
    public function record(SalesDocument $order, array $requested, \DateTimeImmutable $shippedAt, ?string $reference, string $actor, ?array $parcel = null): Shipment
    {
        if (!in_array($order->getStatus(), ['open', 'partially_shipped'], true)) {
            throw new \DomainException('This sales order cannot accept shipments.');
        }
        $unshipped = $this->unshipped($order);
        $lines = [];
        $seen = [];
        foreach ($requested as $line) {
            $productId = is_array($line) ? ($line['product_id'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;
            $ordered = false;
            foreach ($order->getItems() as $orderLine) {
                $ordered = $ordered || $orderLine['product_id'] === $productId;
            }
            if (!is_int($productId) || !is_int($quantity) || $quantity < 1 || isset($seen[$productId]) || !$ordered) {
                throw new \InvalidArgumentException('Shipment lines require unique order product ids and positive integer quantities.');
            }
            if ($quantity > ($unshipped[$productId] ?? 0)) {
                throw new \DomainException('Shipment quantity exceeds the unshipped order quantity.');
            }
            $description = '';
            $components = [];
            foreach ($order->getItems() as $orderLine) {
                if ($orderLine['product_id'] === $productId) {
                    $description = $orderLine['description'];
                    // A bundle ships the components it was sold with.
                    $components = isset($orderLine['components']) ? ['components' => $orderLine['components']] : [];
                    break;
                }
            }
            $lines[] = ['product_id' => $productId, 'description' => $description, 'quantity' => $quantity] + $components;
            $unshipped[$productId] -= $quantity;
            $seen[$productId] = true;
        }
        if ($lines === []) {
            throw new \InvalidArgumentException('At least one shipment line is required.');
        }
        $shipment = new Shipment($order, $lines, $shippedAt, $reference);
        if ($parcel !== null) {
            $shipment->ship($parcel['carrier'] ?? 'manual', $parcel['tracking_number'] ?? null, $parcel['tracking_url'] ?? null, $parcel['weight_grams'] ?? null, $parcel['dimensions'] ?? []);
        }
        $this->entityManager->persist($shipment);
        $complete = array_filter($unshipped) === [];
        $order->setStatus($complete ? 'shipped' : 'partially_shipped');
        $this->entityManager->flush();

        $online = $this->onlineOrders->findOneBy(['salesOrder' => $order]);
        if ($online !== null) {
            $tracking = $shipment->getTrackingNumber() !== null ? sprintf(' (%s %s)', $shipment->getCarrier(), $shipment->getTrackingNumber()) : '';
            $this->onlineOrderService->event($online, 'shipped', sprintf('Shipment %s recorded%s%s.', $shipment->getReference() ?? '#'.$shipment->getId(), $tracking, $complete ? '; everything has shipped' : ''), $actor);
            if ($complete) {
                $this->payments->captureOnShipment($online, $actor);
                // Invoiced on payment already: the order is now complete.
                if ($this->invoicing->existing($online) !== null) {
                    $order->setStatus('invoiced');
                } else {
                    try {
                        $this->invoicing->automatically($online, OnlineOrderInvoicing::ON_SHIPMENT, $actor, $this->onlineOrderService);
                    } catch (EcommerceRefused $refused) {
                        $this->onlineOrderService->event($online, 'invoice_failed', 'The invoice could not be created: '.$refused->getMessage(), $actor);
                    }
                }
            }
            $this->entityManager->flush();
        }

        return $shipment;
    }
}
