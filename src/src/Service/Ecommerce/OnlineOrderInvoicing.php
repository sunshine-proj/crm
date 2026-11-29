<?php

namespace App\Service\Ecommerce;

use App\Entity\Invoice;
use App\Entity\OnlineOrder;
use App\Repository\InvoiceRepository;
use App\Service\DocumentNumbering;
use App\Service\InvoiceMoney;
use App\Service\InvoiceTaxService;
use App\Service\Module\ModuleGate;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The draft invoice of an online order, built from the totals fixed at import (goods net of discount, the shipping
 * charge, the tax code and rate, and the tax already rounded), so the invoice always shows what the customer was
 * charged and is never recalculated. Orders imported before totals existed fall back to the sales order lines and the
 * invoice tax rules. Consumers are named on the invoice; business accounts bill their client.
 */
final class OnlineOrderInvoicing
{
    public const ON_PAYMENT = 1;
    public const ON_SHIPMENT = 2;

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceTaxService $tax,
        private readonly DocumentNumbering $numbering,
        private readonly InvoiceMoney $money,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function existing(OnlineOrder $order): ?Invoice
    {
        return $this->invoices->findOneBy(['salesOrder' => $order->getSalesOrder()]);
    }

    /** Creates the invoice when the module's auto_invoice setting names this moment; returns it, or null. */
    public function automatically(OnlineOrder $order, int $moment, string $actor, OnlineOrderService $orders): ?Invoice
    {
        $wanted = (int) $this->modules->setting('ecommerce', 'auto_invoice');
        // A gift card order never ships, so it is invoiced on payment whenever invoices are made automatically.
        $now = $wanted === $moment || ($wanted !== 0 && $moment === self::ON_PAYMENT && $order->isGiftCardSale());
        if (!$this->modules->isEnabled('ecommerce') || !$this->modules->isEnabled('invoices') || !$now || $order->isCancelled() || $this->existing($order) !== null) {
            return null;
        }
        $invoice = $this->create($order, new \DateTimeImmutable('today'), null);
        $orders->event($order, 'invoiced', sprintf('Draft invoice %s created %s.', $invoice->getInvoiceNumber(), $moment === self::ON_PAYMENT ? 'on payment' : 'once everything shipped'), $actor);

        return $invoice;
    }

    /** The order's draft invoice; an existing one is returned unchanged. Must run inside a transaction. */
    public function create(OnlineOrder $order, \DateTimeImmutable $invoiceDate, ?\DateTimeImmutable $dueDate): Invoice
    {
        $existing = $this->existing($order);
        if ($existing !== null) {
            return $existing;
        }
        if ($order->isCancelled()) {
            throw new EcommerceRefused('A cancelled order is not invoiced.');
        }
        $salesOrder = $order->getSalesOrder();
        $customer = $order->getCustomer();
        $billTo = $customer?->isBusiness() ? (string) $salesOrder->getClient()->getTitle() : ($order->getBillingAddressData()?->name ?? $order->getCustomerName());
        $title = sprintf('Online order %s (%s)', $order->getExternalOrderId(), $order->getChannel()->getName());
        $totals = $order->getTotals();
        $invoice = new Invoice();
        if ($totals === null) {
            $items = array_map(fn (array $line): array => ['task_id' => null, 'description' => $line['description'], 'amount' => $this->money->formatMinor($line['line_total_minor'])], $salesOrder->getItems());
            $invoice->setDetails($salesOrder->getClient(), null, null, $billTo, $title, null, $invoiceDate, $dueDate, $salesOrder->getCurrency(), $items, $salesOrder->getTotalMinor());
            EcommerceRefused::guard(fn () => $this->tax->applyTo($invoice));
        } else {
            $taxed = $totals['tax_code'] !== null;
            $items = [];
            foreach ($salesOrder->getItems() as $index => $line) {
                $snapshot = $totals['lines'][$index];
                $description = sprintf('%d × %s %s', $line['quantity'], $line['sku'], $line['description']).($order->isGiftCardSale() ? ' (gift card, outside the scope of VAT)' : '').($snapshot['discount_minor'] > 0 ? sprintf(' (discount %s)', $this->money->formatMinor($snapshot['discount_minor'])) : '');
                $items[] = ['task_id' => null, 'description' => mb_substr($description, 0, 255), 'amount' => $this->money->formatMinor($snapshot['net_minor'])] + ($taxed ? ['tax_code' => $totals['tax_code'], 'tax_rate_bp' => $totals['rate_bp'], 'tax_minor' => $snapshot['tax_minor']] : []);
            }
            if ($totals['shipping']['charged_minor'] > 0) {
                $items[] = ['task_id' => null, 'description' => 'Shipping', 'amount' => $this->money->formatMinor($totals['shipping']['net_minor'])] + ($taxed ? ['tax_code' => $totals['tax_code'], 'tax_rate_bp' => $totals['rate_bp'], 'tax_minor' => $totals['shipping']['tax_minor']] : []);
            }
            $invoice->setDetails($salesOrder->getClient(), null, null, $billTo, $title, null, $invoiceDate, $dueDate, $salesOrder->getCurrency(), $items, $totals['net_minor']);
            $breakdown = $taxed ? [['code' => $totals['tax_code'], 'rate_bp' => $totals['rate_bp'], 'net_minor' => $totals['net_minor'], 'tax_minor' => $totals['tax_minor']]] : [];
            $invoice->applyTaxation($items, $totals['net_minor'], $totals['tax_minor'], $breakdown, $taxed ? $totals['rounding'] : null);
        }
        $invoice->setSalesOrder($salesOrder);
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
        $invoice->setInvoiceNumber($this->numbering->provisional('INV', $invoiceDate, (int) $invoice->getId()));
        if ($salesOrder->getStatus() === 'shipped') {
            $salesOrder->setStatus('invoiced');
        }
        $this->entityManager->flush();

        return $invoice;
    }
}
