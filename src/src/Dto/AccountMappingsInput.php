<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class AccountMappingsInput
{
    public function __construct(
        #[Assert\Positive]
        public ?int $accounts_receivable = null,
        #[Assert\Positive]
        public ?int $revenue = null,
        #[Assert\Positive]
        public ?int $cash = null,
        #[Assert\Positive]
        public ?int $accounts_payable = null,
        #[Assert\Positive]
        public ?int $project_expense = null,
        #[Assert\Positive]
        public ?int $expense_payable = null,
        #[Assert\Positive]
        public ?int $inventory = null,
        #[Assert\Positive]
        public ?int $cost_of_sales = null,
        #[Assert\Positive]
        public ?int $goods_received_not_invoiced = null,
        #[Assert\Positive]
        public ?int $inventory_adjustment = null,
        #[Assert\Positive]
        public ?int $purchase_price_variance = null,
        #[Assert\Positive]
        public ?int $tax_payable = null,
        #[Assert\Positive]
        public ?int $retention_receivable = null,
        #[Assert\Positive]
        public ?int $retention_payable = null,
        #[Assert\Positive]
        public ?int $advance_received = null,
        #[Assert\Positive]
        public ?int $contract_wip = null,
        #[Assert\Positive]
        public ?int $payment_clearing = null,
        #[Assert\Positive]
        public ?int $payment_fees = null,
        #[Assert\Positive]
        public ?int $gift_card_liability = null,
    ) {
    }

    /** @return array<string, int|null> */
    public function accountIds(): array
    {
        return [
            'accounts_receivable' => $this->accounts_receivable,
            'revenue' => $this->revenue,
            'cash' => $this->cash,
            'accounts_payable' => $this->accounts_payable,
            'project_expense' => $this->project_expense,
            'expense_payable' => $this->expense_payable,
            'inventory' => $this->inventory,
            'cost_of_sales' => $this->cost_of_sales,
            'goods_received_not_invoiced' => $this->goods_received_not_invoiced,
            'inventory_adjustment' => $this->inventory_adjustment,
            'purchase_price_variance' => $this->purchase_price_variance,
            'tax_payable' => $this->tax_payable,
            'retention_receivable' => $this->retention_receivable,
            'retention_payable' => $this->retention_payable,
            'advance_received' => $this->advance_received,
            'contract_wip' => $this->contract_wip,
            'payment_clearing' => $this->payment_clearing,
            'payment_fees' => $this->payment_fees,
            'gift_card_liability' => $this->gift_card_liability,
        ];
    }
}
