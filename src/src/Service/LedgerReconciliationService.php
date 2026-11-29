<?php

namespace App\Service;

use App\Entity\JournalEntry;
use App\Repository\CreditNoteRepository;
use App\Repository\ExpenseReimbursementRepository;
use App\Repository\ExpenseRepository;
use App\Entity\InventoryValuation;
use App\Repository\InventoryValuationRepository;
use App\Repository\InvoiceRepository;
use App\Repository\JournalEntryRepository;
use App\Repository\PayableBillRepository;
use App\Repository\PayablePaymentRepository;
use App\Repository\PaymentRepository;

/**
 * Compares operational sub-ledgers (invoices, receipts, vendor bills, payments, expenses) with the posted general
 * ledger for one currency: per-source amounts, orphaned postings, and the AR/AP control-account balances.
 * All amounts are integer minor units.
 */
final class LedgerReconciliationService
{
    /** @var array<string, string> posting source type => human record type */
    private const SOURCES = [
        'invoice_issue' => 'invoice',
        'customer_receipt' => 'customer_receipt',
        'credit_note' => 'credit_note',
        'vendor_bill' => 'vendor_bill',
        'vendor_payment' => 'vendor_payment',
        'expense_approval' => 'approved_expense',
        'expense_reimbursement' => 'expense_reimbursement',
        'inventory_receipt' => 'inventory_receipt',
        'inventory_dispatch' => 'inventory_dispatch',
        'inventory_customer_return' => 'inventory_customer_return',
        'inventory_supplier_return' => 'inventory_supplier_return',
        'inventory_adjustment' => 'inventory_adjustment',
        'inventory_opening' => 'inventory_opening',
        'construction_certificate' => 'payment_certificate',
        'construction_advance_reclass' => 'advance_invoice',
        'construction_retention_release' => 'retention_release_invoice',
        'subcontract_retention' => 'subcontract_retention',
        'construction_revenue_recognition' => 'revenue_recognition',
        'payment_refund' => 'payment_refund',
        'provider_payout' => 'provider_payout',
        'payment_chargeback' => 'payment_chargeback',
        'gift_card_issue' => 'gift_card',
        'gift_card_expiry' => 'gift_card_expiry',
        'gift_card_void' => 'gift_card_void',
    ];

    /** @var array<string, string> valuation kind => posting source type */
    private const VALUATION_SOURCES = [
        InventoryValuation::RECEIPT => 'inventory_receipt',
        InventoryValuation::DISPATCH => 'inventory_dispatch',
        InventoryValuation::CUSTOMER_RETURN => 'inventory_customer_return',
        InventoryValuation::SUPPLIER_RETURN => 'inventory_supplier_return',
        InventoryValuation::ADJUSTMENT => 'inventory_adjustment',
        InventoryValuation::OPENING => 'inventory_opening',
    ];

    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly PayableBillRepository $billRepository,
        private readonly PayablePaymentRepository $billPaymentRepository,
        private readonly ExpenseRepository $expenseRepository,
        private readonly ExpenseReimbursementRepository $reimbursementRepository,
        private readonly JournalEntryRepository $journalRepository,
        private readonly FinancePostingService $postingService,
        private readonly InventoryValuationRepository $valuationRepository,
        private readonly CreditNoteRepository $creditNoteRepository,
        private readonly \App\Service\Construction\ConstructionLedger $constructionLedger,
        private readonly \App\Repository\PaymentApplicationRepository $applicationRepository,
        private readonly \App\Repository\ConstructionContractRepository $contractRepository,
        private readonly \App\Repository\RetentionReleaseRepository $releaseRepository,
        private readonly \App\Repository\SubcontractClaimRepository $claimRepository,
        private readonly \App\Repository\RevenueRecognitionEntryRepository $recognitionRepository,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{
     *   currency: string,
     *   missing: list<array{source_type: string, source_id: int, reference: string, expected_minor: int}>,
     *   amount_mismatches: list<array{source_type: string, source_id: int, reference: string, expected_minor: int, posted_minor: int}>,
     *   orphaned: list<array{source_type: string, source_id: int, entry_number: string|null, posted_minor: int}>,
     *   receivables: array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null},
     *   payables: array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null},
     *   inventory: array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null},
     *   goods_received_not_invoiced: array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null},
     *   tax_payable: array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null},
     *   reconciled: bool
     * }
     */
    public function reconcile(string $currency): array
    {
        $sources = $this->collectSources($currency);
        $postings = [];
        $entries = $this->journalRepository->findPosted(null, null, $currency);
        foreach ($entries as $entry) {
            if (isset(self::SOURCES[$entry->getSourceType()]) && $entry->getSourceId() !== null) {
                $postings[$entry->getSourceType().':'.$entry->getSourceId()] = $entry;
            }
        }

        $missing = [];
        $mismatches = [];
        foreach ($sources as $key => $source) {
            $entry = $postings[$key] ?? null;
            if ($entry === null) {
                $missing[] = ['source_type' => $source['record_type'], 'source_id' => $source['id'], 'reference' => $source['reference'], 'expected_minor' => $source['amount']];
                continue;
            }
            $posted = $this->debitTotal($entry);
            if ($posted !== $source['amount']) {
                $mismatches[] = ['source_type' => $source['record_type'], 'source_id' => $source['id'], 'reference' => $source['reference'], 'expected_minor' => $source['amount'], 'posted_minor' => $posted];
            }
        }
        $orphaned = [];
        foreach ($postings as $key => $entry) {
            if (!isset($sources[$key])) {
                $orphaned[] = ['source_type' => $entry->getSourceType(), 'source_id' => (int) $entry->getSourceId(), 'entry_number' => $entry->getEntryNumber(), 'posted_minor' => $this->debitTotal($entry)];
            }
        }

        $mappings = $this->postingService->accountMappings();
        // Refunds of settled online payments put the money back on the customer's balance until a credit note.
        $arSub = $this->subledgerTotal($sources, ['invoice_issue', 'payment_refund'], ['customer_receipt', 'credit_note']);
        $apSub = $this->subledgerTotal($sources, ['vendor_bill'], ['vendor_payment']);
        $arLedger = $this->controlBalance($entries, $mappings['accounts_receivable'] ?? null, true);
        $apLedger = $this->controlBalance($entries, $mappings['accounts_payable'] ?? null, false);

        $receivables = ['subledger_minor' => $arSub, 'ledger_minor' => $arLedger, 'difference_minor' => $arLedger === null ? null : $arLedger - $arSub];
        $payables = ['subledger_minor' => $apSub, 'ledger_minor' => $apLedger, 'difference_minor' => $apLedger === null ? null : $apLedger - $apSub];

        [$inventorySub, $grniSub] = $this->inventorySubledgers($currency);
        $invLedger = $this->controlBalance($entries, $mappings['inventory'] ?? null, true);
        $grniLedger = $this->controlBalance($entries, $mappings['goods_received_not_invoiced'] ?? null, false);
        $inventory = ['subledger_minor' => $inventorySub, 'ledger_minor' => $invLedger, 'difference_minor' => $invLedger === null ? null : $invLedger - $inventorySub];
        $grni = ['subledger_minor' => $grniSub, 'ledger_minor' => $grniLedger, 'difference_minor' => $grniLedger === null ? null : $grniLedger - $grniSub];
        $taxSub = $this->outputTaxTotal($currency);
        $taxLedger = $this->controlBalance($entries, $mappings['tax_payable'] ?? null, false);
        $taxPayable = ['subledger_minor' => $taxSub, 'ledger_minor' => $taxLedger, 'difference_minor' => $taxLedger === null ? null : $taxLedger - $taxSub];

        return [
            'currency' => $currency,
            'missing' => $missing,
            'amount_mismatches' => $mismatches,
            'orphaned' => $orphaned,
            'receivables' => $receivables,
            'payables' => $payables,
            'inventory' => $inventory,
            'goods_received_not_invoiced' => $grni,
            'tax_payable' => $taxPayable,
            'reconciled' => $missing === [] && $mismatches === [] && $orphaned === []
                && $this->controlIsReconciled($receivables) && $this->controlIsReconciled($payables)
                && $this->controlIsReconciled($inventory) && $this->controlIsReconciled($grni) && $this->controlIsReconciled($taxPayable),
        ];
    }

    /** Output tax on issued invoices less tax reversed by credit notes (VAT settlements are not tracked here). */
    private function outputTaxTotal(string $currency): int
    {
        $tax = 0;
        foreach ($this->invoiceRepository->findBy(['currency' => $currency]) as $invoice) {
            if (in_array($invoice->getStatus(), ['issued', 'partially_paid', 'paid', 'credited'], true)) {
                $tax += $invoice->getTaxMinor();
            }
        }
        foreach ($this->creditNoteRepository->findAll() as $note) {
            if ($note->getCurrency() === $currency) {
                $tax -= $note->getTaxMinor();
            }
        }

        return $tax;
    }

    /**
     * A control with a ledger balance must match its sub-ledger. An unmapped control is fine only while its
     * sub-ledger is empty (nothing could have been posted to it).
     *
     * @param array{subledger_minor: int, ledger_minor: int|null, difference_minor: int|null} $control
     */
    private function controlIsReconciled(array $control): bool
    {
        return ($control['difference_minor'] ?? ($control['subledger_minor'] === 0 ? 0 : null)) === 0;
    }

    /** @return array<string, array{id: int, record_type: string, reference: string, amount: int, kind: string}> keyed "type:id" */
    private function collectSources(string $currency): array
    {
        $sources = [];
        $add = static function (string $type, int $id, string $reference, int $amount) use (&$sources): void {
            $sources[$type.':'.$id] = ['id' => $id, 'record_type' => self::SOURCES[$type], 'reference' => $reference, 'amount' => $amount, 'kind' => $type];
        };
        foreach ($this->invoiceRepository->findBy(['currency' => $currency]) as $invoice) {
            if (in_array($invoice->getStatus(), ['issued', 'partially_paid', 'paid', 'credited'], true)) {
                $add('invoice_issue', (int) $invoice->getId(), (string) $invoice->getInvoiceNumber(), $invoice->getTotalMinor());
            }
        }
        foreach ($this->paymentRepository->findAll() as $payment) {
            if ($payment->getInvoice()->getCurrency() === $currency) {
                $add('customer_receipt', (int) $payment->getId(), (string) $payment->getId(), $payment->getAmountMinor());
            }
        }
        foreach ($this->creditNoteRepository->findAll() as $note) {
            if ($note->getCurrency() === $currency) {
                $add('credit_note', (int) $note->getId(), (string) $note->getCreditNoteNumber(), $note->getTotalMinor());
            }
        }
        foreach ($this->billRepository->findBy(['currency' => $currency]) as $bill) {
            $add('vendor_bill', (int) $bill->getId(), $bill->getVendorReference(), $bill->getTotalMinor());
        }
        foreach ($this->billPaymentRepository->findAll() as $payment) {
            if ($payment->getBill()->getCurrency() === $currency) {
                $add('vendor_payment', (int) $payment->getId(), (string) $payment->getId(), $payment->getAmountMinor());
            }
        }
        foreach ($this->expenseRepository->findFiltered(null, 'approved') as $expense) {
            if ($expense->getCurrency() === $currency) {
                $add('expense_approval', (int) $expense->getId(), (string) $expense->getId(), $expense->getAmountMinor());
            }
        }
        foreach ($this->reimbursementRepository->findAll() as $reimbursement) {
            if ($reimbursement->getExpense()->getCurrency() === $currency) {
                $add('expense_reimbursement', (int) $reimbursement->getId(), (string) $reimbursement->getId(), $reimbursement->getAmountMinor());
            }
        }

        foreach ($this->valuationRepository->findAll() as $valuation) {
            // Transfers move value between warehouses inside the inventory account and are never posted.
            if ($valuation->getCurrency() === $currency && $valuation->getValueMinor() !== 0 && $valuation->getKind() !== InventoryValuation::TRANSFER) {
                $add(self::VALUATION_SOURCES[$valuation->getKind()], (int) $valuation->getId(), $valuation->getKind().' #'.$valuation->getSourceId(), abs($valuation->getValueMinor()));
            }
        }
        if ($this->constructionLedger->isActive()) {
            $this->collectConstructionSources($currency, $add);
        }
        $this->collectPaymentSources($currency, $add);

        return $sources;
    }

    /**
     * Online payment postings (PaymentService, PayoutService, GiftCards): refunds and chargebacks of settled payments,
     * payouts, gift cards sold by hand, expired and cancelled ones.
     */
    private function collectPaymentSources(string $currency, callable $add): void
    {
        foreach ($this->entityManager->getRepository(\App\Entity\GiftCard::class)->findBy(['currency' => $currency, 'origin' => 'manual']) as $card) {
            $add('gift_card_issue', (int) $card->getId(), '…'.$card->getLastFour(), $card->getInitialMinor());
        }
        foreach ($this->entityManager->getRepository(\App\Entity\GiftCardTransaction::class)->findBy(['type' => ['expire', 'void']]) as $transaction) {
            $card = $transaction->getCard();
            if ($card->getCurrency() === $currency && ($transaction->getType() === 'expire' || $card->getOrigin() === 'manual')) {
                $add($transaction->getType() === 'expire' ? 'gift_card_expiry' : 'gift_card_void', (int) $transaction->getId(), '…'.$card->getLastFour(), -$transaction->getAmountMinor());
            }
        }
        foreach ($this->entityManager->getRepository(\App\Entity\PaymentRefund::class)->findBy(['status' => 'completed']) as $refund) {
            $payment = $refund->getPayment();
            if ($payment->getCurrency() === $currency && $payment->getSettledPayment() !== null && $refund->getCompletedAt() !== null) {
                $add('payment_refund', (int) $refund->getId(), $payment->getProviderReference(), $refund->getAmountMinor());
            }
        }
        foreach ($this->entityManager->getRepository(\App\Entity\Payout::class)->findBy(['currency' => $currency]) as $payout) {
            $debits = array_sum(array_column(\App\Service\Payments\PayoutService::postingLines($payout), 'debit_minor'));
            if ($debits > 0) {
                $add('provider_payout', (int) $payout->getId(), $payout->getProviderReference(), $debits);
            }
        }
        foreach ($this->entityManager->getRepository(\App\Entity\PaymentDispute::class)->findBy(['status' => 'lost']) as $dispute) {
            if ($dispute->getPayment()->getCurrency() === $currency && $dispute->getPayment()->getSettledPayment() !== null) {
                $add('payment_chargeback', (int) $dispute->getId(), $dispute->getProviderReference(), $dispute->getAmountMinor());
            }
        }
    }

    /** Construction postings expected once its accounts are mapped (see ConstructionLedger). */
    private function collectConstructionSources(string $currency, callable $add): void
    {
        $issued = ['issued', 'partially_paid', 'paid', 'credited'];
        foreach ($this->applicationRepository->findBy(['currency' => $currency, 'status' => ['certified', 'invoiced']]) as $application) {
            [$retention, $advance] = $this->constructionLedger->certificateIncrements($application);
            $amount = abs($retention) + max(0, $advance);
            if ($amount > 0) {
                $add('construction_certificate', (int) $application->getId(), $application->getReference(), $amount);
            }
        }
        foreach ($this->contractRepository->findBy(['currency' => $currency]) as $contract) {
            $invoice = $contract->getAdvanceInvoice();
            if ($invoice !== null && in_array($invoice->getStatus(), $issued, true) && $invoice->getNetMinor() > 0) {
                $add('construction_advance_reclass', (int) $invoice->getId(), (string) $invoice->getInvoiceNumber(), $invoice->getNetMinor());
            }
        }
        foreach ($this->releaseRepository->findBy(['currency' => $currency]) as $release) {
            $invoice = $release->getInvoice();
            if (in_array($invoice->getStatus(), $issued, true) && $invoice->getNetMinor() > 0) {
                $add('construction_retention_release', (int) $invoice->getId(), (string) $invoice->getInvoiceNumber(), $invoice->getNetMinor());
            }
        }
        foreach ($this->claimRepository->findBy(['status' => 'approved']) as $claim) {
            $retention = $this->constructionLedger->claimRetentionIncrement($claim);
            if ($claim->getPayableBill() !== null && $claim->getAgreement()->getCurrency() === $currency && $retention > 0) {
                $add('subcontract_retention', (int) $claim->getId(), $claim->getAgreement()->getReference().' claim '.$claim->getNumber(), $retention);
            }
        }
        foreach ($this->recognitionRepository->findBy(['currency' => $currency]) as $entry) {
            if ($entry->getChangeMinor() !== 0) {
                $add('construction_revenue_recognition', (int) $entry->getId(), $entry->getProject()->getTitle().' '.$entry->getAsOf()->format('Y-m-d'), abs($entry->getChangeMinor()));
            }
        }
    }

    /**
     * Stock value and the goods-received-not-invoiced accrual implied by valuation entries and matched bills.
     *
     * @return array{0: int, 1: int}
     */
    private function inventorySubledgers(string $currency): array
    {
        $stock = 0;
        $accrual = 0;
        foreach ($this->valuationRepository->findBy(['currency' => $currency]) as $valuation) {
            $stock += $valuation->getValueMinor();
            if (in_array($valuation->getKind(), [InventoryValuation::RECEIPT, InventoryValuation::SUPPLIER_RETURN], true)) {
                $accrual += $valuation->getValueMinor();
            }
        }
        foreach ($this->billRepository->findBy(['currency' => $currency]) as $bill) {
            $accrual -= $bill->getAccrualClearedMinor();
        }

        return [$stock, $accrual];
    }

    /**
     * @param array<string, array{amount: int, kind: string}> $sources
     * @param list<string> $increases
     * @param list<string> $decreases
     */
    private function subledgerTotal(array $sources, array $increases, array $decreases): int
    {
        $total = 0;
        foreach ($sources as $source) {
            if (in_array($source['kind'], $increases, true)) {
                $total += $source['amount'];
            } elseif (in_array($source['kind'], $decreases, true)) {
                $total -= $source['amount'];
            }
        }

        return $total;
    }

    /** @param list<JournalEntry> $entries already loaded with all of their lines */
    private function controlBalance(array $entries, ?int $accountId, bool $debitNormal): ?int
    {
        if ($accountId === null) {
            return null;
        }
        $balance = 0;
        foreach ($entries as $entry) {
            foreach ($entry->getLines() as $line) {
                if ($line->getAccount()->getId() !== $accountId) {
                    continue;
                }
                $balance += $debitNormal ? $line->getDebitMinor() - $line->getCreditMinor() : $line->getCreditMinor() - $line->getDebitMinor();
            }
        }

        return $balance;
    }

    private function debitTotal(JournalEntry $entry): int
    {
        $total = 0;
        foreach ($entry->getLines() as $line) {
            $total += $line->getDebitMinor();
        }

        return $total;
    }
}
