<?php

namespace App\Entity;

/** Reference data for the VAT treatment of online sales. */
final class TaxTreatmentRules
{
    /** EU member states (ISO 3166-1 alpha-2; Greece is GR here, EL only in VAT numbers). */
    public const EU_COUNTRIES = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** IOSS covers consignments of goods with an intrinsic value up to EUR 150. */
    public const IOSS_LIMIT_EUR_MINOR = 15000;

    public static function isEu(?string $country): bool
    {
        return $country !== null && in_array(strtoupper($country), self::EU_COUNTRIES, true);
    }
}
