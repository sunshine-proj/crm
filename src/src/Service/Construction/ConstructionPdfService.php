<?php

namespace App\Service\Construction;

use App\Entity\ChangeOrder;
use App\Entity\CostCode;
use App\Entity\PaymentApplication;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Printable payment applications (with the certificate once certified) and change orders. All text is escaped and no
 * remote resources load. These are working documents for the client and the file, not tax invoices.
 */
final class ConstructionPdfService
{
    public function __construct(private readonly ConstructionMoney $money)
    {
    }

    public function application(PaymentApplication $application): string
    {
        $project = $application->getProject();
        $certified = $application->isCertified();
        $currency = $application->getCurrency();
        $rows = '';
        foreach ($application->getLines() as $line) {
            $rows .= '<tr><td>'.$this->e($line['code']).'</td><td>'.$this->e($line['description']).'</td>'
                .$this->amountCell($line['item_amount_minor']).$this->amountCell($line['previous_certified_minor'])
                .$this->amountCell($line['claimed_cumulative_minor'])
                .($certified ? $this->amountCell((int) $line['certified_cumulative_minor']) : '').'</tr>';
        }
        $state = match ($application->getStatus()) {
            'draft' => 'Draft payment application - not submitted',
            'submitted' => 'Payment application - awaiting certification',
            default => 'Payment certificate',
        };
        $summary = [
            ['Claimed to date', $application->getClaimedMinor()],
            ['Previously certified', $application->getPreviousCertifiedMinor()],
        ];
        if ($certified) {
            $summary[] = ['Certified to date', (int) $application->getCertifiedMinor()];
            $summary[] = ['Retention to date ('.$this->money->formatPercent($application->getRetentionBp()).'%)', -(int) $application->getRetentionMinor()];
            if (($application->getAdvanceRecoveredMinor() ?? 0) > 0) {
                $summary[] = ['Advance recovered to date', -(int) $application->getAdvanceRecoveredMinor()];
            }
            $summary[] = ['Less previous certificates (net)', -($application->getPreviousCertifiedMinor() - $application->getPreviousRetentionMinor() - $application->getPreviousAdvanceRecoveredMinor())];
            $summary[] = ['Due on this certificate', (int) $application->getNetDueMinor()];
        }
        $summaryRows = '';
        foreach ($summary as $index => [$label, $minor]) {
            $last = $certified && $index === array_key_last($summary);
            $summaryRows .= '<tr'.($last ? ' class="total"' : '').'><td>'.$this->e($label).'</td>'.$this->amountCell($minor).'</tr>';
        }
        $certificate = $certified
            ? '<p class="sub">Certificate '.$this->e((string) $application->getCertificateReference()).' issued by '.$this->e((string) $application->getCertifierName()).' on '.$application->getCertifiedOn()?->format('Y-m-d').'.</p>'
            : '';

        return $this->pdf('<p class="state">'.$this->e($state).'</p><h1>'.$this->e($application->getReference()).'</h1>'
            .'<p class="meta">Period to '.$application->getPeriodEnd()->format('Y-m-d').' &nbsp; Currency '.$this->e($currency).'</p>'
            .'<p><strong>Client</strong> '.$this->e((string) $project->getClient()?->getTitle()).'<br><strong>Project</strong> '.$this->e((string) $project->getTitle()).'</p>'
            .'<table><thead><tr><th>Item</th><th>Description</th><th class="amount">Item amount</th><th class="amount">Certified before</th><th class="amount">Claimed to date</th>'
            .($certified ? '<th class="amount">Certified to date</th>' : '').'</tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<table class="summary"><tbody>'.$summaryRows.'</tbody></table>'.$certificate
            .'<p class="sub">Amounts are cumulative to date unless stated. The invoice for the amount due is issued separately.</p>');
    }

    /** @param array<int, CostCode> $costCodes cost codes of the project by id */
    public function changeOrder(ChangeOrder $changeOrder, string $currency, array $costCodes): string
    {
        $project = $changeOrder->getProject();
        $lines = '';
        foreach ($changeOrder->getCostLines() as $line) {
            $code = $costCodes[$line['cost_code_id']] ?? null;
            $lines .= '<tr><td>'.$this->e($code !== null ? $code->getCode().' '.$code->getName() : '#'.$line['cost_code_id']).'</td>'.$this->amountCell($line['amount_minor']).'</tr>';
        }
        $priced = '';
        foreach ($changeOrder->getPricedLines() as $line) {
            $priced .= '<tr><td>'.$this->e($line['description']).'</td><td>'.$this->e($line['unit']).'</td><td class="amount">'.$this->e($this->money->formatQuantity($line['quantity_milli'])).'</td>'.$this->amountCell($line['rate_minor']).$this->amountCell($line['amount_minor']).'</tr>';
        }
        $decision = $changeOrder->getDecidedBy() !== null
            ? '<p class="sub">'.$this->e(ucfirst($changeOrder->getStatus())).' by '.$this->e($changeOrder->getDecidedBy()->getUserIdentifier()).' on '.$changeOrder->getDecidedAt()?->format('Y-m-d')
                .($changeOrder->getDecisionComment() !== null ? ': '.$this->e($changeOrder->getDecisionComment()) : '').'</p>'
            : '';

        return $this->pdf('<p class="state">Change order - '.$this->e(str_replace('_', ' ', $changeOrder->getStatus())).'</p><h1>'.$this->e($changeOrder->getReference()).' '.$this->e($changeOrder->getTitle()).'</h1>'
            .'<p class="meta">Raised '.$changeOrder->getCreatedAt()->format('Y-m-d').' by '.$this->e($changeOrder->getAuthor()->getUserIdentifier())
            .' &nbsp; Origin: '.$this->e($changeOrder->getOrigin() === 'client_instruction' ? 'client instruction' : 'contractor claim')
            .($changeOrder->getClientReference() !== null ? ' &nbsp; Client reference: '.$this->e($changeOrder->getClientReference()) : '').'</p>'
            .'<p><strong>Client</strong> '.$this->e((string) $project->getClient()?->getTitle()).'<br><strong>Project</strong> '.$this->e((string) $project->getTitle()).'</p>'
            .($changeOrder->getDescription() !== '' ? '<p>'.nl2br($this->e($changeOrder->getDescription())).'</p>' : '')
            .($priced !== '' ? '<h2>Priced items</h2><table><thead><tr><th>Description</th><th>Unit</th><th class="amount">Quantity</th><th class="amount">Rate</th><th class="amount">Amount</th></tr></thead><tbody>'.$priced.'</tbody></table>' : '')
            .'<table class="summary"><tbody><tr class="total"><td>Change to the contract price ('.$this->e($currency).')</td>'.$this->amountCell($changeOrder->getRevenueMinor()).'</tr>'
            .'<tr><td>Change to the completion date</td><td class="amount">'.sprintf('%+d days', $changeOrder->getTimeImpactDays()).'</td></tr></tbody></table>'
            .($lines !== '' ? '<h2>Internal budget adjustments</h2><table><thead><tr><th>Cost code</th><th class="amount">Amount</th></tr></thead><tbody>'.$lines.'</tbody></table>' : '')
            .$decision
            .'<p class="signature">Agreed for the client: ______________________ &nbsp; Date: ____________</p>');
    }

    private function amountCell(int $minor): string
    {
        return '<td class="amount">'.$this->e($this->money->format($minor)).'</td>';
    }

    private function pdf(string $body): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml('<!doctype html><html><head><meta charset="utf-8"><style>
            body{font-family:DejaVu Sans,sans-serif;color:#202b29;font-size:11px}h1{color:#176b63;font-size:22px;margin:0 0 6px}h2{font-size:14px;margin:22px 0 6px}.meta{color:#68756f;margin-bottom:18px}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{padding:7px;border-bottom:1px solid #dce0d8;text-align:left}th{background:#edf1eb;color:#53645e}.amount{text-align:right}.summary{width:60%;margin-left:40%}.total td{font-weight:bold;font-size:13px}.sub{color:#53645e;margin-top:14px}.state{color:#b26a3e;font-weight:bold;text-transform:uppercase}.signature{margin-top:48px}
            </style></head><body>'.$body.'</body></html>', 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
