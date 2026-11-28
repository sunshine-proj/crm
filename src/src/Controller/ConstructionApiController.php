<?php

namespace App\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\ProjectRepository;
use App\Service\Construction\ConstructionRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Contracts\Service\Attribute\Required;

/** Shared HTTP plumbing of the construction controllers: refusals become JSON errors with their status code. */
abstract class ConstructionApiController extends AbstractController
{
    private ProjectRepository $projects;

    #[Required]
    public function setProjectRepository(ProjectRepository $projects): void
    {
        $this->projects = $projects;
    }

    /** @param callable(User): (array<mixed>|Response) $operation */
    protected function respond(callable $operation, int $status = JsonResponse::HTTP_OK): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authenticated user is unavailable.'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        try {
            $result = $operation($user);
        } catch (ConstructionRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return $result instanceof Response ? $result : $this->json($result, $status);
    }

    protected function pdfResponse(string $content, string $filename): Response
    {
        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
        ]);
    }

    protected function project(int $id): Project
    {
        return $this->projects->find($id) ?? throw ConstructionRefused::notFound('Project not found.');
    }

    /**
     * @template T of object
     * @param T|null $record
     * @return T
     */
    protected function found(?object $record, string $label): object
    {
        return $record ?? throw ConstructionRefused::notFound(sprintf('%s not found.', $label));
    }
}
