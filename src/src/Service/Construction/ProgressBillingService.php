<?php

namespace App\Service\Construction;

use App\Entity\ConstructionContract;
use App\Entity\ContractItem;
use App\Entity\Invoice;
use App\Entity\PaymentApplication;
use App\Entity\Project;
use App\Entity\RetentionRelease;
use App\Entity\User;
use App\Repository\ContractItemRepository;
use App\Repository\PaymentApplicationRepository;
use App\Repository\RetentionReleaseRepository;
use App\Service\DocumentNumbering;
use App\Service\FinancePostingService;
use App\Service\InvoiceMoney;
use App\Service\InvoiceTaxService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Progress billing of a construction contract: payment applications claim cumulative progress per contract item,
 * the client's certifier certifies them, retention is withheld on the cumulative certified value, and each
 * certificate is invoiced for what it adds net of retention. Retention is released later as its own invoice, after
 * practical completion. Invoices are ordinary draft invoices; issuing, tax and payments stay with the invoice module.
 */
final class ProgressBillingService
{
    public function __construct(
        private readonly PaymentApplicationRepository $applications,
        private readonly ContractItemRepository $items,
        private readonly RetentionReleaseRepository $releases,
        private readonly ContractService $contracts,
        private readonly ConstructionMoney $money,
        private readonly InvoiceMoney $invoiceMoney,
        private readonly InvoiceTaxService $tax,
        private readonly DocumentNumbering $numbering,
        private readonly FinancePostingService $postingService,
        private readonly ConstructionLedger $ledger,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input period_end and lines [{item_id, claimed_cumulative}] */
    public function create(Project $project, array $input, User $actor): PaymentApplication
    {
        $contract = $this->contracts->contractFor($project);
        $unfinished = $this->applications->findUnfinished($project);
        if ($unfinished !== null) {
            throw new ConstructionRefused(sprintf('Finish %s first: it is %s.', $unfinished->getReference(), $unfinished->getStatus() === 'certified' ? 'certified but not invoiced' : $unfinished->getStatus()));
        }
        $previous = $this->applications->latestCertified($project);
        $application = new PaymentApplication(
            $project,
            $this->applications->nextNumber($project),
            $actor,
            $contract->getCurrency(),
            $contract->getRetentionBp(),
            $previous?->getCertifiedMinor() ?? 0,
            $previous?->getRetentionMinor() ?? 0,
            $previous?->getAdvanceRecoveredMinor() ?? 0,
        );
        $this->applyClaim($application, $contract, $previous, $input);
        $this->entityManager->persist($application);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another payment application was numbered at the same time; please try again.');
        }

        return $application;
    }

    /** Replaces the claims of a draft; items added since (approved change orders) are included. */
    public function update(PaymentApplication $application, array $input): PaymentApplication
    {
        if ($application->getStatus() !== 'draft') {
            throw new ConstructionRefused('Only a draft payment application can be changed.');
        }
        $project = $application->getProject();
        $this->applyClaim($application, $this->contracts->contractFor($project), $this->applications->latestCertified($project), $input);
        $this->entityManager->flush();

        return $application;
    }

    public function delete(PaymentApplication $application): void
    {
        if ($application->getStatus() !== 'draft') {
            throw new ConstructionRefused('Only a draft payment application can be deleted.');
        }
        $this->entityManager->remove($application);
        $this->entityManager->flush();
    }

    public function submit(PaymentApplication $application): PaymentApplication
    {
        $contract = $this->contracts->contractFor($application->getProject());
        ConstructionRefused::guard(static fn (): PaymentApplication => $application->submit());
        $contract->markBillingStarted();
        $this->entityManager->flush();

        return $application;
    }

    public function returnToDraft(PaymentApplication $application): PaymentApplication
    {
        ConstructionRefused::guard(static fn (): PaymentApplication => $application->returnToDraft());
        $this->entityManager->flush();

        return $application;
    }

    /** @param array<string, mixed> $input certificate_reference, certifier_name, certified_on and optional lines [{item_id, certified_cumulative}] */
    public function certify(PaymentApplication $application, array $input, User $actor): PaymentApplication
    {
        $reference = $this->requiredText($input['certificate_reference'] ?? null, 80, 'Certificate reference');
        $certifier = $this->requiredText($input['certifier_name'] ?? null, 180, 'Certifier name');
        $certifiedOn = $this->contracts->date($input['certified_on'] ?? null, 'Certification date');
        $given = $this->amountsByItem($input['lines'] ?? [], 'certified_cumulative', $this->itemsOf($application->getProject()));
        $certified = [];
        foreach ($application->getLines() as $line) {
            $amount = $given[$line['item_id']] ?? $line['claimed_cumulative_minor'];
            if ($amount < min(0, $line['item_amount_minor']) || $amount > max(0, $line['item_amount_minor'])) {
                throw ConstructionRefused::invalid(sprintf('The certified amount for %s must lie between zero and the item amount.', $line['code']));
            }
            $certified[$line['item_id']] = $amount;
            unset($given[$line['item_id']]);
        }
        if ($given !== []) {
            throw ConstructionRefused::invalid('Certified amounts can only be given for items of this application.');
        }
        $materials = isset($input['materials_on_site']) ? $this->contracts->amount($input['materials_on_site'], 'Materials on site') : $application->getMaterialsClaimedMinor();
        $total = array_sum($certified) + $materials;
        if ($total < 0) {
            throw ConstructionRefused::invalid('The certified value to date cannot be negative.');
        }
        $retention = $this->money->share($total, $application->getRetentionBp());
        $recovered = $this->advanceRecovered($this->contracts->contractFor($application->getProject()), $total, $application->getPreviousAdvanceRecoveredMinor());
        ConstructionRefused::guard(static fn (): PaymentApplication => $application->certify($certified, $retention, $reference, $certifier, $certifiedOn, $actor, $recovered, $materials));
        $this->postingService->runAtomically(function () use ($application): void {
            $this->entityManager->flush();
            $this->ledger->postCertificate($application);
        });
        $this->auditLogger->info('Payment application certified.', ['payment_application_id' => $application->getId(), 'project_id' => $application->getProject()->getId(), 'actor' => $actor->getUserIdentifier(), 'certified_minor' => $total, 'net_due_minor' => $application->getNetDueMinor()]);

        return $application;
    }

    /** Creates the draft invoice for what the certificate adds net of retention. */
    public function invoice(PaymentApplication $application, array $input, User $actor): Invoice
    {
        if (!$application->awaitsInvoice()) {
            throw new ConstructionRefused($application->getStatus() === 'certified' ? 'This certificate adds nothing to invoice.' : 'Only a certified payment application can be invoiced.');
        }
        $contract = $this->contracts->contractFor($application->getProject());
        $recovered = (int) $application->getAdvanceRecoveredMinor();
        $description = sprintf(
            '%s to %s: certified to date %s, less retention %s%s, less previously certified %s',
            $application->getReference(),
            $application->getPeriodEnd()->format('Y-m-d'),
            $this->money->format((int) $application->getCertifiedMinor()),
            $this->money->format((int) $application->getRetentionMinor()),
            $recovered > 0 ? ', less advance recovered '.$this->money->format($recovered) : '',
            $this->money->format($application->getPreviousCertifiedMinor() - $application->getPreviousRetentionMinor() - $application->getPreviousAdvanceRecoveredMinor()),
        );
        $invoice = $this->draftInvoice($contract, $description, (int) $application->getNetDueMinor(), $input);
        $this->postingService->runAtomically(function () use ($invoice, $application): void {
            // Re-read under a row lock: a concurrent request may have invoiced the certificate meanwhile.
            $this->entityManager->refresh($application, LockMode::PESSIMISTIC_WRITE);
            if (!$application->awaitsInvoice()) {
                throw new ConstructionRefused('This certificate has just been invoiced.');
            }
            $this->persistInvoice($invoice);
            $application->markInvoiced($invoice);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Payment certificate invoiced.', ['payment_application_id' => $application->getId(), 'invoice_id' => $invoice->getId(), 'actor' => $actor->getUserIdentifier()]);

        return $invoice;
    }

    /** Creates the draft invoice for the contract's advance payment; recovery from certificates starts after it. */
    public function invoiceAdvance(Project $project, array $input, User $actor): Invoice
    {
        $contract = $this->contracts->contractFor($project);
        if ($contract->getAdvanceMinor() < 1 || $contract->isAdvanceInvoiced()) {
            throw new ConstructionRefused($contract->isAdvanceInvoiced() ? 'The advance has already been invoiced.' : 'Set an advance payment on the contract first.');
        }
        $invoice = $this->draftInvoice($contract, sprintf('Advance payment, recovered at %s%% of certified value', $this->money->formatPercent($contract->getAdvanceRecoveryBp())), $contract->getAdvanceMinor(), $input);
        $this->postingService->runAtomically(function () use ($invoice, $contract): void {
            $this->entityManager->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            if ($contract->isAdvanceInvoiced()) {
                throw new ConstructionRefused('The advance has just been invoiced.');
            }
            $this->persistInvoice($invoice);
            $contract->markAdvanceInvoiced($invoice);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Advance payment invoiced.', ['project_id' => $project->getId(), 'invoice_id' => $invoice->getId(), 'amount_minor' => $contract->getAdvanceMinor(), 'actor' => $actor->getUserIdentifier()]);

        return $invoice;
    }

    /**
     * Advance recovered to date at a cumulative certified value: the recovery share of it, capped at the advance and
     * never below what earlier certificates already recovered. Nothing is recovered before the advance is invoiced.
     */
    public function advanceRecovered(ConstructionContract $contract, int $certifiedMinor, int $previousMinor): int
    {
        if (!$contract->isAdvanceInvoiced()) {
            return $previousMinor;
        }

        return max($previousMinor, min($contract->getAdvanceMinor(), $this->money->share(max(0, $certifiedMinor), $contract->getAdvanceRecoveryBp())));
    }

    /** @return array{held: int, withheld: int, released: int, releases: list<RetentionRelease>} */
    public function retention(Project $project): array
    {
        $withheld = $this->applications->latestCertified($project)?->getRetentionMinor() ?? 0;
        $released = $this->releases->releasedMinor($project);

        return ['held' => $withheld - $released, 'withheld' => $withheld, 'released' => $released, 'releases' => $this->releases->findForProject($project)];
    }

    /** @param array<string, mixed> $input amount, reason, invoice_date, due_date */
    public function releaseRetention(Project $project, array $input, User $actor): RetentionRelease
    {
        $contract = $this->contracts->contractFor($project);
        if ($contract->getPracticalCompletionDate() === null) {
            throw new ConstructionRefused('Retention can be released after practical completion; record its date on the contract first.');
        }
        $amount = $this->contracts->amount($input['amount'] ?? null, 'Release amount');
        $reason = $this->requiredText($input['reason'] ?? null, 255, 'Reason');
        $held = $this->retention($project)['held'];
        if ($amount < 1 || $amount > $held) {
            throw new ConstructionRefused(sprintf('The release must be positive and at most the retention held (%s).', $this->money->format($held)));
        }
        $invoice = $this->draftInvoice($contract, mb_substr('Retention release: '.$reason, 0, 255), $amount, $input);
        $release = new RetentionRelease($project, $amount, $contract->getCurrency(), $reason, $invoice, $actor);
        $this->postingService->runAtomically(function () use ($invoice, $release, $contract, $project, $amount): void {
            // Releases of one project are serialized on the contract row, so together they never exceed what is held.
            $this->entityManager->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            if ($amount > $this->retention($project)['held']) {
                throw new ConstructionRefused('The retention held has just changed; reload and try again.');
            }
            $this->persistInvoice($invoice);
            $this->entityManager->persist($release);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Retention released.', ['project_id' => $project->getId(), 'invoice_id' => $invoice->getId(), 'amount_minor' => $amount, 'actor' => $actor->getUserIdentifier()]);

        return $release;
    }

    private function draftInvoice(ConstructionContract $contract, string $description, int $amountMinor, array $input): Invoice
    {
        $project = $contract->getProject();
        $client = $project->getClient() ?? throw new ConstructionRefused('The project must be linked to a client.');
        $invoiceDate = $this->contracts->date($input['invoice_date'] ?? null, 'Invoice date');
        $dueDate = $this->contracts->optionalDate($input['due_date'] ?? null, 'Due date');
        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw ConstructionRefused::invalid('The due date must be on or after the invoice date.');
        }
        $line = ['task_id' => null, 'description' => mb_substr($description, 0, 255), 'amount' => $this->invoiceMoney->formatMinor($amountMinor)];
        if ($contract->getTaxCode() !== null) {
            $line['tax_code'] = $contract->getTaxCode();
        }
        $invoice = new Invoice();
        $invoice->setDetails($client, $project, $project->getManager(), (string) $client->getTitle(), (string) $project->getTitle(), $project->getManager()?->getUserIdentifier(), $invoiceDate, $dueDate, $contract->getCurrency(), [$line], $amountMinor);
        try {
            $this->tax->applyTo($invoice);
        } catch (\DomainException $exception) {
            throw new ConstructionRefused($exception->getMessage());
        }

        return $invoice;
    }

    private function persistInvoice(Invoice $invoice): void
    {
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
        $invoice->setInvoiceNumber($this->numbering->provisional('INV', $invoice->getInvoiceDate(), (int) $invoice->getId()));
    }

    private function applyClaim(PaymentApplication $application, ConstructionContract $contract, ?PaymentApplication $previous, array $input): void
    {
        $periodEnd = $this->contracts->date($input['period_end'] ?? null, 'Period end');
        if ($previous !== null && $periodEnd <= $previous->getPeriodEnd()) {
            throw ConstructionRefused::invalid(sprintf('The period must end after the previous certificate (%s).', $previous->getPeriodEnd()->format('Y-m-d')));
        }
        $previousByItem = [];
        foreach ($previous?->getLines() ?? [] as $line) {
            $previousByItem[$line['item_id']] = (int) $line['certified_cumulative_minor'];
        }
        $contractItems = $this->items->findForContract($contract);
        $claimed = $this->amountsByItem($input['lines'] ?? [], 'claimed_cumulative', $contractItems);
        $lines = [];
        foreach ($contractItems as $item) {
            $id = (int) $item->getId();
            $amount = $claimed[$id] ?? $previousByItem[$id] ?? 0;
            unset($claimed[$id]);
            if (!$item->accepts($amount)) {
                throw ConstructionRefused::invalid(sprintf('The claim for %s must lie between zero and the item amount.', $item->getCode()));
            }
            $lines[] = $this->line($item, $previousByItem[$id] ?? 0, $amount);
        }
        if ($lines === []) {
            throw new ConstructionRefused('Add contract items before claiming progress.');
        }
        if ($claimed !== []) {
            throw ConstructionRefused::invalid('Claims can only be made for items of this contract.');
        }
        if (array_sum(array_column($lines, 'claimed_cumulative_minor')) < 0) {
            throw ConstructionRefused::invalid('The claimed value to date cannot be negative.');
        }
        if (array_key_exists('materials_on_site', $input)) {
            $materials = $input['materials_on_site'] === null || $input['materials_on_site'] === '' ? 0 : $this->contracts->amount($input['materials_on_site'], 'Materials on site');
            ConstructionRefused::guard(static fn (): PaymentApplication => $application->claimMaterials($materials));
        }
        ConstructionRefused::guard(static fn (): PaymentApplication => $application->claim($periodEnd, $lines));
    }

    /** @return list<ContractItem> */
    private function itemsOf(Project $project): array
    {
        return $this->items->findForContract($this->contracts->contractFor($project));
    }

    /** @return array{item_id: int, code: string, description: string, item_amount_minor: int, previous_certified_minor: int, claimed_cumulative_minor: int, certified_cumulative_minor: null} */
    private function line(ContractItem $item, int $previous, int $claimed): array
    {
        return [
            'item_id' => (int) $item->getId(),
            'code' => $item->getCode(),
            'description' => $item->getDescription(),
            'item_amount_minor' => $item->getAmountMinor(),
            'previous_certified_minor' => $previous,
            'claimed_cumulative_minor' => $claimed,
            'certified_cumulative_minor' => null,
        ];
    }

    /**
     * Amounts per item from lines giving the amount ($field) or, for a measured item, the quantity done to date
     * (claimed_quantity or certified_quantity), which is priced at the item's rate.
     *
     * @param list<ContractItem> $items
     * @return array<int, int>
     */
    private function amountsByItem(mixed $lines, string $field, array $items = []): array
    {
        $measured = [];
        foreach ($items as $item) {
            if ($item->isMeasured()) {
                $measured[(int) $item->getId()] = $item;
            }
        }
        $quantityField = str_replace('_cumulative', '_quantity', $field);
        if (!is_array($lines) || count($lines) > 500) {
            throw ConstructionRefused::invalid('Give at most 500 lines.');
        }
        $amounts = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['item_id']) || !is_int($line['item_id']) || isset($amounts[$line['item_id']])) {
                throw ConstructionRefused::invalid(sprintf('Each line needs an item_id, once, and %s.', $field));
            }
            if (isset($line[$quantityField]) && !isset($line[$field])) {
                $item = $measured[$line['item_id']] ?? throw ConstructionRefused::invalid('A quantity can only be given for a measured item.');
                $quantity = is_string($line[$quantityField]) ? $this->money->parseQuantity($line[$quantityField]) : null;
                if ($quantity === null) {
                    throw ConstructionRefused::invalid(sprintf('The quantity for %s must be a number with at most three decimals.', $item->getCode()));
                }
                $amounts[$line['item_id']] = $this->contracts->extend($quantity, (int) $item->getRateMinor());
                continue;
            }
            $amounts[$line['item_id']] = $this->contracts->amount($line[$field] ?? null, 'Line amount', true);
        }

        return $amounts;
    }

    private function requiredText(mixed $value, int $max, string $label): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
            throw ConstructionRefused::invalid(sprintf('%s is required (up to %d characters).', $label, $max));
        }

        return trim($value);
    }
}
