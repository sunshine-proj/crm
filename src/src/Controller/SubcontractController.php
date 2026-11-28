<?php

namespace App\Controller;

use App\Dto\ClaimDecisionInput;
use App\Dto\SubcontractClaimInput;
use App\Dto\SubcontractInput;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractClaim;
use App\Entity\User;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractClaimRepository;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\SiteAccess;
use App\Service\Construction\SubcontractService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Subcontract agreements and subcontractor claims. Agreements, recording and approving claims are quantity-surveyor
 * work; verifying (and rejecting a not yet verified) claim is site work, for site managers and the project manager.
 */
#[Route('/api/subcontracts', name: 'api_subcontracts_')]
final class SubcontractController extends ConstructionApiController
{
    public function __construct(
        private readonly SubcontractService $subcontracts,
        private readonly SubcontractAgreementRepository $agreements,
        private readonly SubcontractClaimRepository $claims,
        private readonly SiteAccess $siteAccess,
        private readonly ConstructionPresenter $presenter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function list(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $projectId = $request->query->get('project_id');
            if (!is_string($projectId) || !ctype_digit($projectId)) {
                throw ConstructionRefused::invalid('Give the project_id to list its subcontracts.');
            }

            return array_map(fn (SubcontractAgreement $agreement): array => $this->presenter->agreement($agreement, $this->subcontracts->approvedToDate($agreement)), $this->agreements->findForProject($this->project((int) $projectId)));
        });
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function create(#[MapRequestPayload] SubcontractInput $input): JsonResponse
    {
        return $this->respond(function (User $user) use ($input): array {
            if ($input->project_id === null) {
                throw ConstructionRefused::invalid('Choose the project of the subcontract.');
            }
            $agreement = $this->subcontracts->create($this->project($input->project_id), $input->toArray(), $user);

            return $this->presenter->agreement($agreement, 0, []);
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function show(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->agreement($id)));
    }

    #[Route('/{id<\d+>}', name: 'update', methods: ['PUT'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function update(int $id, #[MapRequestPayload] SubcontractInput $input): JsonResponse
    {
        return $this->respond(fn (User $user): array => $this->detail($this->subcontracts->update($this->agreement($id), array_filter($input->toArray(), static fn (mixed $value): bool => $value !== null), $user)));
    }

    #[Route('/{id<\d+>}/claims', name: 'claims_create', methods: ['POST'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function recordClaim(int $id, #[MapRequestPayload] SubcontractClaimInput $input): JsonResponse
    {
        return $this->respond(fn (User $user): array => $this->presenter->claim($this->subcontracts->recordClaim($this->agreement($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    /** Claims waiting for site verification on the projects the caller runs (every project for site managers). */
    #[Route('/claims/verification-queue', name: 'claims_queue', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function verificationQueue(): JsonResponse
    {
        return $this->respond(fn (User $user): array => array_map($this->presenter->claim(...), $this->claims->awaitingVerification($this->siteAccess->managedProjectIds($user))));
    }

    #[Route('/claims/{id<\d+>}/verify', name: 'claims_verify', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function verify(int $id, #[MapRequestPayload] ClaimDecisionInput $input): JsonResponse
    {
        return $this->respond(fn (User $user): array => $this->presenter->claim($this->subcontracts->verify($this->claim($id), $input->amount, $input->comment, $user)));
    }

    #[Route('/claims/{id<\d+>}/approve', name: 'claims_approve', methods: ['POST'])]
    #[IsGranted('ROLE_QUANTITY_SURVEYOR')]
    public function approve(int $id, #[MapRequestPayload] ClaimDecisionInput $input): JsonResponse
    {
        return $this->respond(fn (User $user): array => $this->presenter->claim($this->subcontracts->approve($this->claim($id), $input->amount, $input->comment, $user)));
    }

    #[Route('/claims/{id<\d+>}/reject', name: 'claims_reject', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function reject(int $id, #[MapRequestPayload] ClaimDecisionInput $input): JsonResponse
    {
        return $this->respond(fn (User $user): array => $this->presenter->claim($this->subcontracts->reject($this->claim($id), $input->comment, $user)));
    }

    private function detail(SubcontractAgreement $agreement): array
    {
        return $this->presenter->agreement($agreement, $this->subcontracts->approvedToDate($agreement), $this->claims->findForAgreement($agreement));
    }

    private function agreement(int $id): SubcontractAgreement
    {
        return $this->found($this->agreements->find($id), 'Subcontract');
    }

    private function claim(int $id): SubcontractClaim
    {
        return $this->found($this->claims->find($id), 'Claim');
    }
}
