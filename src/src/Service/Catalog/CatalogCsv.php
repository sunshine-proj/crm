<?php

namespace App\Service\Catalog;

use App\Entity\Product;
use App\Repository\CatalogItemRepository;
use App\Repository\ProductRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Catalog import and export as CSV, one row per product (variant). Import matches rows by SKU, creates or updates
 * them all in one transaction, and reports every faulty row instead of storing part of the file. Export neutralizes
 * cells that a spreadsheet would run as a formula.
 */
final class CatalogCsv
{
    public const COLUMNS = ['sku', 'name', 'kind', 'catalog_item', 'attributes', 'barcode', 'weight_grams', 'length_mm', 'width_mm', 'height_mm', 'hs_code', 'origin_country', 'currency', 'unit_price', 'active'];
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 2097152;
    private const MAX_REPORTED = 50;

    public function __construct(
        private readonly ProductRepository $products,
        private readonly CatalogItemRepository $items,
        private readonly CatalogService $catalog,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function export(): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($this->products->findBy([], ['sku' => 'ASC']) as $product) {
            $dimensions = $product->getDimensions();
            $attributes = [];
            foreach ($product->getAttributes() as $name => $value) {
                $attributes[] = $name.'='.$value;
            }
            fputcsv($handle, array_map(self::cell(...), [
                $product->getSku(), $product->getName(), $product->getKind(), $product->getCatalogItem()?->getCode() ?? '', implode('|', $attributes),
                $product->getBarcode() ?? '', $product->getWeightGrams() ?? '', $dimensions['length'] ?? '', $dimensions['width'] ?? '', $dimensions['height'] ?? '',
                $product->getHsCode() ?? '', $product->getOriginCountry() ?? '', $product->getCurrency(), $this->money->formatMinor($product->getUnitPriceMinor()), $product->isActive() ? 'yes' : 'no',
            ]), ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return array{created: int, updated: int, errors: list<string>, dry_run: bool}
     */
    public function import(string $csv, bool $dryRun): array
    {
        if ($csv === '' || strlen($csv) > self::MAX_BYTES) {
            throw EcommerceRefused::invalid('Send a CSV file of up to 2 MB.');
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw EcommerceRefused::invalid('The file must be UTF-8 encoded.');
        }
        $rows = $this->rows($csv);
        $errors = [];
        $result = ['created' => 0, 'updated' => 0];
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $seen = [];
            foreach ($rows as $number => $row) {
                try {
                    $sku = trim($row['sku'] ?? '');
                    if (isset($seen[strtolower($sku)])) {
                        throw EcommerceRefused::invalid('the SKU appears twice in the file.');
                    }
                    $seen[strtolower($sku)] = true;
                    $this->importRow($row, $result);
                    $this->entityManager->flush();
                } catch (EcommerceRefused|\InvalidArgumentException $problem) {
                    $errors[] = sprintf('Row %d: %s', $number, $problem->getMessage());
                    if (count($errors) >= self::MAX_REPORTED) {
                        $errors[] = 'Further rows were not checked.';
                        break;
                    }
                    // Forget the faulty row's changes so the next rows are checked on a clean state.
                    foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                        $this->entityManager->detach($entity);
                    }
                }
            }
            if ($errors !== [] || $dryRun) {
                $connection->rollBack();
                $this->entityManager->clear();
            } else {
                $connection->commit();
            }
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->clear();
            throw $failure;
        }

        return $result + ['errors' => $errors, 'dry_run' => $dryRun];
    }

    /**
     * @param array<string, string> $row
     * @param array{created: int, updated: int} $result
     */
    private function importRow(array $row, array &$result): void
    {
        $sku = trim($row['sku'] ?? '');
        $product = $sku === '' ? null : $this->products->findOneBy(['sku' => $sku]);
        $master = ['sku' => $sku, 'name' => $row['name'] ?? '', 'currency' => $row['currency'] ?? '', 'unit_price' => trim($row['unit_price'] ?? ''), 'active' => $this->flag($row['active'] ?? '')];
        if ($product === null) {
            $product = $this->catalog->newProduct($master, $master['name']);
            $this->entityManager->persist($product);
            ++$result['created'];
        } else {
            $this->catalog->applyMaster($product, $master);
            ++$result['updated'];
        }
        $itemCode = strtolower(trim($row['catalog_item'] ?? ''));
        $item = null;
        if ($itemCode !== '') {
            $item = $this->items->findOneBy(['code' => $itemCode]) ?? throw EcommerceRefused::invalid(sprintf('no catalog item with code %s.', $itemCode));
        }
        $attributes = [];
        foreach (array_filter(explode('|', $row['attributes'] ?? ''), static fn (string $pair): bool => trim($pair) !== '') as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $attributes[strtolower(trim($name))] = trim($value);
        }
        $this->catalog->applyCatalog($product, [
            'kind' => trim($row['kind'] ?? '') === '' ? 'physical' : trim($row['kind']),
            'catalog_item_id' => $item?->getId(),
            'attributes' => $attributes,
            'barcode' => $row['barcode'] ?? '',
            'weight_grams' => $this->number($row['weight_grams'] ?? '', 'weight_grams'),
            'length_mm' => $this->number($row['length_mm'] ?? '', 'length_mm'),
            'width_mm' => $this->number($row['width_mm'] ?? '', 'width_mm'),
            'height_mm' => $this->number($row['height_mm'] ?? '', 'height_mm'),
            'hs_code' => $row['hs_code'] ?? '',
            'origin_country' => $row['origin_country'] ?? '',
        ], $item);
    }

    /** @return array<int, array<string, string>> rows by line number */
    private function rows(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($handle);
        $header = fgetcsv($handle, null, ',', '"', '');
        $header = is_array($header) ? array_map(static fn (?string $name): string => strtolower(trim((string) $name)), $header) : [];
        $missing = array_diff(['sku', 'name', 'currency', 'unit_price'], $header);
        $unknown = array_diff($header, self::COLUMNS);
        if ($missing !== [] || $unknown !== []) {
            fclose($handle);
            throw EcommerceRefused::invalid(($missing !== [] ? 'Missing columns: '.implode(', ', $missing).'. ' : '').($unknown !== [] ? 'Unknown columns: '.implode(', ', $unknown).'. ' : '').'Columns are '.implode(', ', self::COLUMNS).'.');
        }
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            ++$line;
            if ($cells === [null] || $cells === ['']) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);
                throw EcommerceRefused::invalid(sprintf('A file has at most %d rows.', self::MAX_ROWS));
            }
            $cells = array_pad(array_map(static fn (?string $cell): string => (string) $cell, $cells), count($header), '');
            $rows[$line] = array_combine($header, array_slice($cells, 0, count($header)));
        }
        fclose($handle);
        if ($rows === []) {
            throw EcommerceRefused::invalid('The file has no product rows.');
        }

        return $rows;
    }

    private function flag(string $value): bool
    {
        return !in_array(strtolower(trim($value)), ['no', 'false', '0', 'n'], true);
    }

    private function number(string $value, string $column): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{1,9}$/D', $value) !== 1) {
            throw EcommerceRefused::invalid(sprintf('%s is a whole number.', $column));
        }

        return (int) $value;
    }

    /** Cells a spreadsheet would read as a formula get a leading apostrophe. */
    private static function cell(string|int $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
