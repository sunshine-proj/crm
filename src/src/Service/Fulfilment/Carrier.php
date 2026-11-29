<?php

namespace App\Service\Fulfilment;

use App\Entity\SalesDocument;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** A parcel carrier: books the parcel and returns its tracking (a label printing carrier adds its label later). */
#[AutoconfigureTag]
interface Carrier
{
    public function code(): string;

    public function name(): string;

    /**
     * @param array<string, mixed> $input what the packer entered (tracking_number, tracking_url)
     * @param array{weight_grams: ?int, dimensions: array<string, ?int>} $parcel
     * @return array{tracking_number: ?string, tracking_url: ?string}
     */
    public function book(SalesDocument $order, array $parcel, array $input): array;
}
