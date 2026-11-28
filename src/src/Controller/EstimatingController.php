<?php

namespace App\Controller;

use App\Dto\CostResourceInput;
use App\Dto\EstimateImportInput;
use App\Dto\EstimateInput;
use App\Dto\EstimateItemInput;
use App\Dto\EstimateSectionInput;
use App\Dto\TenderInput;
use App\Entity\CostResource;
use App\Entity\Deal;
use App\Entity\Estimate;
use App\Entity\EstimateItem;
use App\Entity\EstimateSection;
use App\Entity\Tender;
use App\Entity\User;
use App\Repository\CostResourcePriceRepository;
use App\Repository\CostResourceRepository;
use App\Repository\DealRepository;
use App\Repository\EstimateItemRepository;
use App\Repository\EstimateRepository;
use App\Repository\EstimateSectionRepository;
use App\Repository\TenderRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Estimating\EstimatingPresenter;
use App\Service\Estimating\EstimatingService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Estimating and tendering for estimators (ROLE_ESTIMATOR, inherited by administrators): cost database, bills of
 * quantities, versions, CSV, tenders on deals. Converting a won estimate into a contract is quantity-surveyor work (ConstructionController).
 */
#[Route('/api/estimating', name: 'api_estimating_')]
#[IsGranted('ROLE_ESTIMATOR')]
final class EstimatingController extends ConstructionApiController
{
    public function __construct(
        private readonly EstimatingService $estimating,
        private readonly EstimatingPresenter $presenter,
        private readonly CostResourceRepository $resources,
        private readonly CostResourcePriceRepository $prices,
        private readonly EstimateRepository $estimates,
        private readonly EstimateSectionRepository $sections,
        private readonly EstimateItemRepository $items,
        private readonly TenderRepository $tenders,
        private readonly DealRepository $deals,
    ) {
    }

    #[Route('/resources', name: 'resources_list', methods: ['GET'])]
    public function resources(Request $request): Response
    {
        return $this->respond(function () use ($request): array {
            $criteria = [];
            $kind = $request->query->get('kind');
            if ($kind !== null) {
                if (!in_array($kind, CostResource::KINDS, true)) {
                    throw ConstructionRefused::invalid('Unknown resource kind.');
                }
                $criteria['kind'] = $kind;
            }
            if (!$request->query->getBoolean('include_inactive')) {
                $criteria['active'] = true;
            }

            return array_map($this->presenter->resource(...), $this->resources->findBy($criteria, ['code' => 'ASC']));
        });
    }

    #[Route('/resources', name: 'resources_create', methods: ['POST'])]
    public function createResource(#[MapRequestPayload] CostResourceInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->resource($this->estimating->createResource($input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/resources/{id<\d+>}', name: 'resources_update', methods: ['PUT'])]
    public function updateResource(int $id, #[MapRequestPayload] CostResourceInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->resource($this->estimating->updateResource($this->resource($id), $input->toArray(), $user)));
    }

    #[Route('/resources/{id<\d+>}/prices', name: 'resources_prices', methods: ['GET'])]
    public function priceHistory(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->price(...), $this->prices->findBy(['resource' => $this->resource($id)], ['recordedAt' => 'DESC', 'id' => 'DESC'])));
    }

    #[Route('/tenders', name: 'tenders_list', methods: ['GET'])]
    public function tenders(): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->tender(...), $this->tenders->findBy([], ['submissionDeadline' => 'ASC'])));
    }

    #[Route('/deals/{id<\d+>}/estimates', name: 'estimates_list', methods: ['GET'])]
    public function estimates(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->summary(...), $this->estimates->findBy(['deal' => $this->deal($id)], ['version' => 'DESC'])));
    }

    #[Route('/deals/{id<\d+>}/estimates', name: 'estimates_create', methods: ['POST'])]
    public function createEstimate(int $id, #[MapRequestPayload] EstimateInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->estimate($this->estimating->createEstimate($this->deal($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/estimates/{id<\d+>}', name: 'estimates_show', methods: ['GET'])]
    public function estimate(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->estimate($this->estimateById($id)));
    }

    #[Route('/estimates/{id<\d+>}', name: 'estimates_update', methods: ['PUT'])]
    public function updateEstimate(int $id, #[MapRequestPayload] EstimateInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->estimate($this->estimating->updateEstimate($this->estimateById($id), $input->toArray())));
    }

    #[Route('/estimates/{id<\d+>}/finalize', name: 'estimates_finalize', methods: ['POST'])]
    public function finalize(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->estimate($this->estimating->transition($this->estimateById($id), 'finalize')));
    }

    #[Route('/estimates/{id<\d+>}/reopen', name: 'estimates_reopen', methods: ['POST'])]
    public function reopen(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->estimate($this->estimating->transition($this->estimateById($id), 'reopen')));
    }

    #[Route('/estimates/{id<\d+>}/compare/{other<\d+>}', name: 'estimates_compare', methods: ['GET'])]
    public function compare(int $id, int $other): Response
    {
        return $this->respond(fn (): array => $this->estimating->compare($this->estimateById($id), $this->estimateById($other)));
    }

    #[Route('/estimates/{id<\d+>}/export', name: 'estimates_export', methods: ['GET'])]
    public function export(int $id): Response
    {
        return $this->respond(function () use ($id): Response {
            $estimate = $this->estimateById($id);
            $response = new Response($this->estimating->exportCsv($estimate), Response::HTTP_OK, ['Content-Type' => 'text/csv; charset=UTF-8']);
            $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('estimate-%d-v%d.csv', $estimate->getDeal()->getId(), $estimate->getVersion())));

            return $response;
        });
    }

    #[Route('/estimates/{id<\d+>}/import', name: 'estimates_import', methods: ['POST'])]
    public function import(int $id, #[MapRequestPayload] EstimateImportInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $estimate = $this->estimateById($id);
            $count = $this->estimating->importCsv($estimate, (string) $input->csv);

            return ['imported' => $count] + $this->presenter->estimate($estimate);
        });
    }

    #[Route('/estimates/{id<\d+>}/sections', name: 'sections_create', methods: ['POST'])]
    public function createSection(int $id, #[MapRequestPayload] EstimateSectionInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $estimate = $this->estimateById($id);
            $this->estimating->saveSection($estimate, null, $this->sectionInput($input));

            return $this->presenter->estimate($estimate);
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/sections/{id<\d+>}', name: 'sections_update', methods: ['PUT'])]
    public function updateSection(int $id, #[MapRequestPayload] EstimateSectionInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $section = $this->section($id);
            $this->estimating->saveSection($section->getEstimate(), $section, $this->sectionInput($input));

            return $this->presenter->estimate($section->getEstimate());
        });
    }

    #[Route('/sections/{id<\d+>}', name: 'sections_delete', methods: ['DELETE'])]
    public function deleteSection(int $id): Response
    {
        return $this->respond(function () use ($id): array {
            $section = $this->section($id);
            $estimate = $section->getEstimate();
            $this->estimating->removeSection($section);

            return $this->presenter->estimate($estimate);
        });
    }

    #[Route('/sections/{id<\d+>}/items', name: 'items_create', methods: ['POST'])]
    public function createItem(int $id, #[MapRequestPayload] EstimateItemInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $section = $this->section($id);
            $this->estimating->saveItem($section, null, $input->toArray());

            return $this->presenter->estimate($section->getEstimate());
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/items/{id<\d+>}', name: 'items_update', methods: ['PUT'])]
    public function updateItem(int $id, #[MapRequestPayload] EstimateItemInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $item = $this->item($id);
            $this->estimating->saveItem($item->getSection(), $item, $input->toArray());

            return $this->presenter->estimate($item->getSection()->getEstimate());
        });
    }

    #[Route('/items/{id<\d+>}', name: 'items_delete', methods: ['DELETE'])]
    public function deleteItem(int $id): Response
    {
        return $this->respond(function () use ($id): array {
            $item = $this->item($id);
            $estimate = $item->getSection()->getEstimate();
            $this->estimating->removeItem($item);

            return $this->presenter->estimate($estimate);
        });
    }

    #[Route('/deals/{id<\d+>}/tender', name: 'tender_show', methods: ['GET'])]
    public function tender(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->tender($this->tenderOf($this->deal($id))));
    }

    #[Route('/deals/{id<\d+>}/tender', name: 'tender_save', methods: ['PUT'])]
    public function saveTender(int $id, #[MapRequestPayload] TenderInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->tender($this->estimating->saveTender($this->deal($id), $input->toArray())));
    }

    #[Route('/deals/{id<\d+>}/tender/submit', name: 'tender_submit', methods: ['POST'])]
    public function submitTender(int $id, #[MapRequestPayload] TenderInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->tender($this->estimating->submitTender($this->tenderOf($this->deal($id)), $this->estimateById((int) $input->estimate_id), $user)));
    }

    #[Route('/deals/{id<\d+>}/tender/result', name: 'tender_result', methods: ['POST'])]
    public function decideTender(int $id, #[MapRequestPayload] TenderInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->tender($this->estimating->decideTender($this->tenderOf($this->deal($id)), $input->toArray(), $user)));
    }

    /** @return array<string, mixed> */
    private function sectionInput(EstimateSectionInput $input): array
    {
        $values = $input->toArray();
        unset($values['inherit_markups']);
        if ($input->inherit_markups === true) {
            $values['markups'] = null;
        }

        return $values;
    }

    private function resource(int $id): CostResource { return $this->found($this->resources->find($id), 'Cost resource'); }
    private function deal(int $id): Deal { return $this->found($this->deals->find($id), 'Deal'); }
    private function estimateById(int $id): Estimate { return $this->found($this->estimates->find($id), 'Estimate'); }
    private function section(int $id): EstimateSection { return $this->found($this->sections->find($id), 'Section'); }
    private function item(int $id): EstimateItem { return $this->found($this->items->find($id), 'Item'); }
    private function tenderOf(Deal $deal): Tender { return $this->found($this->tenders->findOneBy(['deal' => $deal]), 'Tender'); }
}
