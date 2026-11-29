<?php

namespace App\Entity;

use App\Repository\OrganizationSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrganizationSettingsRepository::class)]
#[ORM\Table(name: 'organization_settings')]
#[ORM\Index(columns: ['accounts_receivable_account_id'], name: 'idx_org_settings_ar')]
#[ORM\Index(columns: ['revenue_account_id'], name: 'idx_org_settings_revenue')]
#[ORM\Index(columns: ['cash_account_id'], name: 'idx_org_settings_cash')]
#[ORM\Index(columns: ['accounts_payable_account_id'], name: 'idx_org_settings_ap')]
#[ORM\Index(columns: ['project_expense_account_id'], name: 'idx_org_settings_expense')]
#[ORM\Index(columns: ['expense_payable_account_id'], name: 'idx_org_settings_expense_payable')]
class OrganizationSettings
{
    /** @var list<string> */
    public const SUPPORTED_COUNTRIES = ['LV', 'LT', 'EE', 'DE', 'GB'];

    /** @var list<string> */
    public const SUPPORTED_CURRENCIES = ['EUR', 'GBP', 'USD'];

    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    private int $id = 1;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $countryCode = null;

    #[ORM\Column(length: 3, nullable: true)]
    private ?string $defaultCurrency = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 10])]
    private int $retentionYears = 10;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $updatedBy = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $accountsReceivableAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $revenueAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $cashAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $accountsPayableAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $projectExpenseAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $expensePayableAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $inventoryAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $costOfSalesAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $goodsReceivedNotInvoicedAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $inventoryAdjustmentAccount = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $purchasePriceVarianceAccount = null;

    /** Purchase orders at or above this value (in the default currency) need approval; null disables approvals. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $purchaseApprovalThresholdMinor = null;

    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $taxPayableAccount = null;

    /** Construction: client retention withheld on certificates (asset). */
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $retentionReceivableAccount = null;

    /** Construction: retention withheld from subcontractors (liability). */
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $retentionPayableAccount = null;

    /** Construction: advance payments received from clients, until recovered (liability). */
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $advanceReceivedAccount = null;

    /** Construction: revenue earned but not certified, net of certified ahead of earned (contract asset). */
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $contractWipAccount = null;
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $paymentClearingAccount = null;
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $paymentFeesAccount = null;
    /** E-commerce: gift card balances owed to their holders (liability). */
    #[ORM\ManyToOne(targetEntity: LedgerAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LedgerAccount $giftCardLiabilityAccount = null;

    /** The issuing organisation as it must appear on invoices. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $legalName = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $registrationNumber = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $vatNumber = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $legalAddress = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $contactEmail = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $paymentInstructions = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getCountryCode(): ?string
    {
        return $this->countryCode;
    }

    public function getDefaultCurrency(): ?string
    {
        return $this->defaultCurrency;
    }

    public function getRetentionYears(): int
    {
        return $this->retentionYears;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?string
    {
        return $this->updatedBy;
    }

    /** @return array<string, LedgerAccount|null> */
    public function getAccountMappings(): array
    {
        return [
            'accounts_receivable' => $this->accountsReceivableAccount,
            'revenue' => $this->revenueAccount,
            'cash' => $this->cashAccount,
            'accounts_payable' => $this->accountsPayableAccount,
            'project_expense' => $this->projectExpenseAccount,
            'expense_payable' => $this->expensePayableAccount,
            'inventory' => $this->inventoryAccount,
            'cost_of_sales' => $this->costOfSalesAccount,
            'goods_received_not_invoiced' => $this->goodsReceivedNotInvoicedAccount,
            'inventory_adjustment' => $this->inventoryAdjustmentAccount,
            'purchase_price_variance' => $this->purchasePriceVarianceAccount,
            'tax_payable' => $this->taxPayableAccount,
            'retention_receivable' => $this->retentionReceivableAccount,
            'retention_payable' => $this->retentionPayableAccount,
            'advance_received' => $this->advanceReceivedAccount,
            'contract_wip' => $this->contractWipAccount,
            'payment_clearing' => $this->paymentClearingAccount,
            'payment_fees' => $this->paymentFeesAccount,
            'gift_card_liability' => $this->giftCardLiabilityAccount,
        ];
    }

    /** @param array<string, LedgerAccount|null> $mappings */
    public function setAccountMappings(array $mappings): static
    {
        $this->accountsReceivableAccount = $mappings['accounts_receivable'] ?? null;
        $this->revenueAccount = $mappings['revenue'] ?? null;
        $this->cashAccount = $mappings['cash'] ?? null;
        $this->accountsPayableAccount = $mappings['accounts_payable'] ?? null;
        $this->projectExpenseAccount = $mappings['project_expense'] ?? null;
        $this->expensePayableAccount = $mappings['expense_payable'] ?? null;
        $this->inventoryAccount = $mappings['inventory'] ?? null;
        $this->costOfSalesAccount = $mappings['cost_of_sales'] ?? null;
        $this->goodsReceivedNotInvoicedAccount = $mappings['goods_received_not_invoiced'] ?? null;
        $this->inventoryAdjustmentAccount = $mappings['inventory_adjustment'] ?? null;
        $this->purchasePriceVarianceAccount = $mappings['purchase_price_variance'] ?? null;
        $this->taxPayableAccount = $mappings['tax_payable'] ?? null;
        $this->retentionReceivableAccount = $mappings['retention_receivable'] ?? null;
        $this->retentionPayableAccount = $mappings['retention_payable'] ?? null;
        $this->advanceReceivedAccount = $mappings['advance_received'] ?? null;
        $this->contractWipAccount = $mappings['contract_wip'] ?? null;
        $this->paymentClearingAccount = $mappings['payment_clearing'] ?? null;
        $this->paymentFeesAccount = $mappings['payment_fees'] ?? null;
        $this->giftCardLiabilityAccount = $mappings['gift_card_liability'] ?? null;

        return $this;
    }

    public function setLegalProfile(?string $legalName, ?string $registrationNumber, ?string $vatNumber, ?string $legalAddress, ?string $contactEmail, ?string $paymentInstructions): static
    {
        $this->legalName = $legalName;
        $this->registrationNumber = $registrationNumber;
        $this->vatNumber = $vatNumber;
        $this->legalAddress = $legalAddress;
        $this->contactEmail = $contactEmail;
        $this->paymentInstructions = $paymentInstructions;

        return $this;
    }

    public function getLegalName(): ?string { return $this->legalName; }
    public function getRegistrationNumber(): ?string { return $this->registrationNumber; }
    public function getVatNumber(): ?string { return $this->vatNumber; }
    public function getLegalAddress(): ?string { return $this->legalAddress; }
    public function getContactEmail(): ?string { return $this->contactEmail; }
    public function getPaymentInstructions(): ?string { return $this->paymentInstructions; }

    public function getPurchaseApprovalThresholdMinor(): ?int
    {
        return $this->purchaseApprovalThresholdMinor;
    }

    public function setPurchaseApprovalThresholdMinor(?int $thresholdMinor): static
    {
        if ($thresholdMinor !== null && $thresholdMinor < 0) {
            throw new \InvalidArgumentException('The approval threshold cannot be negative.');
        }
        $this->purchaseApprovalThresholdMinor = $thresholdMinor;

        return $this;
    }

    public function update(
        ?string $countryCode,
        ?string $defaultCurrency,
        int $retentionYears,
        string $actor,
        \DateTimeImmutable $updatedAt,
    ): static {
        $this->countryCode = $countryCode;
        $this->defaultCurrency = $defaultCurrency;
        $this->retentionYears = $retentionYears;
        $this->updatedBy = $actor;
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
