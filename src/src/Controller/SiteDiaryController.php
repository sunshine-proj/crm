<?php

namespace App\Controller;

use App\Dto\SiteDiaryInput;
use App\Entity\SiteDiaryEntry;
use App\Entity\User;
use App\Repository\SiteDiaryEntryRepository;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ContractService;
use App\Service\Construction\SiteDiaryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Daily site diary. Readable by every signed-in user; written and signed off by site managers on any project and by
 * project managers on their own (checked by SiteDiaryService through SiteAccess).
 */
#[Route('/api/construction', name: 'api_construction_site_diary_')]
#[IsGranted('ROLE_USER')]
final class SiteDiaryController extends ConstructionApiController
{
    public function __construct(
        private readonly SiteDiaryService $diary,
        private readonly SiteDiaryEntryRepository $entries,
        private readonly ContractService $contracts,
        private readonly ConstructionPresenter $presenter,
    ) {
    }

    #[Route('/projects/{id<\d+>}/site-diary', name: 'list', methods: ['GET'])]
    public function list(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $project = $this->project($id);
            $from = $this->contracts->optionalDate($request->query->get('from'), 'From');
            $to = $this->contracts->optionalDate($request->query->get('to'), 'To');
            $canWrite = $this->diary->canWrite($project, $user);

            return [
                'can_write' => $canWrite,
                'entries' => array_map(fn (SiteDiaryEntry $entry): array => $this->presenter->diaryEntry($entry, $canWrite), $this->entries->findForProject($project, $from, $to)),
            ];
        });
    }

    #[Route('/projects/{id<\d+>}/site-diary', name: 'create', methods: ['POST'])]
    public function create(int $id, #[MapRequestPayload] SiteDiaryInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->diaryEntry($this->diary->create($this->project($id), $input->toArray(), $user, new \DateTimeImmutable('today')), true), JsonResponse::HTTP_CREATED);
    }

    #[Route('/site-diary/{id<\d+>}', name: 'update', methods: ['PUT'])]
    public function update(int $id, #[MapRequestPayload] SiteDiaryInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->diaryEntry($this->diary->update($this->entry($id), $input->toArray(), $user), true));
    }

    #[Route('/site-diary/{id<\d+>}/sign-off', name: 'sign_off', methods: ['POST'])]
    public function signOff(int $id): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->diaryEntry($this->diary->signOff($this->entry($id), $user), true));
    }

    private function entry(int $id): SiteDiaryEntry
    {
        return $this->found($this->entries->find($id), 'Diary entry');
    }
}
