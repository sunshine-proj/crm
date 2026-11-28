<?php

namespace App\Tests\Unit\Entity;

use App\Entity\BudgetTransfer;
use App\Entity\ChangeOrder;
use App\Entity\ConstructionContract;
use App\Entity\ContractItem;
use App\Entity\CostCode;
use App\Entity\Expense;
use App\Entity\Invoice;
use App\Entity\PayableBill;
use App\Entity\PaymentApplication;
use App\Entity\Project;
use App\Entity\PunchItem;
use App\Entity\Rfi;
use App\Entity\RetentionRelease;
use App\Entity\SiteDiaryEntry;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractClaim;
use App\Entity\SubcontractorDocument;
use App\Entity\Supplier;
use App\Entity\Task;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

/** Domain rules of the construction records that do not need a database. */
final class ConstructionEntitiesTest extends TestCase
{
    private int $nextId = 1;

    public function test_contract_retention_range_and_lock_after_billing(): void
    {
        $contract = new ConstructionContract($this->project(), 'EUR', 500);
        $contract->setRetentionBp(1000);
        $contract->markBillingStarted();
        self::assertTrue($contract->isBillingStarted());
        $contract->setRetentionBp(1000);
        $this->assertRefused(\DomainException::class, static fn () => $contract->setRetentionBp(500));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new ConstructionContract($this->project(), 'EUR', 2001));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $contract->describe(null, null, new \DateTimeImmutable('2026-05-01'), new \DateTimeImmutable('2026-04-01')));
    }

    public function test_contract_items_and_cost_codes_validate_their_fields(): void
    {
        $project = $this->project();
        $contract = new ConstructionContract($project, 'EUR', 500);
        $code = new CostCode($project, ' 01 ', ' Ground ', 100);
        self::assertSame(['01', 'Ground'], [$code->getCode(), $code->getName()]);
        $this->assertRefused(\InvalidArgumentException::class, static fn () => new CostCode($project, '', 'x', 0));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $code->setBudgetMinor(-1));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $code->forecast(-1, $this->user()));

        $item = new ContractItem($contract, 'A1', 'Works', 5000, null);
        self::assertTrue($item->accepts(0) && $item->accepts(5000));
        self::assertFalse($item->accepts(5001) || $item->accepts(-1));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => new ContractItem($contract, 'A2', 'Omit', -1, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new ContractItem($contract, 'A3', 'x', 1, new CostCode($this->project(), '9', 'Other', 0)));

        $changeOrder = new ChangeOrder($project, 2, $this->user(), 'Omit paving', '', 'client_instruction', -2000, [], 0, null);
        $variation = ContractItem::forChangeOrder($contract, $changeOrder);
        self::assertSame(['CO-002', 'Variation: Omit paving', -2000, true], [$variation->getCode(), $variation->getDescription(), $variation->getAmountMinor(), $variation->isVariation()]);
        self::assertTrue($variation->accepts(-2000) && $variation->accepts(-1));
        self::assertFalse($variation->accepts(1));
    }

    public function test_tasks_and_expenses_only_take_cost_codes_of_their_project(): void
    {
        $project = $this->project();
        $code = $this->withId(new CostCode($project, '01', 'Ground', 0));
        $task = (new Task())->setProject($project);
        $task->allocateTo($code);
        self::assertSame($code, $task->getCostCode());
        $task->setProject($project);
        self::assertSame($code, $task->getCostCode(), 'staying in the project keeps the code');
        $task->setProject($this->project());
        self::assertNull($task->getCostCode(), 'moving to another project clears it');
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $task->allocateTo($code));

        $expense = new Expense($project, $this->user(), 'Hire', 100, 'EUR', new \DateTimeImmutable('2026-03-01'));
        $expense->allocateTo($code);
        self::assertSame($code, $expense->getCostCode());
        $this->assertRefused(\InvalidArgumentException::class, fn () => $expense->allocateTo(new CostCode($this->project(), '02', 'Other', 0)));
    }

    public function test_change_order_lifecycle_and_four_eyes(): void
    {
        $author = $this->user();
        $changeOrder = new ChangeOrder($this->project(), 1, $author, 'Extra', 'd', 'contractor_claim', 500, [['cost_code_id' => 1, 'amount_minor' => 300], ['cost_code_id' => 2, 'amount_minor' => -100]], 3, 'CI-9');
        self::assertSame(['CO-001', 200], [$changeOrder->getReference(), $changeOrder->getCostTotalMinor()]);
        $this->assertRefused(\DomainException::class, fn () => $changeOrder->decide('approved', $this->user(), null));
        $changeOrder->submit();
        $this->assertRefused(\DomainException::class, static fn () => $changeOrder->describe('x', '', 'client_instruction', 1, [], 0, null));
        $this->assertRefused(\DomainException::class, static fn () => $changeOrder->decide('approved', $author, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $changeOrder->decide('maybe', $this->user(), null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $changeOrder->decide('rejected', $this->user(), ' '));
        $changeOrder->decide('rejected', $this->user(), 'Not instructed');
        self::assertSame(['rejected', 'Not instructed'], [$changeOrder->getStatus(), $changeOrder->getDecisionComment()]);
        $this->assertRefused(\DomainException::class, static fn () => $changeOrder->withdraw());

        $this->assertRefused(\InvalidArgumentException::class, fn () => new ChangeOrder($this->project(), 1, $author, 'Empty', '', 'client_instruction', 0, [], 0, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new ChangeOrder($this->project(), 1, $author, 'x', '', 'rumour', 1, [], 0, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new ChangeOrder($this->project(), 0, $author, 'x', '', 'client_instruction', 1, [], 0, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new ChangeOrder($this->project(), 1, $author, 'x', '', 'client_instruction', 0, [], 3651, null));
    }

    public function test_payment_application_net_due_and_invoice_link(): void
    {
        // Previously certified 28000.00 with 1400.00 retention; now 80000.00 with 4000.00.
        $application = new PaymentApplication($this->project(), 2, $this->user(), 'EUR', 500, 28000_00, 1400_00);
        $lines = [$this->line(1, 50000_00, 20000_00, 50000_00), $this->line(2, 70000_00, 8000_00, 30000_00)];
        $application->claim(new \DateTimeImmutable('2026-04-30'), $lines);
        self::assertSame([80000_00, 'PA-002'], [$application->getClaimedMinor(), $application->getReference()]);
        $this->assertRefused(\DomainException::class, fn () => $application->certify([1 => 1, 2 => 1], 0, 'r', 'c', new \DateTimeImmutable(), $this->user()));
        $application->submit();
        $this->assertRefused(\DomainException::class, static fn () => $application->claim(new \DateTimeImmutable(), $lines));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $application->certify([1 => 50000_00], 0, 'r', 'c', new \DateTimeImmutable(), $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $application->certify([1 => 100, 2 => 100], 300, 'r', 'c', new \DateTimeImmutable(), $this->user()));
        $application->returnToDraft();
        $application->submit();
        $application->certify([1 => 50000_00, 2 => 30000_00], 4000_00, 'IPC-2', 'J. Engineer', new \DateTimeImmutable('2026-05-05'), $this->user());
        self::assertSame([80000_00, 4000_00, 49400_00, true], [$application->getCertifiedMinor(), $application->getRetentionMinor(), $application->getNetDueMinor(), $application->awaitsInvoice()]);

        $invoice = new Invoice();
        $application->markInvoiced($invoice);
        self::assertSame(['invoiced', false], [$application->getStatus(), $application->awaitsInvoice()]);
        $application->releaseInvoice();
        self::assertSame(['certified', null], [$application->getStatus(), $application->getInvoice()]);
        $this->assertRefused(\DomainException::class, static fn () => $application->claim(new \DateTimeImmutable(), $lines));
        $fresh = new PaymentApplication($this->project(), 1, $this->user(), 'EUR', 500, 0, 0);
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $fresh->claim(new \DateTimeImmutable(), []));
    }

    public function test_a_certificate_that_adds_nothing_cannot_be_invoiced(): void
    {
        $application = new PaymentApplication($this->project(), 3, $this->user(), 'EUR', 0, 1000, 0);
        $application->claim(new \DateTimeImmutable('2026-06-30'), [$this->line(1, 5000, 1000, 800)]);
        $application->submit();
        $application->certify([1 => 800], 0, 'IPC-3', 'J. Engineer', new \DateTimeImmutable(), $this->user());
        self::assertSame([-200, false], [$application->getNetDueMinor(), $application->awaitsInvoice()]);
        $this->assertRefused(\DomainException::class, static fn () => $application->markInvoiced(new Invoice()));
        $this->assertRefused(\DomainException::class, static fn () => $application->releaseInvoice());
    }

    public function test_subcontract_value_and_claim_rules(): void
    {
        $project = $this->project();
        $code = $this->withId(new CostCode($project, '01', 'Ground', 0));
        $agreement = new SubcontractAgreement($project, 1, new Supplier('S', 'Sub Ltd', null, null, null), $code, 'Concrete', 'Slabs', 30000, 'EUR', 500, $this->user());
        self::assertSame('SC-001', $agreement->getReference());
        $this->assertRefused(\InvalidArgumentException::class, fn () => new SubcontractAgreement($this->project(), 1, new Supplier('S', 'Sub', null, null, null), $code, 'x', '', 1, 'EUR', 0, $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new SubcontractAgreement($project, 1, new Supplier('S', 'Sub', null, null, null), $code, 'x', '', 1, 'EUR', 2500, $this->user()));
        $this->assertRefused(\DomainException::class, static fn () => $agreement->revalue(10000, 12000));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $agreement->revalue(0, 0));

        $verifier = $this->user();
        $claim = new SubcontractClaim($agreement, 2, new \DateTimeImmutable('2026-04-30'), 25000, 11000, 550, 'INV-2', $this->user());
        $this->assertRefused(\DomainException::class, fn () => $claim->approve(20000, 1000, $this->user(), null));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $claim->verify(10000, $verifier, null));
        $claim->verify(25000, $verifier, ' ok ');
        self::assertSame(['verified', 'ok'], [$claim->getStatus(), $claim->getComment()]);
        $this->assertRefused(\DomainException::class, static fn () => $claim->verify(25000, $verifier, null));
        $this->assertRefused(\DomainException::class, static fn () => $claim->approve(24000, 1200, $verifier, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $claim->approve(26000, 1300, $this->user(), null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $claim->approve(24000, 24001, $this->user(), null));
        $claim->approve(24000, 1200, $this->user(), null);
        self::assertSame([12350, 'ok', false], [$claim->getNetPayableMinor(), $claim->getComment(), $claim->isOpen()]);
        $this->assertRefused(\DomainException::class, fn () => $claim->reject($this->user(), 'late'));

        $this->assertRefused(\InvalidArgumentException::class, fn () => new SubcontractClaim($agreement, 3, new \DateTimeImmutable(), 31000, 0, 0, null, $this->user()));
        $open = new SubcontractClaim($agreement, 3, new \DateTimeImmutable(), 26000, 24000, 1200, null, $this->user());
        $this->assertRefused(\InvalidArgumentException::class, fn () => $open->reject($this->user(), ''));
        $open->reject($this->user(), 'Duplicate');
        $agreement->close();
        $this->assertRefused(\DomainException::class, static fn () => $agreement->close());
        $this->assertRefused(\DomainException::class, static fn () => $agreement->revalue(40000, 0));
        $this->assertRefused(\DomainException::class, fn () => new SubcontractClaim($agreement, 4, new \DateTimeImmutable(), 26000, 24000, 0, null, $this->user()));
    }

    public function test_site_diary_entry_validation_and_sign_off(): void
    {
        $entry = new SiteDiaryEntry($this->project(), new \DateTimeImmutable('2026-11-02'), $this->user());
        $this->assertRefused(\DomainException::class, fn () => $entry->signOff($this->user()));
        $entry->record(' Dry ', [['trade' => ' Concrete ', 'company' => '', 'headcount' => 6]], ['work_done' => ' Slab ', 'delays' => '  ']);
        self::assertSame(['Dry', 6, 'Slab', '', 'Concrete'], [$entry->getWeather(), $entry->getHeadcount(), $entry->getSection('work_done'), $entry->getSection('delays'), $entry->getWorkforce()[0]['trade']]);
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $entry->record('', [], ['gossip' => 'x']));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $entry->record('', [], ['work_done' => str_repeat('x', SiteDiaryEntry::MAX_TEXT + 1)]));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $entry->record(str_repeat('x', 121), [], []));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $entry->record('', array_fill(0, 51, ['trade' => 'x', 'company' => '', 'headcount' => 1]), []));
        $entry->signOff($this->user());
        $this->assertRefused(\DomainException::class, static fn () => $entry->record('', [], []));
    }

    public function test_retention_release_needs_a_positive_amount_and_reason(): void
    {
        $release = new RetentionRelease($this->project(), 2000_00, 'EUR', ' Practical completion ', new Invoice(), $this->user());
        self::assertSame('Practical completion', $release->getReason());
        $this->assertRefused(\InvalidArgumentException::class, fn () => new RetentionRelease($this->project(), 0, 'EUR', 'x', new Invoice(), $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new RetentionRelease($this->project(), 1, 'EUR', ' ', new Invoice(), $this->user()));
    }

    public function test_contract_advance_rules(): void
    {
        $contract = new ConstructionContract($this->project(), 'EUR', 500);
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $contract->setAdvance(1000, 0));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $contract->setAdvance(1000, 10_001));
        $this->assertRefused(\DomainException::class, static fn () => $contract->markAdvanceInvoiced(new Invoice()));
        $contract->setAdvance(1000, 2000);
        $contract->setAdvance(0, 2000);
        self::assertSame([0, 0], [$contract->getAdvanceMinor(), $contract->getAdvanceRecoveryBp()], 'no advance, no recovery');
        $contract->setAdvance(1000, 2000);
        $contract->markAdvanceInvoiced(new Invoice());
        self::assertTrue($contract->isAdvanceInvoiced());
        $contract->setAdvance(1000, 2000);
        $this->assertRefused(\DomainException::class, static fn () => $contract->setAdvance(500, 2000));
        $this->assertRefused(\DomainException::class, static fn () => $contract->markAdvanceInvoiced(new Invoice()));
        $contract->releaseAdvanceInvoice();
        $contract->setAdvance(500, 2000);
    }

    public function test_advance_recovery_enters_net_due_and_never_falls(): void
    {
        $application = new PaymentApplication($this->project(), 2, $this->user(), 'EUR', 500, 2000_00, 100_00, 400_00);
        $application->claim(new \DateTimeImmutable('2026-04-30'), [$this->line(1, 10000_00, 2000_00, 8000_00)]);
        $application->submit();
        $this->assertRefused(\InvalidArgumentException::class, fn () => $application->certify([1 => 8000_00], 400_00, 'r', 'c', new \DateTimeImmutable(), $this->user(), 399_00));
        $application->certify([1 => 8000_00], 400_00, 'IPC-2', 'J. Engineer', new \DateTimeImmutable(), $this->user(), 1000_00);
        // (8000 - 400 - 1000) - (2000 - 100 - 400) = 5100.
        self::assertSame([1000_00, 5100_00], [$application->getAdvanceRecoveredMinor(), $application->getNetDueMinor()]);
    }

    public function test_budget_transfer_rules(): void
    {
        $project = $this->project();
        $from = $this->withId(new CostCode($project, '01', 'A', 1000));
        $to = $this->withId(new CostCode($project, '02', 'B', 0));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new BudgetTransfer($from, $from, 1, 'x', $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new BudgetTransfer($from, $this->withId(new CostCode($this->project(), '9', 'C', 0)), 1, 'x', $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new BudgetTransfer($from, $to, 0, 'x', $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new BudgetTransfer($from, $to, 1, ' ', $this->user()));
        $requester = $this->user();
        $transfer = new BudgetTransfer($from, $to, 500, ' Move ', $requester);
        self::assertSame(['Move', 'submitted', $project], [$transfer->getReason(), $transfer->getStatus(), $transfer->getProject()]);
        $this->assertRefused(\DomainException::class, static fn () => $transfer->decide('approved', $requester, null));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $transfer->decide('maybe', $this->user(), null));
        $transfer->decide('approved', $this->user(), ' ok ');
        self::assertSame(['approved', 'ok'], [$transfer->getStatus(), $transfer->getDecisionComment()]);
        $this->assertRefused(\DomainException::class, fn () => $transfer->decide('rejected', $this->user(), 'late'));
    }

    public function test_compliance_documents_and_claim_billing(): void
    {
        $supplier = new Supplier('S', 'Sub Ltd', null, null, null);
        $this->assertRefused(\InvalidArgumentException::class, fn () => new SubcontractorDocument($supplier, 'horoscope', 'x', new \DateTimeImmutable(), $this->user()));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new SubcontractorDocument($supplier, 'insurance', ' ', new \DateTimeImmutable(), $this->user()));
        $document = new SubcontractorDocument($supplier, 'insurance', 'POL-1', new \DateTimeImmutable('2026-06-30'), $this->user());
        self::assertTrue($document->isValidOn(new \DateTimeImmutable('2026-06-30 17:00')));
        self::assertFalse($document->isValidOn(new \DateTimeImmutable('2026-07-01')));

        $project = $this->project();
        $agreement = new SubcontractAgreement($project, 1, $supplier, $this->withId(new CostCode($project, '01', 'A', 0)), 'Steel', '', 20000, 'EUR', 500, $this->user());
        $agreement->requireDocuments(['safety_certificate', 'insurance', 'insurance']);
        self::assertSame(['insurance', 'safety_certificate'], $agreement->getRequiredDocuments());
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $agreement->requireDocuments(['permit']));

        $claim = new SubcontractClaim($agreement, 1, new \DateTimeImmutable(), 8000, 0, 0, null, $this->user());
        $bill = new PayableBill('Sub Ltd', 'INV-1', 'EUR', 7600, new \DateTimeImmutable(), null);
        $this->assertRefused(\DomainException::class, static fn () => $claim->billAs($bill));
        $this->assertRefused(\InvalidArgumentException::class, fn () => $claim->overrideCompliance(' ', $this->user()));
        $claim->overrideCompliance('Renewal pending', $this->user());
        $claim->verify(8000, $this->user(), null);
        $claim->approve(8000, 400, $this->user(), null);
        self::assertTrue($claim->awaitsPayable());
        $claim->billAs($bill);
        self::assertSame([$bill, false, 'Renewal pending'], [$claim->getPayableBill(), $claim->awaitsPayable(), $claim->getComplianceOverride()]);
        $this->assertRefused(\DomainException::class, static fn () => $claim->billAs($bill));
    }

    public function test_rfi_lifecycle(): void
    {
        $rfi = new Rfi($this->project(), 3, ' Beam ', ' Which size? ', ' Engineer ', new \DateTimeImmutable('2026-11-10'), $this->user());
        self::assertSame(['RFI-003', 'Beam', 'Engineer'], [$rfi->getReference(), $rfi->getSubject(), $rfi->getAddressedTo()]);
        self::assertTrue($rfi->isOverdueOn(new \DateTimeImmutable('2026-11-11')));
        self::assertFalse($rfi->isOverdueOn(new \DateTimeImmutable('2026-11-10 18:00')));
        $this->assertRefused(\InvalidArgumentException::class, fn () => new Rfi($this->project(), 0, 'x', 'y', 'z', new \DateTimeImmutable(), $this->user()));
        $this->assertRefused(\DomainException::class, fn () => $rfi->close($this->user()));
        $this->assertRefused(\DomainException::class, static fn () => $rfi->reopen(new \DateTimeImmutable(), 'why'));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $rfi->recordAnswer(' ', 'J', new \DateTimeImmutable()));
        $rfi->recordAnswer('HEB 300', 'J. Engineer', new \DateTimeImmutable('2026-11-09'));
        self::assertFalse($rfi->isOverdueOn(new \DateTimeImmutable('2026-12-01')), 'answered RFIs are not overdue');
        $this->assertRefused(\DomainException::class, static fn () => $rfi->ask('x', 'y', 'z', new \DateTimeImmutable()));
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $rfi->reopen(new \DateTimeImmutable(), ' '));
        $rfi->reopen(new \DateTimeImmutable('2026-11-20'), 'Detail missing');
        self::assertSame(['open', null], [$rfi->getStatus(), $rfi->getAnswer()]);
        self::assertStringContainsString("Previous answer from J. Engineer (2026-11-09):\nHEB 300", $rfi->getQuestion());
        $rfi->recordAnswer('SK-12', 'J. Engineer', new \DateTimeImmutable('2026-11-18'));
        $rfi->close($this->user());
        self::assertSame('closed', $rfi->getStatus());
    }

    public function test_punch_item_lifecycle(): void
    {
        $item = new PunchItem($this->project(), 1, $this->user(), true);
        $this->assertRefused(\InvalidArgumentException::class, static fn () => $item->describe('Tile', '', ' ', null, null));
        $item->describe(' Tile ', ' cracked ', ' Bath 2.04 ', new Supplier('T', 'Tiling Co', null, null, null), new \DateTimeImmutable('2026-11-15'));
        self::assertSame(['D-001', 'Tile', 'cracked', 'Bath 2.04', true], [$item->getReference(), $item->getTitle(), $item->getDescription(), $item->getLocation(), $item->isDefectsPeriod()]);
        self::assertTrue($item->isOverdueOn(new \DateTimeImmutable('2026-11-16')));
        $this->assertRefused(\DomainException::class, fn () => $item->close('ok', $this->user()));
        $this->assertRefused(\DomainException::class, static fn () => $item->reopen('x'));
        $item->markReady();
        $this->assertRefused(\DomainException::class, static fn () => $item->markReady());
        $this->assertRefused(\InvalidArgumentException::class, fn () => $item->close(' ', $this->user()));
        $item->close('Replaced', $this->user());
        self::assertFalse($item->isOverdueOn(new \DateTimeImmutable('2027-01-01')));
        $this->assertRefused(\DomainException::class, static fn () => $item->describe('x', '', 'y', null, null));
        $item->reopen('Cracked again');
        self::assertSame(['open', null], [$item->getStatus(), $item->getEvidence()]);
        self::assertStringEndsWith('Reopened: Cracked again', $item->getDescription());
    }

    /** @return array{item_id: int, code: string, description: string, item_amount_minor: int, previous_certified_minor: int, claimed_cumulative_minor: int, certified_cumulative_minor: null} */
    private function line(int $id, int $amount, int $previous, int $claimed): array
    {
        return ['item_id' => $id, 'code' => 'A'.$id, 'description' => 'Item', 'item_amount_minor' => $amount, 'previous_certified_minor' => $previous, 'claimed_cumulative_minor' => $claimed, 'certified_cumulative_minor' => null];
    }

    /** @param class-string<\Throwable> $exception */
    private function assertRefused(string $exception, callable $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $thrown) {
            self::assertInstanceOf($exception, $thrown, $thrown->getMessage());

            return;
        }
        self::fail(sprintf('Expected %s.', $exception));
    }

    private function project(): Project
    {
        return $this->withId((new Project())->setTitle('Build'));
    }

    private function user(): User
    {
        return $this->withId((new User())->setEmail('u'.$this->nextId.'@example.test'));
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function withId(object $entity): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $this->nextId++);

        return $entity;
    }
}
