<?php

namespace App\Entity;

/**
 * A validated postal address (value object). The country is an ISO 3166-1 alpha-2 code; online orders keep it as the
 * destination for tax.
 */
final class PostalAddress
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $company,
        public readonly string $line1,
        public readonly ?string $line2,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly ?string $region,
        public readonly string $country,
    ) {
    }

    /** @param array<string, mixed> $input name, company, line1, line2, postal_code, city, region, country */
    public static function fromArray(array $input, string $label = 'address'): self
    {
        $text = static function (string $key, int $max, bool $required) use ($input, $label): ?string {
            $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
            if ($value === '') {
                if ($required) {
                    throw new \InvalidArgumentException(sprintf('The %s needs %s.', $label, str_replace('_', ' ', $key)));
                }

                return null;
            }
            if (mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
                throw new \InvalidArgumentException(sprintf('The %s %s has at most %d characters on one line.', $label, str_replace('_', ' ', $key), $max));
            }

            return $value;
        };
        $country = strtoupper((string) $text('country', 2, true));
        if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new \InvalidArgumentException(sprintf('The %s country is a two-letter ISO code.', $label));
        }

        return new self((string) $text('name', 180, true), $text('company', 180, false), (string) $text('line1', 180, true), $text('line2', 180, false), (string) $text('postal_code', 20, true), (string) $text('city', 120, true), $text('region', 120, false), $country);
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['name' => $this->name, 'company' => $this->company, 'line1' => $this->line1, 'line2' => $this->line2, 'postal_code' => $this->postalCode, 'city' => $this->city, 'region' => $this->region, 'country' => $this->country];
    }

    /** The address as printed on a label, one part per line. */
    public function format(): string
    {
        return implode("\n", array_filter([$this->name, $this->company, $this->line1, $this->line2, trim($this->postalCode.' '.$this->city), $this->region, $this->country], static fn (?string $line): bool => $line !== null && $line !== ''));
    }
}
