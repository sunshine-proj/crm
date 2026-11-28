<?php

namespace App\Service\Construction;

use App\Entity\Project;
use App\Entity\PunchItem;
use App\Entity\Rfi;
use App\Entity\Supplier;
use App\Entity\User;
use App\Repository\ConstructionContractRepository;
use App\Repository\PunchItemRepository;
use App\Repository\RfiRepository;
use App\Repository\SupplierRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * RFIs and the punch list of a construction project. Everyone can read them; site managers, the project manager
 * and quantity surveyors raise and progress them.
 */
final class SiteRecordsService
{
    public function __construct(
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly SupplierRepository $suppliers,
        private readonly ConstructionContractRepository $contracts,
        private readonly ContractService $contractService,
        private readonly SiteAccess $siteAccess,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function canWrite(Project $project, User $user): bool
    {
        return $this->siteAccess->canManageSite($user, $project) || $this->siteAccess->isQuantitySurveyor($user);
    }

    /** @param array<string, mixed> $input subject, question, addressed_to, due_date */
    public function raiseRfi(Project $project, array $input, User $actor): Rfi
    {
        $this->requireWrite($project, $actor);
        $due = $this->contractService->date($input['due_date'] ?? null, 'Answer due');
        $rfi = ConstructionRefused::guard(fn (): Rfi => new Rfi($project, $this->rfis->nextNumber($project), (string) ($input['subject'] ?? ''), (string) ($input['question'] ?? ''), (string) ($input['addressed_to'] ?? ''), $due, $actor));

        return $this->persistNumbered($rfi, 'RFI');
    }

    /** @param array<string, mixed> $input action: edit|answer|close|reopen with its fields */
    public function progressRfi(Rfi $rfi, array $input, User $actor): Rfi
    {
        $this->requireWrite($rfi->getProject(), $actor);
        $action = $input['action'] ?? null;
        match ($action) {
            'edit' => ConstructionRefused::guard(fn (): Rfi => $rfi->ask((string) ($input['subject'] ?? $rfi->getSubject()), (string) ($input['question'] ?? $rfi->getQuestion()), (string) ($input['addressed_to'] ?? $rfi->getAddressedTo()), isset($input['due_date']) ? $this->contractService->date($input['due_date'], 'Answer due') : $rfi->getDueDate())),
            'answer' => ConstructionRefused::guard(fn (): Rfi => $rfi->recordAnswer((string) ($input['answer'] ?? ''), (string) ($input['answered_by'] ?? ''), $this->contractService->date($input['answered_on'] ?? null, 'Answered on'))),
            'close' => ConstructionRefused::guard(static fn (): Rfi => $rfi->close($actor)),
            'reopen' => ConstructionRefused::guard(fn (): Rfi => $rfi->reopen($this->contractService->date($input['due_date'] ?? null, 'New answer due'), (string) ($input['reason'] ?? ''))),
            default => throw ConstructionRefused::invalid('Action must be edit, answer, close or reopen.'),
        };
        $this->entityManager->flush();

        return $rfi;
    }

    /** @param array<string, mixed> $input title, description, location, supplier_id, due_date */
    public function raisePunchItem(Project $project, array $input, User $actor, \DateTimeImmutable $today): PunchItem
    {
        $this->requireWrite($project, $actor);
        $completion = $this->contracts->findForProject($project)?->getPracticalCompletionDate();
        $item = ConstructionRefused::guard(fn (): PunchItem => new PunchItem($project, $this->punchItems->nextNumber($project), $actor, $completion !== null && $completion <= $today));
        $this->describe($item, $input);

        return $this->persistNumbered($item, 'punch item');
    }

    /** @param array<string, mixed> $input action: edit|ready|close|reopen with its fields */
    public function progressPunchItem(PunchItem $item, array $input, User $actor): PunchItem
    {
        $this->requireWrite($item->getProject(), $actor);
        match ($input['action'] ?? null) {
            'edit' => $this->describe($item, $input + ['title' => $item->getTitle(), 'description' => $item->getDescription(), 'location' => $item->getLocation()]),
            'ready' => ConstructionRefused::guard(static fn (): PunchItem => $item->markReady()),
            'close' => ConstructionRefused::guard(static fn (): PunchItem => $item->close((string) ($input['evidence'] ?? ''), $actor)),
            'reopen' => ConstructionRefused::guard(static fn (): PunchItem => $item->reopen((string) ($input['reason'] ?? ''))),
            default => throw ConstructionRefused::invalid('Action must be edit, ready, close or reopen.'),
        };
        $this->entityManager->flush();

        return $item;
    }

    /** @param array<string, mixed> $input */
    private function describe(PunchItem $item, array $input): void
    {
        $supplier = null;
        if (isset($input['supplier_id'])) {
            $supplier = is_int($input['supplier_id']) ? $this->suppliers->find($input['supplier_id']) : null;
            if (!$supplier instanceof Supplier) {
                throw ConstructionRefused::invalid('Choose an existing supplier as the responsible subcontractor, or none for the own team.');
            }
        }
        $due = $this->contractService->optionalDate(is_string($input['due_date'] ?? null) ? $input['due_date'] : null, 'Fix by');
        ConstructionRefused::guard(static fn (): PunchItem => $item->describe((string) ($input['title'] ?? ''), (string) ($input['description'] ?? ''), (string) ($input['location'] ?? ''), $supplier, $due));
    }

    /**
     * @template T of object
     * @param T $record
     * @return T
     */
    private function persistNumbered(object $record, string $label): object
    {
        $this->entityManager->persist($record);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused(sprintf('Another %s was numbered at the same time; please try again.', $label));
        }

        return $record;
    }

    private function requireWrite(Project $project, User $actor): void
    {
        if (!$this->canWrite($project, $actor)) {
            throw ConstructionRefused::forbidden('Only site managers, the project manager and quantity surveyors can change RFIs and the punch list.');
        }
    }
}
