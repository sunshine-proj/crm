<?php

namespace App\Controller;

use App\Repository\SalesChannelRepository;
use App\Service\Ecommerce\EcommerceReports;
use App\Service\InvoiceMoney;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * E-commerce reports (module ecommerce): sales, returns and stock cover for e-commerce managers; margins (they show
 * cost), the OSS VAT report and the reconciliation of orders, invoices, payments and payouts for finance. Amounts are
 * decimal strings; rates are basis points.
 */
#[Route('/api/ecommerce/reports', name: 'api_ecommerce_reports_')]
final class EcommerceReportController extends AbstractController
{
    public function __construct(
        private readonly EcommerceReports $reports,
        private readonly SalesChannelRepository $channels,
        private readonly InvoiceMoney $money,
        private readonly \App\Service\Construction\ConstructionMoney $signed,
    ) {
    }

    #[Route('/sales', name: 'sales', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function sales(Request $request): JsonResponse
    {
        return $this->period($request, fn (\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array => $this->format($this->reports->sales($from, $to, $currency)));
    }

    #[Route('/returns', name: 'returns', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function returns(Request $request): JsonResponse
    {
        return $this->period($request, fn (\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array => $this->reports->returns($from, $to, $currency));
    }

    #[Route('/stock', name: 'stock', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function stock(Request $request): JsonResponse
    {
        $channel = ctype_digit((string) $request->query->get('channel_id')) ? $this->channels->find((int) $request->query->get('channel_id')) : null;
        if ($channel === null) {
            return $this->json(['error' => 'Choose the channel (channel_id).'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($this->reports->stock($channel, new \DateTimeImmutable('today')));
    }

    #[Route('/margins', name: 'margins', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function margins(Request $request): JsonResponse
    {
        return $this->period($request, fn (\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array => $this->format($this->reports->margins($from, $to, $currency)));
    }

    #[Route('/oss', name: 'oss', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function oss(Request $request): JsonResponse
    {
        return $this->period($request, fn (\DateTimeImmutable $from, \DateTimeImmutable $to): array => $this->format($this->reports->oss($from, $to)));
    }

    #[Route('/reconciliation', name: 'reconciliation', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function reconciliation(): JsonResponse
    {
        return $this->json($this->format($this->reports->reconciliation(new \DateTimeImmutable('today'))));
    }

    /** @param callable(\DateTimeImmutable, \DateTimeImmutable, string): array<mixed> $build */
    private function period(Request $request, callable $build): JsonResponse
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('from'));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('to'));
        $currency = strtoupper((string) $request->query->get('currency', 'EUR'));
        if ($from === false || $to === false || $to < $from || $from->diff($to)->days > 1100) {
            return $this->json(['error' => 'Give the period as from and to (YYYY-MM-DD, at most three years).'], Response::HTTP_BAD_REQUEST);
        }
        if (!in_array($currency, ['EUR', 'GBP', 'USD'], true)) {
            return $this->json(['error' => 'Choose one currency: EUR, GBP or USD.'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'currency' => $currency] + $build($from, $to, $currency));
    }

    /**
     * Turns every *_minor amount into a decimal string named without the suffix (signed where it can be negative).
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function format(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && str_ends_with($key, '_minor') && is_int($value)) {
                $out[substr($key, 0, -6)] = $this->signed->format($value);
            } else {
                $out[$key] = is_array($value) ? $this->format($value) : $value;
            }
        }

        return $out;
    }
}
