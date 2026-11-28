<?php

namespace App\Controller;

use App\Entity\AuthorityApproval;
use App\Entity\Drawing;
use App\Entity\SiteFile;
use App\Entity\Submittal;
use App\Entity\Transmittal;
use App\Entity\User;
use App\Repository\AuthorityApprovalRepository;
use App\Repository\DrawingRepository;
use App\Repository\DrawingRevisionRepository;
use App\Repository\SiteFileRepository;
use App\Repository\SubmittalRepository;
use App\Repository\TransmittalRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Dms\DmsFileStorage;
use App\Service\Drawings\DrawingPresenter;
use App\Service\Drawings\DrawingService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Drawing register, transmittals, authority approvals, submittals, site photos and the handover package. JSON routes
 * take JSON bodies; uploads are multipart with a "file" field. Readable by every signed-in user; writes are checked
 * in DrawingService (site team and quantity surveyors).
 */
#[Route('/api/construction', name: 'api_construction_files_')]
#[IsGranted('ROLE_USER')]
final class DrawingsController extends ConstructionApiController
{
    public function __construct(
        private readonly DrawingService $service,
        private readonly DrawingPresenter $presenter,
        private readonly DrawingRepository $drawings,
        private readonly DrawingRevisionRepository $revisions,
        private readonly TransmittalRepository $transmittals,
        private readonly AuthorityApprovalRepository $approvals,
        private readonly SubmittalRepository $submittals,
        private readonly SiteFileRepository $files,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    #[Route('/projects/{id<\d+>}/drawings', name: 'drawings_list', methods: ['GET'])]
    public function drawings(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $project = $this->project($id);
            $all = $request->query->getBoolean('all_revisions');

            return ['can_write' => $this->service->canWrite($project, $user), 'items' => array_map(fn (Drawing $drawing): array => $this->presenter->drawing($drawing, $all ? $this->revisions->findBy(['drawing' => $drawing], ['id' => 'DESC']) : []), $this->drawings->findBy(['project' => $project], ['number' => 'ASC']))];
        });
    }

    #[Route('/projects/{id<\d+>}/drawings', name: 'drawings_create', methods: ['POST'])]
    public function createDrawing(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->drawing($this->service->saveDrawing($this->project($id), null, $this->body($request), $user), []), JsonResponse::HTTP_CREATED);
    }

    #[Route('/drawings/{id<\d+>}', name: 'drawings_update', methods: ['PUT'])]
    public function updateDrawing(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $drawing = $this->drawing($id);

            return $this->presenter->drawing($this->service->saveDrawing($drawing->getProject(), $drawing, $this->body($request), $user), []);
        });
    }

    #[Route('/drawings/{id<\d+>}/revisions', name: 'revisions_create', methods: ['POST'])]
    public function addRevision(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->revision($this->service->addRevision($this->drawing($id), $request->files->get('file'), $request->request->all(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/projects/{id<\d+>}/transmittals', name: 'transmittals_list', methods: ['GET'])]
    public function transmittals(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->transmittal(...), $this->transmittals->findBy(['project' => $this->project($id)], ['id' => 'DESC'])));
    }

    #[Route('/projects/{id<\d+>}/transmittals', name: 'transmittals_create', methods: ['POST'])]
    public function transmit(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->transmittal($this->service->transmit($this->project($id), $this->body($request), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/transmittals/{id<\d+>}/acknowledge', name: 'transmittals_acknowledge', methods: ['POST'])]
    public function acknowledge(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $body = $this->body($request);

            return $this->presenter->transmittal($this->service->acknowledge($this->found($this->transmittals->find($id), 'Transmittal'), $body['acknowledged_on'] ?? null, $body['acknowledged_by'] ?? '', $user));
        });
    }

    #[Route('/projects/{id<\d+>}/authority-approvals', name: 'approvals_list', methods: ['GET'])]
    public function approvals(int $id): Response
    {
        return $this->respond(fn (): array => array_map(fn (AuthorityApproval $approval): array => $this->presenter->approval($approval, $this->today()), $this->approvals->findBy(['project' => $this->project($id)], ['dueDate' => 'ASC'])));
    }

    #[Route('/projects/{id<\d+>}/authority-approvals', name: 'approvals_create', methods: ['POST'])]
    public function recordApproval(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->approval($this->service->recordApproval($this->project($id), $this->body($request), $user), $this->today()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/authority-approvals/{id<\d+>}/decision', name: 'approvals_decide', methods: ['POST'])]
    public function decideApproval(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->approval($this->service->decideApproval($this->found($this->approvals->find($id), 'Approval'), $this->body($request), $user), $this->today()));
    }

    #[Route('/projects/{id<\d+>}/submittals', name: 'submittals_list', methods: ['GET'])]
    public function submittals(int $id): Response
    {
        return $this->respond(fn (): array => array_map(fn (Submittal $submittal): array => $this->presenter->submittal($submittal, $this->today()), $this->submittals->findBy(['project' => $this->project($id)], ['number' => 'DESC'])));
    }

    #[Route('/projects/{id<\d+>}/submittals', name: 'submittals_create', methods: ['POST'])]
    public function submit(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->submittal($this->service->submit($this->project($id), $this->body($request), $user), $this->today()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/submittals/{id<\d+>}/file', name: 'submittals_file', methods: ['POST'])]
    public function attachSubmittalFile(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->submittal($this->service->attachSubmittalFile($this->submittal($id), $request->files->get('file'), $user), $this->today()));
    }

    #[Route('/submittals/{id<\d+>}/actions', name: 'submittals_progress', methods: ['POST'])]
    public function progressSubmittal(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->submittal($this->service->progressSubmittal($this->submittal($id), $this->body($request), $user), $this->today()));
    }

    #[Route('/projects/{id<\d+>}/photos', name: 'photos_list', methods: ['GET'])]
    public function photos(int $id, Request $request): Response
    {
        return $this->respond(function () use ($id, $request): array {
            $criteria = ['project' => $this->project($id), 'purpose' => 'photo'];
            if (($type = $request->query->get('subject_type')) !== null) {
                $criteria['subjectType'] = $type;
                $criteria['subjectId'] = (int) $request->query->get('subject_id');
            }

            return array_map($this->presenter->file(...), $this->files->findBy($criteria, ['id' => 'DESC'], 200));
        });
    }

    #[Route('/projects/{id<\d+>}/photos', name: 'photos_create', methods: ['POST'])]
    public function addPhoto(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->file($this->service->addPhoto($this->project($id), $request->files->get('file'), $request->request->all(), $user)), JsonResponse::HTTP_CREATED);
    }

    /** Serves a stored site file; only images and PDFs are shown inline, everything else is a download. */
    #[Route('/files/{id<\d+>}', name: 'download', methods: ['GET'])]
    public function download(int $id): Response
    {
        return $this->respond(function () use ($id): Response {
            $file = $this->found($this->files->find($id), 'File');
            $path = $this->service->path($file);
            if (!is_file($path)) {
                throw ConstructionRefused::notFound('The stored file is missing.');
            }
            $response = new BinaryFileResponse($path);
            $response->headers->set('Content-Type', $file->getMimeType());
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $inline = in_array($file->getMimeType(), DmsFileStorage::PREVIEWABLE_MIME_TYPES, true);
            $response->setContentDisposition($inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $file->getOriginalName(), 'file');

            return $response;
        });
    }

    /** As-built drawings, approved submittals, a manifest and the warranty claims as one ZIP. */
    #[Route('/projects/{id<\d+>}/handover-package', name: 'handover', methods: ['GET'])]
    public function handover(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): Response {
            $package = $this->service->handoverPackage($this->project($id), new \DateTimeImmutable());
            $this->auditLogger->info('Handover package exported.', ['project_id' => $id, 'entries' => count($package['entries']), 'actor' => $user->getUserIdentifier()]);

            return new Response($package['content'], Response::HTTP_OK, ['Content-Type' => 'application/zip', 'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $package['name'])]);
        });
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ConstructionRefused::invalid('The request body must be JSON.');
        }
        if (!is_array($body)) {
            throw ConstructionRefused::invalid('The request body must be a JSON object.');
        }

        return $body;
    }

    private function drawing(int $id): Drawing { return $this->found($this->drawings->find($id), 'Drawing'); }
    private function submittal(int $id): Submittal { return $this->found($this->submittals->find($id), 'Submittal'); }
    private function today(): \DateTimeImmutable { return new \DateTimeImmutable('today'); }
}
