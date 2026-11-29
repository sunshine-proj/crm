<?php

namespace App\Service\Catalog;

use App\Entity\CatalogCategory;
use App\Entity\CatalogImage;
use App\Entity\CatalogItem;
use App\Entity\Product;
use App\Repository\CatalogImageRepository;
use App\Service\InvoiceMoney;

/** JSON shapes of the catalog API; amounts are decimal strings. */
final class CatalogPresenter
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly CatalogImageRepository $images,
        private readonly StockUnits $units,
        private readonly InvoiceMoney $money,
    ) {
    }

    /** @return array<string, mixed> */
    public function category(CatalogCategory $category): array
    {
        return ['id' => $category->getId(), 'code' => $category->getCode(), 'name' => $category->getName(), 'parent_id' => $category->getParent()?->getId(), 'path' => $category->path(), 'position' => $category->getPosition()];
    }

    /** @return array<string, mixed> */
    public function item(CatalogItem $item, bool $withVariants = true): array
    {
        $data = [
            'id' => $item->getId(), 'code' => $item->getCode(), 'name' => $item->getName(), 'description' => $item->getDescription(),
            'category' => $item->getCategory() === null ? null : $this->category($item->getCategory()),
            'attributes' => $item->getAttributeNames(), 'active' => $item->isActive(), 'updated_at' => $item->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'images' => array_map($this->image(...), $this->images->findBy(['item' => $item], ['position' => 'ASC', 'id' => 'ASC'])),
        ];
        if ($withVariants) {
            $data['variants'] = array_map($this->product(...), $this->catalog->variantsOf($item));
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function image(CatalogImage $image): array
    {
        return ['id' => $image->getId(), 'alt_text' => $image->getAltText(), 'mime_type' => $image->getMimeType(), 'size_bytes' => $image->getSizeBytes(), 'position' => $image->getPosition(), 'sha256' => $image->getSha256()];
    }

    /** @return array<string, mixed> */
    public function product(Product $product): array
    {
        $dimensions = $product->getDimensions();

        return [
            'id' => $product->getId(), 'sku' => $product->getSku(), 'name' => $product->getName(), 'kind' => $product->getKind(), 'active' => $product->isActive(),
            'currency' => $product->getCurrency(), 'unit_price' => $this->money->formatMinor($product->getUnitPriceMinor()),
            'barcode' => $product->getBarcode(), 'catalog_item_id' => $product->getCatalogItem()?->getId(), 'attributes' => (object) $product->getAttributes(),
            'weight_grams' => $product->getWeightGrams(), 'length_mm' => $dimensions['length'], 'width_mm' => $dimensions['width'], 'height_mm' => $dimensions['height'],
            'hs_code' => $product->getHsCode(), 'origin_country' => $product->getOriginCountry(),
            'components' => $product->isBundle() ? array_map(static fn ($component): array => ['product_id' => $component->getComponent()->getId(), 'sku' => $component->getComponent()->getSku(), 'name' => $component->getComponent()->getName(), 'quantity' => $component->getQuantity()], $this->units->componentsOf($product)) : [],
        ];
    }
}
