<?php

namespace App\Service\Fulfilment;

use App\Entity\Warehouse;
use App\Repository\ChannelWarehouseRepository;
use App\Repository\OnlineOrderRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Ecommerce\StockReservations;
use App\Service\Module\ModuleGate;

/**
 * When stock arrives in a warehouse (goods receipt, customer return, stock found), online orders waiting for it are
 * served first come, first served: each is allocated again, so its backorder is reserved and can ship. Orders that
 * hold stock only once paid are left until payment.
 */
final class BackorderAllocator
{
    public function __construct(
        private readonly OnlineOrderRepository $orders,
        private readonly ChannelWarehouseRepository $channelWarehouses,
        private readonly StockReservations $reservations,
        private readonly OnlineOrderService $service,
        private readonly ModuleGate $modules,
    ) {
    }

    /**
     * @param list<int> $productIds products whose stock went up
     * @return int orders that reserved more
     */
    public function afterStockIn(Warehouse $warehouse, array $productIds, string $actor): int
    {
        if (!$this->modules->isEnabled('ecommerce') || $productIds === []) {
            return 0;
        }
        $onPayment = $this->modules->setting('ecommerce', 'reserve_on_payment') === true;
        $served = 0;
        foreach ($this->orders->findBy(['status' => 'open'], ['placedAt' => 'ASC', 'id' => 'ASC'], 1000) as $order) {
            $channel = $order->getChannel();
            if (!in_array($warehouse, $this->reservations->warehousesOf($channel), true) || ($onPayment && $order->getPaymentStatus() !== 'paid')) {
                continue;
            }
            $waiting = $this->reservations->outstanding($order);
            if (array_intersect(array_keys($waiting), $productIds) === [] || !in_array($order->getSalesOrder()->getStatus(), ['open', 'partially_shipped'], true)) {
                continue;
            }
            $before = array_sum($waiting);
            try {
                $this->service->allocate($order, $actor);
            } catch (EcommerceRefused) {
                continue;
            }
            if (array_sum($this->reservations->outstanding($order)) < $before) {
                ++$served;
            }
        }

        return $served;
    }
}
