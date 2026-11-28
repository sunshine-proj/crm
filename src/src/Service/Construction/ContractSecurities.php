<?php

namespace App\Service\Construction;

use App\Entity\ContractBond;
use App\Entity\CostCode;
use App\Entity\CostCodeTemplate;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ContractBondRepository;
use App\Repository\CostCodeRepository;
use App\Repository\CostCodeTemplateRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Bonds and guarantees the client holds under the contract, and the company cost code templates that quantity
 * surveyors apply to new projects. Bond amounts are in the contract currency; templates carry codes and names only,
 * so applied codes start with a zero budget and are funded like any other code.
 */
final class ContractSecurities
{
    public function __construct(
        private readonly ContractService $contracts,
        private readonly ConstructionMoney $money,
        private readonly ContractBondRepository $bonds,
        private readonly CostCodeRepository $costCodes,
        private readonly CostCodeTemplateRepository $templates,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<ContractBond> */
    public function bondsFor(Project $project): array
    {
        return $this->bonds->findBy(['project' => $project], ['expiresOn' => 'ASC', 'id' => 'ASC']);
    }

    /** @param array<string, mixed> $input */
    public function recordBond(Project $project, array $input, User $actor): ContractBond
    {
        $bond = new ContractBond($project, $this->contracts->contractFor($project)->getCurrency(), $actor);
        $this->describe($bond, $input);
        $this->entityManager->persist($bond);
        $this->entityManager->flush();

        return $bond;
    }

    /** @param array<string, mixed> $input */
    public function updateBond(ContractBond $bond, array $input): ContractBond
    {
        $this->describe($bond, $input);
        $this->entityManager->flush();

        return $bond;
    }

    public function closeBond(ContractBond $bond, ?string $status, mixed $closedOn, \DateTimeImmutable $today): ContractBond
    {
        $on = $closedOn === null || $closedOn === '' ? $today : $this->contracts->date($closedOn, 'Closing date');
        if ($on > $today) {
            throw ConstructionRefused::invalid('A bond cannot be closed in advance.');
        }
        if ($on < $bond->getIssuedOn()) {
            throw ConstructionRefused::invalid('A bond cannot be closed before it was issued.');
        }
        ConstructionRefused::guard(static fn (): ContractBond => $bond->close((string) $status, $on));
        $this->entityManager->flush();

        return $bond;
    }

    /** @return list<CostCodeTemplate> */
    public function templates(): array
    {
        return $this->templates->findBy([], ['name' => 'ASC']);
    }

    /** @param list<mixed>|null $lines */
    public function saveTemplate(?CostCodeTemplate $template, ?string $name, ?array $lines): CostCodeTemplate
    {
        $lines = array_map(static fn (mixed $line): array => is_array($line) ? $line : [], array_values($lines ?? []));
        if ($template === null) {
            $template = ConstructionRefused::guard(static fn (): CostCodeTemplate => new CostCodeTemplate((string) $name, $lines));
            $this->entityManager->persist($template);
        } else {
            ConstructionRefused::guard(static fn (): CostCodeTemplate => $template->define((string) $name, $lines));
        }
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another cost code template already has this name.');
        }

        return $template;
    }

    /**
     * Adds the template's codes the project does not have yet (compared without case) with a zero budget, so this
     * works before and after billing started.
     *
     * @return array{created: list<CostCode>, skipped: int}
     */
    public function applyTemplate(Project $project, CostCodeTemplate $template): array
    {
        $this->contracts->contractFor($project);
        $existing = [];
        foreach ($this->costCodes->findForProject($project) as $code) {
            $existing[mb_strtolower($code->getCode())] = true;
        }
        $created = [];
        $skipped = 0;
        foreach ($template->getLines() as $line) {
            if (isset($existing[mb_strtolower($line['code'])])) {
                ++$skipped;
                continue;
            }
            $code = ConstructionRefused::guard(static fn (): CostCode => new CostCode($project, $line['code'], $line['name'], 0));
            $this->entityManager->persist($code);
            $existing[mb_strtolower($line['code'])] = true;
            $created[] = $code;
        }
        $this->entityManager->flush();

        return ['created' => $created, 'skipped' => $skipped];
    }

    /** @param array<string, mixed> $input */
    private function describe(ContractBond $bond, array $input): void
    {
        $amount = $this->money->parse((string) ($input['amount'] ?? ''));
        if ($amount === null) {
            throw ConstructionRefused::invalid('Bond amount must be a non-negative amount with at most two decimals.');
        }
        $issued = $this->contracts->date($input['issued_on'] ?? null, 'Issue date');
        $expires = $this->contracts->date($input['expires_on'] ?? null, 'Expiry date');
        ConstructionRefused::guard(static fn (): ContractBond => $bond->describe((string) ($input['kind'] ?? ''), (string) ($input['issuer'] ?? ''), (string) ($input['reference'] ?? ''), $amount, $issued, $expires));
    }
}
