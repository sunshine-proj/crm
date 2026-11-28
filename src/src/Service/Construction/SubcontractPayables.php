<?php

namespace App\Service\Construction;

use App\Entity\PayableBill;
use App\Entity\SubcontractClaim;
use App\Entity\User;
use App\Repository\BackChargeRepository;
use App\Repository\PayableBillRepository;
use App\Service\FinancePostingService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns an approved subcontractor claim into a vendor bill for its net payable amount (after retention), posted like
 * any vendor bill that is not matched to a purchase order: project expense against accounts payable. Payment then
 * goes through the ordinary payables flow. A claim is billed once; compliance gaps block it unless overridden.
 */
final class SubcontractPayables
{
    public function __construct(
        private readonly PayableBillRepository $bills,
        private readonly SubcontractCompliance $compliance,
        private readonly ContractService $contracts,
        private readonly FinancePostingService $postingService,
        private readonly ConstructionLedger $ledger,
        private readonly BackChargeRepository $backCharges,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input vendor_reference, bill_date, due_date */
    public function bill(SubcontractClaim $claim, array $input, User $actor, \DateTimeImmutable $today): PayableBill
    {
        if (!$claim->awaitsPayable()) {
            throw new ConstructionRefused($claim->getPayableBill() !== null ? 'This claim has already been billed.' : 'Only an approved claim with an amount payable can be billed.');
        }
        $gaps = $this->compliance->gaps($claim->getAgreement(), $today);
        if ($gaps !== [] && $claim->getComplianceOverride() === null) {
            throw new ConstructionRefused(sprintf('Compliance documents missing or expired: %s.', implode(', ', $gaps)));
        }
        $agreement = $claim->getAgreement();
        $vendor = $agreement->getSupplier()->getName();
        $reference = is_string($input['vendor_reference'] ?? null) && trim($input['vendor_reference']) !== '' ? trim($input['vendor_reference']) : (string) $claim->getSupplierReference();
        if ($reference === '' || mb_strlen($reference) > 80) {
            throw ConstructionRefused::invalid("Give the subcontractor's invoice reference (up to 80 characters).");
        }
        $billDate = $this->contracts->date($input['bill_date'] ?? null, 'Bill date');
        $dueDate = $this->contracts->optionalDate($input['due_date'] ?? null, 'Due date');
        if ($dueDate === null && $agreement->getPaymentTermsDays() !== null) {
            $dueDate = $billDate->modify(sprintf('+%d days', $agreement->getPaymentTermsDays()));
        }
        if ($dueDate !== null && $dueDate < $billDate) {
            throw ConstructionRefused::invalid('The due date must be on or after the bill date.');
        }
        if ($this->bills->findOneBy(['vendorName' => $vendor, 'vendorReference' => $reference]) !== null) {
            throw new ConstructionRefused('This vendor bill reference already exists.');
        }
        try {
            $this->postingService->assertCanPost($billDate, ['project_expense', 'accounts_payable']);
        } catch (\DomainException $exception) {
            throw new ConstructionRefused($exception->getMessage());
        }
        // Open back-charges come off this bill, oldest first, as far as the net payable covers them.
        $net = (int) $claim->getNetPayableMinor();
        $deducted = [];
        $deductedMinor = 0;
        foreach ($this->backCharges->findBy(['agreement' => $agreement, 'status' => 'open'], ['chargedOn' => 'ASC', 'id' => 'ASC']) as $charge) {
            if ($deductedMinor + $charge->getAmountMinor() < $net) {
                $deducted[] = $charge;
                $deductedMinor += $charge->getAmountMinor();
            }
        }
        $amount = $net - $deductedMinor;
        $bill = new PayableBill($vendor, $reference, $agreement->getCurrency(), $amount, $billDate, $dueDate);
        $this->postingService->runAtomically(function () use ($bill, $claim, $billDate, $amount, $agreement, $deducted): void {
            $this->entityManager->refresh($claim, LockMode::PESSIMISTIC_WRITE);
            if (!$claim->awaitsPayable()) {
                throw new ConstructionRefused('This claim has just been billed.');
            }
            $this->entityManager->persist($bill);
            $this->entityManager->flush();
            $claim->billAs($bill);
            foreach ($deducted as $charge) {
                $charge->deductFrom($bill);
            }
            $this->entityManager->flush();
            $this->postingService->post('vendor_bill', (int) $bill->getId(), $billDate, $bill->getCurrency(), sprintf('Subcontract %s claim %d', $agreement->getReference(), $claim->getNumber()), [
                ['role' => 'project_expense', 'debit_minor' => $amount, 'credit_minor' => 0, 'memo' => $deducted === [] ? 'Subcontractor claim, net of retention' : 'Subcontractor claim, net of retention and back-charges'],
                ['role' => 'accounts_payable', 'debit_minor' => 0, 'credit_minor' => $amount, 'memo' => 'Subcontractor payable'],
            ]);
            $this->ledger->postClaimRetention($claim, $billDate);
        });
        $this->auditLogger->info('Subcontractor claim billed.', ['claim_id' => $claim->getId(), 'payable_bill_id' => $bill->getId(), 'amount_minor' => $amount, 'back_charges_minor' => $deductedMinor, 'actor' => $actor->getUserIdentifier()]);

        return $bill;
    }
}
