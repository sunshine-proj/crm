<?php

namespace App\Controller;

use App\Entity\Promotion;
use App\Repository\PromotionRepository;
use App\Repository\SalesChannelRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Promotions and discount codes (module promotions): customer service sees them, e-commerce managers set them. */
#[Route('/api/promotions', name: 'api_promotions_')]
#[IsGranted('ROLE_CUSTOMER_SERVICE')]
final class PromotionController extends AbstractController
{
    public function __construct(
        private readonly PromotionRepository $promotions,
        private readonly SalesChannelRepository $channels,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(array_map($this->serialize(...), $this->promotions->findBy([], ['active' => 'DESC', 'id' => 'DESC'])));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function create(Request $request): JsonResponse
    {
        return $this->save(null, $request, Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'update', methods: ['PUT'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function update(int $id, Request $request): JsonResponse
    {
        $promotion = $this->promotions->find($id);
        if ($promotion === null) {
            return $this->json(['error' => 'Promotion not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->save($promotion, $request, Response::HTTP_OK);
    }

    private function save(?Promotion $promotion, Request $request, int $status): JsonResponse
    {
        try {
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);
            $body = is_array($body) ? $body : throw EcommerceRefused::invalid('Send a JSON object.');
            $terms = $this->terms($body);
            [$name, $kind] = [is_string($body['name'] ?? null) ? $body['name'] : '', is_string($body['kind'] ?? null) ? $body['kind'] : ''];
            if ($promotion === null) {
                $promotion = EcommerceRefused::guard(static fn (): Promotion => new Promotion($name, $kind, $terms));
                $this->entityManager->persist($promotion);
            } else {
                EcommerceRefused::guard(static fn (): Promotion => $promotion->define($name, $kind, $terms));
            }
            $this->entityManager->flush();
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        } catch (UniqueConstraintViolationException) {
            return $this->json(['error' => 'Another promotion already uses this code.'], Response::HTTP_CONFLICT);
        }

        return $this->json($this->serialize($promotion), $status);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function terms(array $body): array
    {
        $minor = function (string $key) use ($body): ?int {
            if (($body[$key] ?? null) === null || $body[$key] === '') {
                return null;
            }
            $value = is_string($body[$key]) ? $this->money->parseMinor($body[$key]) : null;

            return $value ?? throw EcommerceRefused::invalid(sprintf('%s is an amount with at most two decimals.', $key));
        };
        $moment = static function (string $key) use ($body): ?\DateTimeImmutable {
            if (($body[$key] ?? null) === null || $body[$key] === '') {
                return null;
            }
            $value = is_string($body[$key]) ? (\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $body[$key]) ?: \DateTimeImmutable::createFromFormat('!Y-m-d', $body[$key])) : false;

            return $value ?: throw EcommerceRefused::invalid(sprintf('%s is a date (YYYY-MM-DD) or ISO 8601 date-time.', $key));
        };
        $percent = null;
        if (($body['percent'] ?? null) !== null && $body['percent'] !== '') {
            $percent = is_string($body['percent']) ? $this->money->parseMinor($body['percent']) : null;
            $percent ?? throw EcommerceRefused::invalid('percent is a number with at most two decimals (15.5 for 15.5 %).');
        }
        $channel = null;
        if (($body['channel_id'] ?? null) !== null) {
            $channel = is_int($body['channel_id']) ? $this->channels->find($body['channel_id']) : null;
            $channel ?? throw EcommerceRefused::invalid('The channel does not exist.');
        }
        $int = static fn (string $key): mixed => $body[$key] ?? null;

        return [
            'code' => is_string($body['code'] ?? null) ? $body['code'] : null, 'percent_bp' => $percent, 'amount_minor' => $minor('amount'),
            'currency' => is_string($body['currency'] ?? null) ? $body['currency'] : null, 'buy_quantity' => $int('buy_quantity'), 'get_quantity' => $int('get_quantity'),
            'minimum_minor' => $minor('minimum_order'), 'product_ids' => is_array($body['product_ids'] ?? null) ? array_values($body['product_ids']) : [], 'channel' => $channel,
            'valid_from' => $moment('valid_from'), 'valid_until' => $moment('valid_until'), 'usage_limit' => $int('usage_limit'), 'per_customer_limit' => $int('per_customer_limit'),
            'active' => ($body['active'] ?? true) === true,
        ];
    }

    /** @return array<string, mixed> */
    private function serialize(Promotion $promotion): array
    {
        $format = fn (?int $minor): ?string => $minor === null ? null : $this->money->formatMinor($minor);

        return [
            'id' => $promotion->getId(), 'code' => $promotion->getCode(), 'name' => $promotion->getName(), 'kind' => $promotion->getKind(), 'automatic' => $promotion->isAutomatic(),
            'percent' => $format($promotion->getPercentBp()), 'amount' => $format($promotion->getAmountMinor()), 'currency' => $promotion->getCurrency(),
            'buy_quantity' => $promotion->getBuyQuantity(), 'get_quantity' => $promotion->getGetQuantity(), 'minimum_order' => $format($promotion->getMinimumMinor()),
            'product_ids' => $promotion->getProductIds(), 'channel_id' => $promotion->getChannel()?->getId(),
            'valid_from' => $promotion->getValidFrom()?->format(\DateTimeInterface::ATOM), 'valid_until' => $promotion->getValidUntil()?->format(\DateTimeInterface::ATOM),
            'usage_limit' => $promotion->getUsageLimit(), 'per_customer_limit' => $promotion->getPerCustomerLimit(), 'times_used' => $promotion->getTimesUsed(), 'active' => $promotion->isActive(),
        ];
    }
}
