<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Repository\ProductRepository;
use App\Repository\WarehouseRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Inventory\StockTransfer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Stock transfers between warehouses (stock handlers) and marking a warehouse as a project's site store (administrators). */
#[Route('/api/inventory', name: 'api_inventory_')]
final class StockTransferController extends ConstructionApiController
{
    public function __construct(
        private readonly StockTransfer $transfers,
        private readonly ProductRepository $products,
        private readonly WarehouseRepository $warehouses,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    #[Route('/transfers', name: 'transfers_create', methods: ['POST'])]
    #[IsGranted('ROLE_INVENTORY')]
    public function transfer(Request $request): Response
    {
        return $this->respond(function (User $user) use ($request): array {
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true) ?: [];
            $product = $this->found($this->products->find((int) ($body['product_id'] ?? 0)), 'Product');
            $from = $this->found($this->warehouses->find((int) ($body['from_warehouse_id'] ?? 0)), 'Warehouse');
            $to = $this->found($this->warehouses->find((int) ($body['to_warehouse_id'] ?? 0)), 'Warehouse');
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($body['moved_on'] ?? '')) ?: throw ConstructionRefused::invalid('Moved on must be a calendar date.');
            $quantity = $body['quantity'] ?? null;
            if (!is_int($quantity)) {
                throw ConstructionRefused::invalid('Quantity must be a whole number.');
            }
            try {
                [$out, $in] = $this->transfers->move($product, $from, $to, $quantity, $date, (string) ($body['memo'] ?? ''));
            } catch (\InvalidArgumentException $exception) {
                throw ConstructionRefused::invalid($exception->getMessage());
            } catch (\DomainException $exception) {
                throw new ConstructionRefused($exception->getMessage());
            }
            $this->auditLogger->info('Stock transferred.', ['product_id' => $product->getId(), 'from' => $from->getCode(), 'to' => $to->getCode(), 'quantity' => $quantity, 'actor' => $user->getUserIdentifier()]);

            return ['out_movement_id' => $out->getId(), 'in_movement_id' => $in->getId(), 'product_sku' => $product->getSku(), 'from' => $from->getCode(), 'to' => $to->getCode(), 'quantity' => $quantity];
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/warehouses/{id<\d+>}/site', name: 'warehouses_site', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function site(int $id, Request $request): Response
    {
        return $this->respond(function () use ($id, $request): array {
            $warehouse = $this->found($this->warehouses->find($id), 'Warehouse');
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true) ?: [];
            $project = isset($body['project_id']) ? $this->project((int) $body['project_id']) : null;
            $warehouse->makeSiteOf($project);
            $this->entityManager->flush();

            return ['id' => $warehouse->getId(), 'code' => $warehouse->getCode(), 'site_project_id' => $project?->getId()];
        });
    }
}
