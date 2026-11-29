<?php

namespace App\Service\Catalog;

use App\Entity\CatalogCategory;
use App\Entity\CatalogImage;
use App\Entity\CatalogItem;
use App\Entity\Product;
use App\Entity\ProductComponent;
use App\Entity\StockMovement;
use App\Repository\CatalogCategoryRepository;
use App\Repository\CatalogImageRepository;
use App\Repository\CatalogItemRepository;
use App\Repository\ProductComponentRepository;
use App\Repository\ProductRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The online catalog: categories, catalog items with their variants (each a Product), the shipping and customs data
 * of products, bundle components and pictures. A product's kind is fixed once it has moved stock or is part of a
 * bundle, so stock history always matches what the product is.
 */
final class CatalogService
{
    public const MAX_IMAGES = 12;
    private const CURRENCIES = ['EUR', 'GBP', 'USD'];

    public function __construct(
        private readonly CatalogCategoryRepository $categories,
        private readonly CatalogItemRepository $items,
        private readonly CatalogImageRepository $images,
        private readonly ProductRepository $products,
        private readonly ProductComponentRepository $components,
        private readonly CatalogImageStorage $storage,
        private readonly StockUnits $units,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $input code, name, parent_id, position */
    public function saveCategory(?CatalogCategory $category, array $input): CatalogCategory
    {
        $parent = null;
        if (($input['parent_id'] ?? null) !== null) {
            $parent = is_int($input['parent_id']) ? $this->categories->find($input['parent_id']) : null;
            if ($parent === null) {
                throw EcommerceRefused::invalid('The parent category does not exist.');
            }
        }
        $position = is_int($input['position'] ?? null) ? $input['position'] : 0;
        if ($category === null) {
            $category = EcommerceRefused::guard(static fn (): CatalogCategory => new CatalogCategory((string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), $parent, $position));
            $this->entityManager->persist($category);
        } else {
            EcommerceRefused::guard(static fn (): CatalogCategory => $category->define((string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), $parent, $position));
        }

        return $this->flushUnique($category, 'Another category already uses this code.');
    }

    /** @param array<string, mixed> $input code, name, description, category_id, attributes, active */
    public function saveItem(?CatalogItem $item, array $input): CatalogItem
    {
        $category = null;
        if (($input['category_id'] ?? null) !== null) {
            $category = is_int($input['category_id']) ? $this->categories->find($input['category_id']) : null;
            if ($category === null) {
                throw EcommerceRefused::invalid('The category does not exist.');
            }
        }
        $attributes = is_array($input['attributes'] ?? null) ? array_values($input['attributes']) : [];
        [$code, $name, $description, $active] = [(string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), is_string($input['description'] ?? null) ? $input['description'] : '', ($input['active'] ?? true) === true];
        if ($item === null) {
            $item = EcommerceRefused::guard(static fn (): CatalogItem => (new CatalogItem($code, $name))->define($code, $name, $description, $category, $attributes, $active));
            $this->entityManager->persist($item);
        } else {
            $before = $item->getAttributeNames();
            EcommerceRefused::guard(static fn (): CatalogItem => $item->define($code, $name, $description, $category, $attributes, $active));
            if ($before !== $item->getAttributeNames() && $this->variantsOf($item) !== []) {
                throw new EcommerceRefused('The item has variants; its attributes are fixed. Add a new catalog item for a different set of attributes.');
            }
        }

        return $this->flushUnique($item, 'Another catalog item already uses this code.');
    }

    /** @return list<Product> */
    public function variantsOf(CatalogItem $item): array
    {
        return $this->products->findBy(['catalogItem' => $item], ['sku' => 'ASC']);
    }

    /**
     * Creates variants of the item, all or none. Each names its SKU, attribute values, currency and price, and may
     * carry the catalog data of describeProduct().
     *
     * @param list<mixed> $variants
     * @return list<Product>
     */
    public function addVariants(CatalogItem $item, array $variants): array
    {
        if ($variants === [] || count($variants) > 200) {
            throw EcommerceRefused::invalid('Add 1 to 200 variants at a time.');
        }
        $taken = array_map(static fn (Product $product): string => self::combination($product->getAttributes()), $this->variantsOf($item));

        return $this->entityManager->wrapInTransaction(function () use ($item, $variants, $taken): array {
            $created = [];
            foreach ($variants as $index => $input) {
                $input = is_array($input) ? $input : [];
                $label = sprintf('Variant %d: ', $index + 1);
                try {
                    $product = $this->newProduct($input, $item->getName().$this->suffix(is_array($input['attributes'] ?? null) ? $input['attributes'] : []));
                    $this->applyCatalog($product, ['catalog_item_id' => $item->getId()] + $input, $item);
                } catch (EcommerceRefused $refused) {
                    throw new EcommerceRefused($label.$refused->getMessage(), $refused->getStatus());
                }
                $combination = self::combination($product->getAttributes());
                if (in_array($combination, $taken, true)) {
                    throw new EcommerceRefused($label.'another variant already has these attribute values.');
                }
                $taken[] = $combination;
                $this->entityManager->persist($product);
                $created[] = $product;
            }
            $this->flushUnique($item, 'A SKU or barcode is already in use.');

            return $created;
        });
    }

    /**
     * New product from master data (sku, name, currency, unit_price, active).
     *
     * @param array<string, mixed> $input
     */
    public function newProduct(array $input, string $defaultName): Product
    {
        $sku = is_string($input['sku'] ?? null) ? trim($input['sku']) : '';
        if ($sku === '' || strlen($sku) > 64) {
            throw EcommerceRefused::invalid('Give the SKU in up to 64 characters.');
        }
        if ($this->products->findOneBy(['sku' => $sku]) !== null) {
            throw new EcommerceRefused(sprintf('SKU %s is already in use.', $sku));
        }
        $product = new Product($sku, $defaultName, 'EUR', 0);
        $this->applyMaster($product, $input + ['name' => $defaultName]);

        return $product;
    }

    /** @param array<string, mixed> $input name, currency, unit_price, description, active (sku stays) */
    public function applyMaster(Product $product, array $input): void
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $currency = is_string($input['currency'] ?? null) ? strtoupper(trim($input['currency'])) : '';
        $price = is_string($input['unit_price'] ?? null) ? $this->money->parseMinor($input['unit_price']) : null;
        if ($name === '' || mb_strlen($name) > 255) {
            throw EcommerceRefused::invalid('Give the product name in up to 255 characters.');
        }
        if (!in_array($currency, self::CURRENCIES, true)) {
            throw EcommerceRefused::invalid('Currency must be one of '.implode(', ', self::CURRENCIES).'.');
        }
        if ($price === null) {
            throw EcommerceRefused::invalid('The unit price is a non-negative amount with at most two decimals.');
        }
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : $product->getDescription();
        $product->update($product->getSku(), $name, $description, $currency, $price, ($input['active'] ?? true) !== false);
    }

    /**
     * Catalog data of a product: kind, barcode, catalog item and attribute values, weight (g), dimensions (mm), HS code
     * and country of origin. Missing keys keep their current value.
     *
     * @param array<string, mixed> $input
     */
    public function describeProduct(Product $product, array $input): Product
    {
        $this->applyCatalog($product, $input);

        return $this->flushUnique($product, 'Another product already uses this barcode.');
    }

    /**
     * Replaces the components of a bundle. Orders already placed keep the components they were sold with.
     *
     * @param list<mixed> $lines product_id, quantity
     * @return list<ProductComponent>
     */
    public function setComponents(Product $bundle, array $lines): array
    {
        if (!$bundle->isBundle()) {
            throw new EcommerceRefused(sprintf('%s is not a bundle; set its kind to bundle first.', $bundle->getSku()));
        }
        if (count($lines) > 50) {
            throw EcommerceRefused::invalid('A bundle has at most 50 components.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($bundle, $lines): array {
            foreach ($this->components->findBy(['bundle' => $bundle]) as $old) {
                $this->entityManager->remove($old);
            }
            $this->entityManager->flush();
            $created = [];
            $seen = [];
            foreach ($lines as $index => $line) {
                $line = is_array($line) ? $line : [];
                $component = is_int($line['product_id'] ?? null) ? $this->products->find($line['product_id']) : null;
                if ($component === null) {
                    throw EcommerceRefused::invalid(sprintf('Component %d: no such product.', $index + 1));
                }
                if ($component === $bundle || isset($seen[$component->getId()])) {
                    throw EcommerceRefused::invalid(sprintf('Component %d: a bundle lists each other product once.', $index + 1));
                }
                if ($component->isGiftCard()) {
                    throw EcommerceRefused::invalid(sprintf('Component %d: gift cards are sold on their own, not in bundles.', $index + 1));
                }
                $seen[$component->getId()] = true;
                $created[] = EcommerceRefused::guard(static fn (): ProductComponent => new ProductComponent($bundle, $component, is_int($line['quantity'] ?? null) ? $line['quantity'] : 0));
                $this->entityManager->persist(end($created));
            }
            $this->entityManager->flush();
            $this->units->forget();

            return $created;
        });
    }

    public function addImage(CatalogItem $item, ?UploadedFile $file, mixed $altText): CatalogImage
    {
        if ($file === null) {
            throw EcommerceRefused::invalid('Attach the picture as "file".');
        }
        $existing = $this->images->findBy(['item' => $item], ['position' => 'DESC']);
        if (count($existing) >= self::MAX_IMAGES) {
            throw new EcommerceRefused(sprintf('A catalog item has at most %d pictures.', self::MAX_IMAGES));
        }
        $alt = is_string($altText) ? $altText : '';
        if (trim($alt) === '' || mb_strlen(trim($alt)) > 255) {
            throw EcommerceRefused::invalid('Describe the picture for people who cannot see it (alt text, up to 255 characters).');
        }
        $stored = EcommerceRefused::guard(fn () => $this->storage->store($file));
        $image = new CatalogImage($item, $stored, $alt, $existing === [] ? 0 : $existing[0]->getPosition() + 1);
        $this->entityManager->persist($image);
        $this->entityManager->flush();

        return $image;
    }

    public function removeImage(CatalogImage $image): void
    {
        $storedName = $image->getStoredName();
        $this->entityManager->remove($image);
        $this->entityManager->flush();
        $this->storage->delete($storedName);
    }

    /** @param array<string, mixed> $input */
    public function applyCatalog(Product $product, array $input, ?CatalogItem $item = null): void
    {
        $kind = array_key_exists('kind', $input) ? (is_string($input['kind']) ? $input['kind'] : '') : $product->getKind();
        if ($kind !== $product->getKind() && $product->getId() !== null && $this->kindIsFixed($product)) {
            throw new EcommerceRefused(sprintf('%s has moved stock or belongs to a bundle; its kind is fixed.', $product->getSku()));
        }
        if ($item === null) {
            $item = $product->getCatalogItem();
            if (array_key_exists('catalog_item_id', $input)) {
                $item = $input['catalog_item_id'] === null ? null : (is_int($input['catalog_item_id']) ? $this->items->find($input['catalog_item_id']) : null);
                if ($input['catalog_item_id'] !== null && $item === null) {
                    throw EcommerceRefused::invalid('The catalog item does not exist.');
                }
            }
        }
        $attributes = array_key_exists('attributes', $input) ? (is_array($input['attributes']) ? $input['attributes'] : []) : $product->getAttributes();
        if ($item !== $product->getCatalogItem() && !array_key_exists('attributes', $input)) {
            $attributes = [];
        }
        $int = static function (string $key, ?int $current) use ($input): ?int {
            if (!array_key_exists($key, $input)) {
                return $current;
            }
            if ($input[$key] === null || $input[$key] === '') {
                return null;
            }
            if (!is_int($input[$key])) {
                throw EcommerceRefused::invalid(sprintf('%s is a whole number.', $key));
            }

            return $input[$key];
        };
        $text = static fn (string $key, ?string $current): ?string => array_key_exists($key, $input) ? (is_string($input[$key]) ? $input[$key] : null) : $current;
        $dimensions = $product->getDimensions();
        if ($item !== null && $item !== $product->getCatalogItem() && $item->getAttributeNames() !== []) {
            foreach ($this->variantsOf($item) as $sibling) {
                if ($sibling !== $product && self::combination($sibling->getAttributes()) === self::combination(array_map('strval', array_filter($attributes, 'is_string')))) {
                    throw new EcommerceRefused('Another variant of the item already has these attribute values.');
                }
            }
        }
        EcommerceRefused::guard(static fn (): Product => $product->describe(
            $kind,
            $text('barcode', $product->getBarcode()),
            $item,
            $attributes,
            $int('weight_grams', $product->getWeightGrams()),
            ['length' => $int('length_mm', $dimensions['length']), 'width' => $int('width_mm', $dimensions['width']), 'height' => $int('height_mm', $dimensions['height'])],
            $text('hs_code', $product->getHsCode()),
            $text('origin_country', $product->getOriginCountry()),
        ));
        $barcode = $product->getBarcode();
        if ($barcode !== null) {
            $owner = $this->products->findOneBy(['barcode' => $barcode]);
            if ($owner !== null && $owner !== $product) {
                throw new EcommerceRefused(sprintf('Barcode %s belongs to %s.', $barcode, $owner->getSku()));
            }
        }
    }

    private function kindIsFixed(Product $product): bool
    {
        return $this->entityManager->getRepository(StockMovement::class)->count(['product' => $product]) > 0
            || $this->components->count(['component' => $product]) > 0
            || $this->components->count(['bundle' => $product]) > 0;
    }

    /** @param array<mixed> $attributes */
    private function suffix(array $attributes): string
    {
        $values = array_filter(array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $attributes));

        return $values === [] ? '' : ' – '.implode(' / ', $values);
    }

    /** @param array<string, string> $attributes */
    private static function combination(array $attributes): string
    {
        ksort($attributes);

        return mb_strtolower(json_encode($attributes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function flushUnique(object $entity, string $message): object
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new EcommerceRefused($message);
        }

        return $entity;
    }
}
