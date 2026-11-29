<?php

namespace App\Service\Fulfilment;

use App\Entity\SalesDocument;

/** Any carrier without an integration: the packer books the parcel elsewhere and types in its tracking number. */
final class ManualCarrier implements Carrier
{
    public function code(): string
    {
        return 'manual';
    }

    public function name(): string
    {
        return 'Manual (tracking number entered by hand)';
    }

    public function book(SalesDocument $order, array $parcel, array $input): array
    {
        $number = is_string($input['tracking_number'] ?? null) && trim($input['tracking_number']) !== '' ? trim($input['tracking_number']) : null;
        $url = is_string($input['tracking_url'] ?? null) && trim($input['tracking_url']) !== '' ? trim($input['tracking_url']) : null;

        return ['tracking_number' => $number, 'tracking_url' => $url];
    }
}
