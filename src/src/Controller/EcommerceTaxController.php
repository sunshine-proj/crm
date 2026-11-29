<?php

namespace App\Controller;

use App\Entity\EcommerceTaxRate;
use App\Repository\EcommerceTaxRateRepository;
use App\Repository\TaxCodeRepository;
use App\Service\Ecommerce\EcommerceRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tax codes for online sales outside the domestic case (module ecommerce): destination VAT per EU country, the
 * reverse charge and exports. Everyone may see them; finance sets them. Orders keep the code they were
 * imported with, so a change affects new orders only.
 */
#[Route('/api/ecommerce/tax-rates', name: 'api_ecommerce_tax_rates_')]
final class EcommerceTaxController extends AbstractController
{
    public function __construct(
        private readonly EcommerceTaxRateRepository $rates,
        private readonly TaxCodeRepository $taxCodes,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function list(): JsonResponse
    {
        return $this->json(array_map($this->serialize(...), $this->rates->findBy([], ['kind' => 'ASC', 'country' => 'ASC'])));
    }

    /** Sets the code for a kind (and country): {kind, country?, tax_code}. */
    #[Route('', name: 'save', methods: ['PUT'])]
    #[IsGranted('ROLE_FINANCE')]
    public function save(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $code = is_string($body['tax_code'] ?? null) ? $this->taxCodes->findOneBy(['code' => strtoupper(trim($body['tax_code']))]) : null;
        if ($code === null) {
            return $this->json(['error' => 'Choose an existing tax code (Finance → Tax codes).'], Response::HTTP_BAD_REQUEST);
        }
        $kind = is_string($body['kind'] ?? null) ? $body['kind'] : '';
        $country = $kind === 'destination' && is_string($body['country'] ?? null) ? strtoupper(trim($body['country'])) : '';
        try {
            $rate = $this->rates->findOneBy(['kind' => $kind, 'country' => $country]);
            if ($rate === null) {
                $rate = EcommerceRefused::guard(static fn (): EcommerceTaxRate => new EcommerceTaxRate($kind, $country, $code));
                $this->entityManager->persist($rate);
            } else {
                EcommerceRefused::guard(static fn (): EcommerceTaxRate => $rate->use($code));
            }
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
        $this->entityManager->flush();

        return $this->json($this->serialize($rate));
    }

    #[Route('/{id<\d+>}', name: 'delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_FINANCE')]
    public function delete(int $id): Response
    {
        $rate = $this->rates->find($id);
        if ($rate === null) {
            return $this->json(['error' => 'Tax rate not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->entityManager->remove($rate);
        $this->entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** @return array<string, mixed> */
    private function serialize(EcommerceTaxRate $rate): array
    {
        return ['id' => $rate->getId(), 'kind' => $rate->getKind(), 'country' => $rate->getCountry() === '' ? null : $rate->getCountry(), 'tax_code' => $rate->getTaxCode()->getCode(), 'rate_bp' => $rate->getTaxCode()->getRateBasisPoints(), 'active' => $rate->getTaxCode()->isActive()];
    }
}
