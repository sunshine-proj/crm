<?php

namespace App\Service\Ecommerce;

use App\Entity\TaxCode;
use App\Entity\TaxTreatmentRules;
use App\Repository\EcommerceTaxRateRepository;
use App\Repository\TaxCodeRepository;
use App\Service\JurisdictionGate;
use App\Service\Module\ModuleGate;

/**
 * Decides the VAT treatment of one online order and the tax code its lines use. Tax applies only while the
 * organisation's tax rules are validated (JurisdictionGate); otherwise orders stay untaxed as before.
 *
 *  - domestic: shipped within the organisation's country, or the EU sale is below the OSS registration (standard code)
 *  - oss: consumer distance sale to another EU country with `oss_registered` on (destination rate)
 *  - reverse_charge: business with a VAT number in another EU country (zero rate, buyer accounts for VAT)
 *  - ioss: organisation outside the EU, consignment into the EU up to EUR 150, `ioss_registered` on (destination rate)
 *  - export: destination outside the EU, or an import not covered by IOSS (zero rate)
 *  - voucher: an order of gift cards only (no VAT on the sale, see voucher())
 *  - untaxed: tax not validated, or the destination is unknown (free-text address on a non-domestic order)
 *
 * Every line of an order uses the same code; reduced rates per product are not modelled.
 */
final class TaxTreatment
{
    public function __construct(
        private readonly JurisdictionGate $gate,
        private readonly ModuleGate $modules,
        private readonly EcommerceTaxRateRepository $rates,
        private readonly TaxCodeRepository $taxCodes,
    ) {
    }

    /**
     * @return array{treatment: string, code: ?string, rate_bp: int, rounding: ?string, note: string}
     */
    public function decide(?string $destination, ?string $buyerVatNumber, ?string $buyerCountry, string $currency, int $goodsMinor): array
    {
        $profile = $this->gate->taxProfile();
        if ($profile === null) {
            return $this->untaxed('Tax rules are not validated for the organisation country, so the order carries no tax.');
        }
        $home = $profile['country'];
        $destination = $destination === null ? null : strtoupper($destination);
        if ($destination === null || $destination === $home) {
            return $this->with('domestic', $this->code($profile['tax_code']), $profile['rounding'], $destination === null ? 'No destination country is known; taxed as a domestic sale.' : 'Domestic sale.');
        }
        $homeEu = TaxTreatmentRules::isEu($home);
        $toEu = TaxTreatmentRules::isEu($destination);
        $vat = $buyerVatNumber === null ? '' : preg_replace('/\s+/', '', $buyerVatNumber);
        if ($homeEu && $toEu && $vat !== '' && $buyerCountry !== null && strtoupper($buyerCountry) !== $home) {
            return $this->with('reverse_charge', $this->special('reverse_charge'), $profile['rounding'], sprintf('Intra-EU supply to a business with VAT number %s: reverse charge.', $vat));
        }
        if ($homeEu && $toEu) {
            if ($this->modules->setting('ecommerce', 'oss_registered') === true) {
                return $this->with('oss', $this->destination($destination), $profile['rounding'], sprintf('EU distance sale under the One-Stop Shop: %s VAT.', $destination));
            }

            return $this->with('domestic', $this->code($profile['tax_code']), $profile['rounding'], 'EU distance sale without One-Stop Shop registration: home country VAT.');
        }
        if (!$homeEu && $toEu && $currency === 'EUR' && $goodsMinor <= TaxTreatmentRules::IOSS_LIMIT_EUR_MINOR && $this->modules->setting('ecommerce', 'ioss_registered') === true) {
            return $this->with('ioss', $this->destination($destination), $profile['rounding'], sprintf('Low-value import under the Import One-Stop Shop: %s VAT.', $destination));
        }

        return $this->with('export', $this->special('export'), $profile['rounding'], $toEu ? 'Import into the EU outside IOSS: zero-rated, the buyer pays import VAT.' : sprintf('Export to %s: zero-rated.', $destination));
    }

    /**
     * Gift cards are multi-purpose vouchers: selling one is outside the scope of VAT, which is charged on the goods
     * when the card is spent. Single-purpose vouchers (VAT at issue) are not modelled.
     *
     * @return array{treatment: string, code: ?string, rate_bp: int, rounding: ?string, note: string}
     */
    public function voucher(): array
    {
        return ['treatment' => 'voucher', 'code' => null, 'rate_bp' => 0, 'rounding' => null, 'note' => 'Multi-purpose gift cards: no VAT on the sale; VAT is charged on what they are spent on.'];
    }

    /** @return array{treatment: string, code: ?string, rate_bp: int, rounding: ?string, note: string} */
    private function with(string $treatment, TaxCode $code, string $rounding, string $note): array
    {
        return ['treatment' => $treatment, 'code' => $code->getCode(), 'rate_bp' => $code->getRateBasisPoints(), 'rounding' => $rounding, 'note' => $note];
    }

    /** @return array{treatment: string, code: ?string, rate_bp: int, rounding: ?string, note: string} */
    private function untaxed(string $note): array
    {
        return ['treatment' => 'untaxed', 'code' => null, 'rate_bp' => 0, 'rounding' => null, 'note' => $note];
    }

    private function code(string $code): TaxCode
    {
        $taxCode = $this->taxCodes->findOneBy(['code' => strtoupper($code)]);
        if ($taxCode === null || !$taxCode->isActive()) {
            throw new EcommerceRefused(sprintf('Tax code %s is not configured or inactive. An administrator can create it under Settings → Jurisdiction.', $code));
        }

        return $taxCode;
    }

    private function destination(string $country): TaxCode
    {
        $rate = $this->rates->findOneBy(['kind' => 'destination', 'country' => $country]);
        if ($rate === null || !$rate->getTaxCode()->isActive()) {
            throw new EcommerceRefused(sprintf('No active destination VAT code is set for %s. Finance sets it under E-commerce → Tax.', $country));
        }

        return $rate->getTaxCode();
    }

    private function special(string $kind): TaxCode
    {
        $rate = $this->rates->findOneBy(['kind' => $kind, 'country' => '']);
        if ($rate === null || !$rate->getTaxCode()->isActive()) {
            throw new EcommerceRefused(sprintf('No active zero-rate code is set for %s. Finance sets it under E-commerce → Tax.', $kind === 'export' ? 'exports' : 'the reverse charge'));
        }

        return $rate->getTaxCode();
    }
}
