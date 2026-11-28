<?php

namespace App\Controller;

use App\Dto\ContractBondInput;
use App\Dto\CostCodeTemplateInput;
use App\Entity\ContractBond;
use App\Entity\CostCodeTemplate;
use App\Entity\User;
use App\Repository\ContractBondRepository;
use App\Repository\CostCodeTemplateRepository;
use App\Service\Construction\ConstructionMoney;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractSecurities;
use App\Service\Module\ModuleGate;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Contract bonds and guarantees per project, and company cost code templates, for quantity surveyors
 * (ROLE_QUANTITY_SURVEYOR, inherited by administrators).
 */
#[Route('/api/construction', name: 'api_construction_')]
#[IsGranted('ROLE_QUANTITY_SURVEYOR')]
final class ContractSecuritiesController extends ConstructionApiController
{
    public function __construct(
        private readonly ContractSecurities $securities,
        private readonly ContractBondRepository $bonds,
        private readonly CostCodeTemplateRepository $templates,
        private readonly ConstructionMoney $money,
        private readonly ConstructionPresenter $presenter,
        private readonly ModuleGate $modules,
    ) {
    }

    #[Route('/projects/{id<\d+>}/bonds', name: 'bonds_list', methods: ['GET'])]
    public function list(int $id): Response
    {
        return $this->respond(fn (): array => [
            'warning_days' => (int) $this->modules->setting('construction', 'bond_warning_days'),
            'bonds' => array_map($this->bond(...), $this->securities->bondsFor($this->project($id))),
        ]);
    }

    #[Route('/projects/{id<\d+>}/bonds', name: 'bonds_create', methods: ['POST'])]
    public function create(int $id, #[MapRequestPayload] ContractBondInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->bond($this->securities->recordBond($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/bonds/{id<\d+>}', name: 'bonds_update', methods: ['PUT'])]
    public function update(int $id, #[MapRequestPayload] ContractBondInput $input): Response
    {
        return $this->respond(fn (): array => $this->bond($this->securities->updateBond($this->findBond($id), $input->toArray())));
    }

    #[Route('/bonds/{id<\d+>}/close', name: 'bonds_close', methods: ['POST'])]
    public function close(int $id, #[MapRequestPayload] ContractBondInput $input): Response
    {
        return $this->respond(fn (): array => $this->bond($this->securities->closeBond($this->findBond($id), $input->status, $input->closed_on, new \DateTimeImmutable('today'))));
    }

    #[Route('/cost-code-templates', name: 'cost_code_templates_list', methods: ['GET'])]
    public function templates(): Response
    {
        return $this->respond(fn (): array => array_map($this->template(...), $this->securities->templates()));
    }

    #[Route('/cost-code-templates', name: 'cost_code_templates_create', methods: ['POST'])]
    public function createTemplate(#[MapRequestPayload] CostCodeTemplateInput $input): Response
    {
        return $this->respond(fn (): array => $this->template($this->securities->saveTemplate(null, $input->name, $input->lines)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/cost-code-templates/{id<\d+>}', name: 'cost_code_templates_update', methods: ['PUT'])]
    public function updateTemplate(int $id, #[MapRequestPayload] CostCodeTemplateInput $input): Response
    {
        return $this->respond(fn (): array => $this->template($this->securities->saveTemplate($this->findTemplate($id), $input->name, $input->lines)));
    }

    #[Route('/projects/{id<\d+>}/cost-codes/from-template', name: 'cost_codes_from_template', methods: ['POST'])]
    public function applyTemplate(int $id, #[MapRequestPayload] CostCodeTemplateInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            if ($input->template_id === null) {
                throw ConstructionRefused::invalid('Choose the cost code template to apply.');
            }
            $result = $this->securities->applyTemplate($this->project($id), $this->findTemplate($input->template_id));

            return ['created' => count($result['created']), 'skipped' => $result['skipped'], 'cost_codes' => array_map($this->presenter->costCode(...), $result['created'])];
        }, JsonResponse::HTTP_CREATED);
    }

    /** @return array<string, mixed> */
    private function bond(ContractBond $bond): array
    {
        return [
            'id' => $bond->getId(),
            'project_id' => $bond->getProject()->getId(),
            'kind' => $bond->getKind(),
            'issuer' => $bond->getIssuer(),
            'reference' => $bond->getReference(),
            'amount' => $this->money->format($bond->getAmountMinor()),
            'currency' => $bond->getCurrency(),
            'issued_on' => $bond->getIssuedOn()->format('Y-m-d'),
            'expires_on' => $bond->getExpiresOn()->format('Y-m-d'),
            'status' => $bond->getStatus(),
            'closed_on' => $bond->getClosedOn()?->format('Y-m-d'),
            'recorded_by' => $bond->getRecordedBy()->getUserIdentifier(),
        ];
    }

    /** @return array<string, mixed> */
    private function template(CostCodeTemplate $template): array
    {
        return ['id' => $template->getId(), 'name' => $template->getName(), 'lines' => $template->getLines(), 'updated_at' => $template->getUpdatedAt()->format(\DateTimeInterface::ATOM)];
    }

    private function findBond(int $id): ContractBond
    {
        return $this->found($this->bonds->find($id), 'Bond');
    }

    private function findTemplate(int $id): CostCodeTemplate
    {
        return $this->found($this->templates->find($id), 'Cost code template');
    }
}
