<?php

namespace App\Controller;

use App\Entity\CatalogImage;
use App\Entity\CatalogItem;
use App\Entity\Product;
use App\Repository\CatalogCategoryRepository;
use App\Repository\CatalogImageRepository;
use App\Repository\CatalogItemRepository;
use App\Repository\ProductRepository;
use App\Service\Catalog\CatalogCsv;
use App\Service\Catalog\CatalogImageStorage;
use App\Service\Catalog\CatalogPresenter;
use App\Service\Catalog\CatalogService;
use App\Service\Ecommerce\EcommerceRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The online catalog (module ecommerce): categories, catalog items with variants, product shipping and customs data,
 * bundles, pictures, and CSV import and export. Customer service reads it; e-commerce managers change it.
 */
#[Route('/api/ecommerce/catalog', name: 'api_ecommerce_catalog_')]
#[IsGranted('ROLE_CUSTOMER_SERVICE')]
final class CatalogController extends AbstractController
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly CatalogPresenter $presenter,
        private readonly CatalogCsv $csv,
        private readonly CatalogImageStorage $storage,
        private readonly CatalogCategoryRepository $categories,
        private readonly CatalogItemRepository $items,
        private readonly CatalogImageRepository $images,
        private readonly ProductRepository $products,
    ) {
    }

    #[Route('/categories', name: 'categories_list', methods: ['GET'])]
    public function categories(): JsonResponse
    {
        return $this->json(array_map($this->presenter->category(...), $this->categories->findBy([], ['position' => 'ASC', 'name' => 'ASC'])));
    }

    #[Route('/categories', name: 'categories_create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function createCategory(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->category($this->catalog->saveCategory(null, $this->body($request))), Response::HTTP_CREATED);
    }

    #[Route('/categories/{id<\d+>}', name: 'categories_update', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function updateCategory(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->category($this->catalog->saveCategory($this->categories->find($id) ?? throw EcommerceRefused::notFound('Category not found.'), $this->body($request))));
    }

    #[Route('/items', name: 'items_list', methods: ['GET'])]
    public function items(): JsonResponse
    {
        return $this->json(array_map(fn (CatalogItem $item): array => $this->presenter->item($item), $this->items->findBy([], ['name' => 'ASC'])));
    }

    #[Route('/items', name: 'items_create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function createItem(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->item($this->catalog->saveItem(null, $this->body($request))), Response::HTTP_CREATED);
    }

    #[Route('/items/{id<\d+>}', name: 'items_show', methods: ['GET'])]
    public function item(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->item($this->findItem($id)));
    }

    #[Route('/items/{id<\d+>}', name: 'items_update', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function updateItem(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->item($this->catalog->saveItem($this->findItem($id), $this->body($request))));
    }

    /** Creates variants, all or none: [{sku, attributes, currency, unit_price, ...catalog data}]. */
    #[Route('/items/{id<\d+>}/variants', name: 'variants_create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function addVariants(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $variants = $this->body($request)['variants'] ?? null;
            $this->catalog->addVariants($this->findItem($id), is_array($variants) ? array_values($variants) : []);

            return $this->presenter->item($this->findItem($id));
        }, Response::HTTP_CREATED);
    }

    #[Route('/products/{id<\d+>}', name: 'products_show', methods: ['GET'])]
    public function product(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->product($this->findProduct($id)));
    }

    #[Route('/products/{id<\d+>}', name: 'products_describe', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function describe(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->product($this->catalog->describeProduct($this->findProduct($id), $this->body($request))));
    }

    #[Route('/products/{id<\d+>}/components', name: 'components_save', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function components(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $product = $this->findProduct($id);
            $lines = $this->body($request)['components'] ?? null;
            $this->catalog->setComponents($product, is_array($lines) ? array_values($lines) : []);

            return $this->presenter->product($product);
        });
    }

    #[Route('/items/{id<\d+>}/images', name: 'images_create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function addImage(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->presenter->image($this->catalog->addImage($this->findItem($id), $request->files->get('file'), $request->request->get('alt_text'))), Response::HTTP_CREATED);
    }

    #[Route('/items/{id<\d+>}/images/{image<\d+>}', name: 'images_file', methods: ['GET'])]
    public function imageFile(int $id, int $image): Response
    {
        try {
            $found = $this->findImage($id, $image);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return self::serve($this->storage->path($found->getStoredName()), $found);
    }

    #[Route('/items/{id<\d+>}/images/{image<\d+>}', name: 'images_delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function deleteImage(int $id, int $image): Response
    {
        try {
            $this->catalog->removeImage($this->findImage($id, $image));
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    public function export(): Response
    {
        return new Response($this->csv->export(), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="catalog.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** CSV in the body (text/csv); ?dry_run=1 checks the file without storing anything. */
    #[Route('/import', name: 'import', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function import(Request $request): JsonResponse
    {
        try {
            $result = $this->csv->import($request->getContent(), $request->query->getBoolean('dry_run'));
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
        if ($result['errors'] !== []) {
            return $this->json(['error' => 'The file has errors; nothing was imported.'] + $result, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($result);
    }

    /** Serves a catalog picture with its detected type; shared with the storefront. */
    public static function serve(string $path, CatalogImage $image): Response
    {
        if (!is_file($path)) {
            return new JsonResponse(['error' => 'Picture file missing.'], Response::HTTP_NOT_FOUND);
        }
        $response = new BinaryFileResponse($path, Response::HTTP_OK, ['Content-Type' => $image->getMimeType(), 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'picture-'.$image->getId());
        $response->setEtag($image->getSha256());

        return $response;
    }

    /** @param callable(): array<mixed> $operation */
    private function respond(callable $operation, int $status = Response::HTTP_OK): JsonResponse
    {
        try {
            return $this->json($operation(), $status);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);
        if (!is_array($body)) {
            throw EcommerceRefused::invalid('Send a JSON object.');
        }

        return $body;
    }

    private function findItem(int $id): CatalogItem
    {
        return $this->items->find($id) ?? throw EcommerceRefused::notFound('Catalog item not found.');
    }

    private function findProduct(int $id): Product
    {
        return $this->products->find($id) ?? throw EcommerceRefused::notFound('Product not found.');
    }

    private function findImage(int $item, int $image): CatalogImage
    {
        $found = $this->images->find($image);
        if ($found === null || $found->getItem()->getId() !== $item) {
            throw EcommerceRefused::notFound('Picture not found.');
        }

        return $found;
    }
}
