<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelListing;
use App\Entity\Product;
use App\Entity\SalesChannel;
use App\Repository\ChannelListingRepository;
use App\Repository\ClientRepository;
use App\Repository\WarehouseRepository;
use App\Service\InvoiceMoney;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/** Sales channels and what they offer: the products listed on each channel, at which price, published or not. */
final class ChannelService
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly WarehouseRepository $warehouses,
        private readonly ChannelListingRepository $listings,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $input code, name, kind, currency, client_id, warehouse_id, allow_backorders, active */
    public function save(?SalesChannel $channel, array $input): SalesChannel
    {
        $client = is_int($input['client_id'] ?? null) ? $this->clients->find($input['client_id']) : null;
        $warehouse = is_int($input['warehouse_id'] ?? null) ? $this->warehouses->find($input['warehouse_id']) : null;
        if ($client === null || $warehouse === null) {
            throw EcommerceRefused::invalid('Choose the client account the channel bills to and the warehouse it sells from.');
        }
        if ($channel !== null && $channel->getCurrency() !== strtoupper(trim((string) ($input['currency'] ?? ''))) && $this->entityManager->getRepository(\App\Entity\OnlineOrder::class)->count(['channel' => $channel]) > 0) {
            throw new EcommerceRefused('The channel has orders; its currency is fixed.');
        }
        [$code, $name, $kind, $currency] = [(string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), (string) ($input['kind'] ?? ''), (string) ($input['currency'] ?? '')];
        $backorders = ($input['allow_backorders'] ?? false) === true;
        $active = ($input['active'] ?? true) === true;
        if ($channel === null) {
            $channel = EcommerceRefused::guard(static fn (): SalesChannel => (new SalesChannel($code, $name, $kind, $currency, $client, $warehouse))->define($code, $name, $kind, $currency, $client, $warehouse, $backorders, $active));
            $this->entityManager->persist($channel);
        } else {
            EcommerceRefused::guard(static fn (): SalesChannel => $channel->define($code, $name, $kind, $currency, $client, $warehouse, $backorders, $active));
        }
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new EcommerceRefused('Another channel already uses this code.');
        }

        return $channel;
    }

    public function list(SalesChannel $channel, Product $product, mixed $price, mixed $published, mixed $safetyStock = 0): ChannelListing
    {
        $minor = is_string($price) ? $this->money->parseMinor($price) : null;
        if ($minor === null) {
            throw EcommerceRefused::invalid('Price must be a non-negative amount with at most two decimals.');
        }
        $safetyStock ??= 0;
        if (!is_int($safetyStock)) {
            throw EcommerceRefused::invalid(sprintf('Safety stock is a whole number from 0 to %d.', ChannelListing::MAX_SAFETY_STOCK));
        }
        $listing = $this->listings->findOneBy(['channel' => $channel, 'product' => $product]);
        if ($listing === null) {
            $listing = EcommerceRefused::guard(static fn (): ChannelListing => new ChannelListing($channel, $product, $minor, $published === true, $safetyStock));
            $this->entityManager->persist($listing);
        } else {
            EcommerceRefused::guard(static fn (): ChannelListing => $listing->offer($minor, $published === true, $safetyStock));
        }
        $this->entityManager->flush();

        return $listing;
    }
}
