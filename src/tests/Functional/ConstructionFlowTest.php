<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Construction core: contract and cost codes, change orders and the cost report (cost-to-cost revenue), progress
 * billing with retention and certificate invoices, subcontracts and claims, and the site diary, with their roles.
 */
final class ConstructionFlowTest extends ApiTestCase
{
    private const LEDGER = [
        'accounts_receivable' => ['1100', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'],
        'project_expense' => ['5000', 'expense'], 'expense_payable' => ['2100', 'liability'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        foreach (['qs' => ['ROLE_QUANTITY_SURVEYOR'], 'qs2' => ['ROLE_QUANTITY_SURVEYOR'], 'site' => ['ROLE_SITE_MANAGER']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@example.test')->setPasswordHash('x')->setRoles($roles);
            $entityManager->persist($user);
            $this->users[$name] = $user;
        }
        $entityManager->flush();
    }

    private function enable(string ...$modules): void
    {
        foreach ($modules as $module) {
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/'.$module, '{"enabled":true}'), $this->lastBody);
        }
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $expected === 204 ? [] : $this->json();
    }

    /** A client project managed by "manager" with a contract (EUR, 5% retention); returns the project id. */
    private function contractProject(): int
    {
        $project = $this->createClientAndProject(['manager_id' => $this->users['manager']->getId()])['project'];
        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR', 'retention_percent' => '5']);

        return $project;
    }

    private function item(int $project, string $code, string $amount, ?int $costCode = null): int
    {
        return $this->call('qs', 'POST', "/api/construction/projects/$project/contract/items", ['code' => $code, 'description' => $code.' works', 'amount' => $amount, 'cost_code_id' => $costCode], 201)['id'];
    }

    private function costCode(int $project, string $code, string $budget): int
    {
        return $this->call('qs', 'POST', "/api/construction/projects/$project/cost-codes", ['code' => $code, 'name' => 'Code '.$code, 'budget' => $budget], 201)['id'];
    }

    public function test_module_roles_and_contract_rules(): void
    {
        $project = $this->createClientAndProject()['project'];
        $uri = "/api/construction/projects/$project/contract";
        self::assertSame(404, $this->callAs('qs', 'GET', $uri), 'the module is off until an administrator enables it');
        $this->enable('construction');

        self::assertSame(403, $this->callAs('user', 'GET', $uri));
        self::assertSame(403, $this->callAs('finance', 'PUT', $uri, '{"currency":"EUR"}'), 'finance does not inherit the quantity surveyor role');
        self::assertSame(404, $this->callAs('qs', 'GET', $uri), 'no contract yet');
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/construction/projects/999/contract'));
        self::assertInvalid($this->callAs('qs', 'PUT', $uri, '{"currency":"SEK"}'));
        self::assertInvalid($this->callAs('qs', 'PUT', $uri, '{"currency":"EUR","retention_percent":"25"}'));
        self::assertInvalid($this->callAs('qs', 'PUT', $uri, '{"currency":"EUR","defects_liability_end_date":"2027-01-01"}'));

        $contract = $this->call('qs', 'PUT', $uri, ['currency' => 'EUR', 'tax_code' => 'rc', 'client_reference' => 'PO-1']);
        self::assertSame(['EUR', '5.00', 'RC', '0.00', false], [$contract['currency'], $contract['retention_percent'], $contract['tax_code'], $contract['contract_value'], $contract['billing_started']], 'retention defaults to the module setting');
        $this->call('admin', 'GET', $uri);

        $code = $this->costCode($project, '01', '1000.00');
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/cost-codes", '{"code":"01","name":"Again","budget":"1.00"}'));
        self::assertSame(409, $this->callAs('qs', 'PUT', $uri, '{"currency":"USD"}'), 'currency is fixed once cost codes exist');
        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/projects/$project/contract/items", '{"code":"CO-001","description":"x","amount":"1.00"}'));
        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/projects/$project/contract/items", '{"code":"A","description":"x","amount":"-1.00"}'));
        $item = $this->item($project, 'A1', '1500.00', $code);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/contract/items", '{"code":"A1","description":"x","amount":"1.00"}'));
        $this->call('qs', 'PUT', "/api/construction/contract-items/$item", ['code' => 'A1', 'description' => 'Renamed', 'amount' => '2000.00', 'cost_code_id' => $code]);
        self::assertSame('2000.00', $this->call('qs', 'GET', $uri)['contract_value']);
        self::assertSame(409, $this->callAs('qs', 'DELETE', "/api/construction/cost-codes/$code"), 'used by a contract item');
        $this->call('qs', 'DELETE', "/api/construction/contract-items/$item", [], 204);
        $this->call('qs', 'DELETE', "/api/construction/cost-codes/$code", [], 204);
        self::assertSame(404, $this->callAs('qs', 'PUT', '/api/construction/cost-codes/999', '{"name":"x"}'));

    }

    public function test_change_orders_allocations_and_cost_report(): void
    {
        $this->enable('construction');
        $this->openLedger(self::LEDGER);
        $project = $this->contractProject();
        $ground = $this->costCode($project, '01', '40000.00');
        $frame = $this->costCode($project, '02', '60000.00');
        $this->item($project, 'A1', '50000.00', $ground);
        $this->item($project, 'A2', '70000.00', $frame);

        // Labor: 120 minutes at 40.00 on a task charged to 01. Expenses: 25.00 on 02 and 10.00 unallocated.
        $this->call('admin', 'PUT', '/api/operations/users/'.$this->users['user']->getId().'/cost-rate', ['hourly_rate' => '40.00', 'currency' => 'EUR']);
        $task = $this->call('user', 'POST', '/api/tasks', ['title' => 'Excavate', 'description' => 'd', 'project_id' => $project, 'start_datetime' => '2026-03-02T09:00:00+00:00', 'end_datetime' => '2026-03-03T17:00:00+00:00'], 201)['id'];
        self::assertSame(403, $this->callAs('user', 'PUT', "/api/construction/tasks/$task/cost-code", json_encode(['cost_code_id' => $ground])));
        $this->call('qs', 'PUT', "/api/construction/tasks/$task/cost-code", ['cost_code_id' => $ground]);
        $entry = $this->call('user', 'POST', '/api/operations/time-entries', ['project_id' => $project, 'task_id' => $task, 'work_date' => '2026-03-02', 'duration_minutes' => 120, 'description' => 'Dig', 'billable' => false], 201)['id'];
        $this->call('manager', 'POST', "/api/operations/time-entries/$entry/decision", ['decision' => 'approved']);
        $expenses = [];
        foreach (['25.00', '10.00'] as $amount) {
            $expenses[] = $id = $this->call('user', 'POST', '/api/operations/expenses', ['project_id' => $project, 'description' => 'Hire', 'amount' => $amount, 'currency' => 'EUR', 'expense_date' => '2026-03-03'], 201)['id'];
            $this->call('manager', 'POST', "/api/operations/expenses/$id/decision", ['decision' => 'approved']);
        }
        $this->call('qs', 'PUT', "/api/construction/expenses/{$expenses[0]}/cost-code", ['cost_code_id' => $frame]);
        self::assertInvalid($this->callAs('qs', 'PUT', "/api/construction/expenses/{$expenses[1]}/cost-code", json_encode(['cost_code_id' => 999])));
        $allocations = $this->call('qs', 'GET', "/api/construction/projects/$project/allocations");
        self::assertSame([$ground], array_column($allocations['tasks'], 'cost_code_id'));
        self::assertSame([null, $frame], array_column($allocations['expenses'], 'cost_code_id'), 'newest first');

        // Change orders: four eyes, approval adds a contract item and a budget adjustment.
        $created = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Extra basement', 'revenue' => '5000.00', 'cost_lines' => [['cost_code_id' => $frame, 'amount' => '4000.00']], 'time_impact_days' => 5], 201);
        self::assertSame(['CO-001', 'draft', '4000.00'], [$created['reference'], $created['status'], $created['cost_total']]);
        $co = $created['id'];
        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/projects/$project/change-orders", json_encode(['title' => 'Nothing'])));
        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/projects/$project/change-orders", json_encode(['title' => 'Twice', 'cost_lines' => [['cost_code_id' => $frame, 'amount' => '1.00'], ['cost_code_id' => $frame, 'amount' => '2.00']]])));
        self::assertSame(409, $this->callAs('qs2', 'POST', "/api/construction/change-orders/$co/decision", '{"decision":"approved"}'), 'a draft cannot be decided');
        $this->call('qs', 'PUT', "/api/construction/change-orders/$co", ['title' => 'Extra basement', 'revenue' => '5000.00', 'cost_lines' => [['cost_code_id' => $frame, 'amount' => '4000.00']], 'time_impact_days' => 6]);
        $this->call('qs', 'POST', "/api/construction/change-orders/$co/submit");
        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/construction/change-orders/$co", json_encode(['title' => 'Late edit', 'revenue' => '1.00'])));
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/change-orders/$co/decision", '{"decision":"approved"}'), 'the author cannot decide');
        self::assertInvalid($this->callAs('qs2', 'POST', "/api/construction/change-orders/$co/decision", '{"decision":"rejected"}'), 'a rejection needs a reason');
        $approved = $this->call('qs2', 'POST', "/api/construction/change-orders/$co/decision", ['decision' => 'approved', 'comment' => 'Agreed on site']);
        self::assertSame(['approved', 'qs2@example.test', 6], [$approved['status'], $approved['decided_by'], $approved['time_impact_days']]);
        $contract = $this->call('qs', 'GET', "/api/construction/projects/$project/contract");
        self::assertSame(['120000.00', '5000.00', '125000.00'], [$contract['original_value'], $contract['approved_variations'], $contract['contract_value']]);
        self::assertSame(['CO-001', true], [$contract['items'][2]['code'], $contract['items'][2]['is_variation']]);
        self::assertSame(409, $this->callAs('qs', 'PUT', '/api/construction/contract-items/'.$contract['items'][2]['id'], '{"code":"X","description":"x","amount":"1.00"}'));

        $pending = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Omit paving', 'origin' => 'client_instruction', 'revenue' => '-1000.00', 'cost_lines' => [['cost_code_id' => $ground, 'amount' => '-500.00']]], 201)['id'];
        $this->call('qs', 'POST', "/api/construction/change-orders/$pending/submit");
        $withdrawn = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Maybe', 'time_impact_days' => 2], 201)['id'];
        self::assertSame('withdrawn', $this->call('qs', 'POST', "/api/construction/change-orders/$withdrawn/withdraw")['status']);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/change-orders/$withdrawn/withdraw"));
        self::assertCount(1, $this->call('qs', 'GET', "/api/construction/projects/$project/change-orders?status=submitted"));
        self::assertInvalid($this->callAs('qs', 'GET', "/api/construction/projects/$project/change-orders?status=lost"));
        self::assertSame(404, $this->callAs('qs', 'POST', '/api/construction/change-orders/999/submit'));

        $this->call('qs', 'PUT', "/api/construction/cost-codes/$ground/forecast", ['forecast_to_complete' => '30000.00']);
        self::assertSame('qs@example.test', $this->call('qs', 'GET', "/api/construction/projects/$project/cost-codes")[0]['forecast_updated_by']);

        $report = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report");
        [$groundRow, $frameRow, $unallocated] = $report['rows'];
        self::assertSame(['40000.00', '80.00', '30000.00', false, '30080.00', '9920.00'], [$groundRow['budget'], $groundRow['actual_labor'], $groundRow['forecast_to_complete'], $groundRow['forecast_is_default'], $groundRow['forecast_at_completion'], $groundRow['variance']]);
        self::assertSame(['60000.00', '4000.00', '64000.00', '25.00', '63975.00', true, '64000.00'], [$frameRow['budget_original'], $frameRow['budget_changes'], $frameRow['budget'], $frameRow['actual_expenses'], $frameRow['forecast_to_complete'], $frameRow['forecast_is_default'], $frameRow['forecast_at_completion']]);
        self::assertSame([null, '10.00', '-10.00', true], [$unallocated['cost_code_id'], $unallocated['actual'], $unallocated['variance'], $unallocated['over_budget']]);
        self::assertSame(['104000.00', '115.00', '94090.00'], [$report['totals']['budget'], $report['totals']['actual'], $report['totals']['forecast_at_completion']]);
        $revenue = $report['revenue'];
        // 115.00 / 94090.00 = 0.12% complete; 0.12% of 125000.00 = 150.00 earned; nothing certified yet.
        self::assertSame(['125000.00', '-1000.00', '0.12', '150.00', '-150.00', '30910.00', false], [$revenue['contract_value'], $revenue['pending_variations'], $revenue['percent_complete'], $revenue['earned_revenue'], $revenue['over_under_billing'], $revenue['forecast_margin'], $revenue['margin_warning']]);

        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/construction', '{"settings":{"margin_warning_percent":30}}'), $this->lastBody);
        self::assertTrue($this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['revenue']['margin_warning'], '24.7% forecast margin is below 30%');

        // An approved omission lowers the contract value and the budget.
        $this->call('qs2', 'POST', "/api/construction/change-orders/$pending/decision", ['decision' => 'approved']);
        $report = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report");
        self::assertSame(['124000.00', '4000.00', '0.00', '-500.00'], [$report['revenue']['contract_value'], $report['revenue']['approved_variations'], $report['revenue']['pending_variations'], $report['rows'][0]['budget_changes']]);
        self::assertSame('-1000.00', $this->call('qs', 'GET', "/api/construction/projects/$project/contract")['items'][3]['amount']);

        // Moving the task to another project clears its cost code, so time is never charged across projects.
        $other = $this->createClientAndProject()['project'];
        $this->call('user', 'PUT', "/api/tasks/$task", ['project_id' => $other]);
        self::assertSame([], $this->call('qs', 'GET', "/api/construction/projects/$project/allocations")['tasks']);
        self::assertSame([null], array_column($this->call('qs', 'GET', "/api/construction/projects/$other/allocations")['tasks'], 'cost_code_id'));
        self::assertSame('80.00', $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['rows'][2]['actual_labor'], 'its earlier time is now unallocated');
        self::assertSame(409, $this->callAs('user', 'DELETE', "/api/projects/$project"), 'construction records block deleting the project');
    }

    public function test_progress_billing_certificates_invoices_and_retention(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $a1 = $this->item($project, 'A1', '50000.00');
        $a2 = $this->item($project, 'A2', '70000.00');
        $code = $this->costCode($project, '01', '1000.00');
        $base = "/api/construction/projects/$project/payment-applications";

        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['period_end' => '2026-03-31', 'lines' => [['item_id' => $a1, 'claimed_cumulative' => '60000.00']]])), 'a claim cannot exceed the item');
        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['period_end' => '2026-03-31', 'lines' => [['item_id' => 999, 'claimed_cumulative' => '1.00']]])));
        $draft = $this->call('qs', 'POST', $base, ['period_end' => '2026-03-31', 'lines' => [['item_id' => $a1, 'claimed_cumulative' => '20000.00']]], 201);
        self::assertSame(['PA-001', 'draft', '20000.00', '0.00'], [$draft['reference'], $draft['status'], $draft['claimed_to_date'], $draft['lines'][1]['claimed_cumulative']]);
        $pa1 = $draft['id'];
        self::assertSame(409, $this->callAs('qs', 'POST', $base, json_encode(['period_end' => '2026-04-30'])), 'one application at a time');
        $this->call('qs', 'PUT', "/api/construction/payment-applications/$pa1", ['period_end' => '2026-03-31', 'lines' => [['item_id' => $a1, 'claimed_cumulative' => '20000.00'], ['item_id' => $a2, 'claimed_cumulative' => '10000.00']]]);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/payment-applications/$pa1/certify", '{"certificate_reference":"x","certifier_name":"y","certified_on":"2026-04-01"}'), 'certify needs a submitted application');
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/submit");
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/return");
        self::assertSame('submitted', $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/submit")['status']);
        self::assertSame(409, $this->callAs('qs', 'DELETE', "/api/construction/payment-applications/$pa1"));

        // Billing has started: the baseline is locked.
        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/construction/contract-items/$a1", '{"code":"A1","description":"x","amount":"1.00"}'));
        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/construction/cost-codes/$code", '{"budget":"2000.00"}'));
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/cost-codes", '{"code":"02","name":"New","budget":"5.00"}'));
        $this->costCode($project, '02', '0.00');
        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/construction/projects/$project/contract", '{"currency":"EUR","retention_percent":"10"}'));

        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/payment-applications/$pa1/certify", json_encode(['certificate_reference' => 'IPC-1', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-04-05', 'lines' => [['item_id' => $a2, 'certified_cumulative' => '80000.00']]])));
        $certified = $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/certify", ['certificate_reference' => 'IPC-1', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-04-05', 'lines' => [['item_id' => $a2, 'certified_cumulative' => '8000.00']]]);
        self::assertSame(['certified', '28000.00', '1400.00', '26600.00', true], [$certified['status'], $certified['certified_to_date'], $certified['retention_to_date'], $certified['net_due'], $certified['can_invoice']]);
        self::assertSame(409, $this->callAs('qs', 'POST', $base, json_encode(['period_end' => '2026-04-30'])), 'the certificate must be invoiced first');

        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/payment-applications/$pa1/invoice", '{"invoice_date":"2026-04-06","due_date":"2026-04-01"}'));
        $invoiced = $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/invoice", ['invoice_date' => '2026-04-06', 'due_date' => '2026-05-06'], 201);
        self::assertSame(['invoiced', false], [$invoiced['status'], $invoiced['can_invoice']]);
        $invoiceId = $invoiced['invoice_id'];
        $invoice = $this->call('user', 'GET', "/api/invoices/$invoiceId");
        self::assertSame(['26600.00', 'EUR', 'draft'], [$invoice['total'], $invoice['currency'], $invoice['status']]);
        self::assertStringStartsWith('PA-001 to 2026-03-31: certified to date 28000.00, less retention 1400.00', $invoice['items'][0]['description']);
        self::assertSame(409, $this->callAs('user', 'PUT', "/api/invoices/$invoiceId", json_encode(['project_id' => $project, 'invoice_date' => '2026-04-06', 'currency' => 'EUR', 'items' => [['description' => 'Changed', 'amount' => '1.00']]])), 'certificate invoices cannot be edited');
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/payment-applications/$pa1/invoice", '{"invoice_date":"2026-04-06"}'));
        self::assertSame(204, $this->callAs('user', 'DELETE', "/api/invoices/$invoiceId"));
        self::assertSame(['certified', true, null], [$this->call('qs', 'GET', "/api/construction/payment-applications/$pa1")['status'], $this->json()['can_invoice'], $this->json()['invoice_id']]);
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/invoice", ['invoice_date' => '2026-04-06'], 201);

        // Second certificate: cumulative, so it adds (80000 - 4000) - (28000 - 1400) = 49400.00.
        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['period_end' => '2026-03-31'])), 'the period must move forward');
        $pa2 = $this->call('qs', 'POST', $base, ['period_end' => '2026-04-30', 'lines' => [['item_id' => $a1, 'claimed_cumulative' => '50000.00'], ['item_id' => $a2, 'claimed_cumulative' => '30000.00']]], 201);
        self::assertSame(['PA-002', '28000.00', '8000.00', '22000.00'], [$pa2['reference'], $pa2['previous_certified'], $pa2['lines'][1]['previous_certified'], $pa2['lines'][1]['claimed_this_period']]);
        $this->call('qs', 'POST', '/api/construction/payment-applications/'.$pa2['id'].'/submit');
        $second = $this->call('qs', 'POST', '/api/construction/payment-applications/'.$pa2['id'].'/certify', ['certificate_reference' => 'IPC-2', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-05-05']);
        self::assertSame(['80000.00', '4000.00', '49400.00'], [$second['certified_to_date'], $second['retention_to_date'], $second['net_due']]);
        $this->call('qs', 'POST', '/api/construction/payment-applications/'.$pa2['id'].'/invoice', ['invoice_date' => '2026-05-06'], 201);
        self::assertCount(2, $this->call('qs', 'GET', $base));
        self::assertSame('80000.00', $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['revenue']['certified_to_date']);

        // Retention: held until practical completion, released in parts as its own draft invoice.
        $retention = $this->call('qs', 'GET', "/api/construction/projects/$project/retention");
        self::assertSame(['4000.00', '0.00', '4000.00', false], [$retention['withheld_to_date'], $retention['released'], $retention['held'], $retention['can_release']]);
        $release = "/api/construction/projects/$project/retention/releases";
        self::assertSame(409, $this->callAs('qs', 'POST', $release, '{"amount":"100.00","reason":"Early","invoice_date":"2026-06-01"}'), 'not before practical completion');
        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR', 'retention_percent' => '5', 'practical_completion_date' => '2026-05-15', 'defects_liability_end_date' => '2027-05-15']);
        self::assertSame(409, $this->callAs('qs', 'POST', $release, '{"amount":"5000.00","reason":"Too much","invoice_date":"2026-06-01"}'));
        $released = $this->call('qs', 'POST', $release, ['amount' => '2000.00', 'reason' => 'Practical completion', 'invoice_date' => '2026-06-01'], 201);
        self::assertSame(['2000.00', 'draft'], [$released['amount'], $released['invoice_status']]);
        self::assertSame('2000.00', $this->call('user', 'GET', '/api/invoices/'.$released['invoice_id'])['total']);
        self::assertSame('2000.00', $this->call('qs', 'GET', "/api/construction/projects/$project/retention")['held']);
        self::assertSame(204, $this->callAs('user', 'DELETE', '/api/invoices/'.$released['invoice_id']));
        self::assertSame(['4000.00', []], [$this->call('qs', 'GET', "/api/construction/projects/$project/retention")['held'], $this->json()['releases']]);
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/construction/payment-applications/999'));
    }

    public function test_subcontracts_claims_verification_and_committed_cost(): void
    {
        $this->enable('construction');
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/subcontracts?project_id=1'), 'subcontracting is its own module');
        $this->enable('subcontracting');
        $project = $this->contractProject();
        $code = $this->costCode($project, '01', '40000.00');
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUB', 'name' => 'Concrete Co'], 201)['id'];

        self::assertSame(403, $this->callAs('user', 'GET', "/api/subcontracts?project_id=$project"));
        self::assertInvalid($this->callAs('qs', 'GET', '/api/subcontracts'));
        self::assertInvalid($this->callAs('qs', 'POST', '/api/subcontracts', json_encode(['project_id' => $project, 'supplier_id' => 999, 'cost_code_id' => $code, 'title' => 'x', 'value' => '1.00'])));
        $agreement = $this->call('qs', 'POST', '/api/subcontracts', ['project_id' => $project, 'supplier_id' => $supplier, 'cost_code_id' => $code, 'title' => 'Concrete works', 'scope' => 'Slabs', 'value' => '30000.00', 'retention_percent' => '5'], 201);
        self::assertSame(['insurance'], $agreement['required_documents'], 'insurance is required by default');
        $this->call('qs', 'POST', "/api/subcontracts/suppliers/$supplier/documents", ['kind' => 'insurance', 'reference' => 'POL-1', 'valid_until' => '2099-12-31'], 201);
        self::assertSame(['SC-001', 'Concrete Co', '30000.00', '0.00'], [$agreement['reference'], $agreement['supplier_name'], $agreement['remaining'], $agreement['approved_to_date']]);
        $id = $agreement['id'];

        $claim = $this->call('qs', 'POST', "/api/subcontracts/$id/claims", ['period_end' => '2026-03-31', 'claimed_cumulative' => '12000.00', 'supplier_reference' => 'INV-77'], 201);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/subcontracts/$id/claims", '{"period_end":"2026-04-30","claimed_cumulative":"13000.00"}'), 'one open claim at a time');
        self::assertCount(1, $this->call('site', 'GET', '/api/subcontracts/claims/verification-queue'));
        self::assertCount(1, $this->call('manager', 'GET', '/api/subcontracts/claims/verification-queue'), 'the project manager verifies on their project');
        self::assertCount(0, $this->call('user', 'GET', '/api/subcontracts/claims/verification-queue'));

        $claimUri = '/api/subcontracts/claims/'.$claim['id'];
        self::assertSame(403, $this->callAs('qs', 'POST', $claimUri.'/verify', '{}'), 'quantity surveyors do not verify on site');
        self::assertSame(409, $this->callAs('qs', 'POST', $claimUri.'/approve', '{}'), 'approval needs verification');
        self::assertInvalid($this->callAs('site', 'POST', $claimUri.'/verify', '{"amount":"13000.00"}'), 'cannot verify more than claimed');
        self::assertSame('11000.00', $this->call('site', 'POST', $claimUri.'/verify', ['amount' => '11000.00', 'comment' => 'Slab 3 not finished'])['verified_to_date']);
        self::assertSame(403, $this->callAs('site', 'POST', $claimUri.'/approve', '{}'));
        self::assertInvalid($this->callAs('qs', 'POST', $claimUri.'/approve', '{"amount":"11500.00"}'));
        $approved = $this->call('qs', 'POST', $claimUri.'/approve');
        self::assertSame(['approved', '11000.00', '550.00', '10450.00'], [$approved['status'], $approved['approved_to_date'], $approved['retention_to_date'], $approved['net_payable']]);

        // Second claim, verified and approved by different people; an administrator cannot do both.
        self::assertInvalid($this->callAs('qs', 'POST', "/api/subcontracts/$id/claims", '{"period_end":"2026-04-30","claimed_cumulative":"31000.00"}'), 'above the subcontract value');
        self::assertInvalid($this->callAs('qs', 'POST', "/api/subcontracts/$id/claims", '{"period_end":"2026-04-30","claimed_cumulative":"10000.00"}'), 'below what was approved');
        $second = $this->call('qs', 'POST', "/api/subcontracts/$id/claims", ['period_end' => '2026-04-30', 'claimed_cumulative' => '25000.00'], 201)['id'];
        $this->call('admin', 'POST', "/api/subcontracts/claims/$second/verify");
        self::assertSame(409, $this->callAs('admin', 'POST', "/api/subcontracts/claims/$second/approve", '{}'));
        $approved = $this->call('qs', 'POST', "/api/subcontracts/claims/$second/approve", ['amount' => '24000.00']);
        self::assertSame(['24000.00', '1200.00', '12350.00'], [$approved['approved_to_date'], $approved['retention_to_date'], $approved['net_payable']]);

        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/subcontracts/$id", '{"value":"20000.00"}'), 'not below what was approved');
        self::assertSame('35000.00', $this->call('qs', 'PUT', "/api/subcontracts/$id", ['value' => '35000.00'])['value']);
        $row = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['rows'][0];
        self::assertSame(['35000.00', '24000.00', '11000.00', '5000.00', '40000.00'], [$row['committed'], $row['actual_subcontract'], $row['committed_remaining'], $row['forecast_to_complete'], $row['forecast_at_completion']]);

        $third = $this->call('qs', 'POST', "/api/subcontracts/$id/claims", ['period_end' => '2026-05-31', 'claimed_cumulative' => '26000.00'], 201)['id'];
        self::assertSame(409, $this->callAs('qs', 'PUT', "/api/subcontracts/$id", '{"status":"closed"}'), 'decide the open claim first');
        self::assertSame(403, $this->callAs('user', 'POST', "/api/subcontracts/claims/$third/reject", '{"comment":"No"}'));
        self::assertInvalid($this->callAs('site', 'POST', "/api/subcontracts/claims/$third/reject", '{}'));
        self::assertSame('rejected', $this->call('site', 'POST', "/api/subcontracts/claims/$third/reject", ['comment' => 'Duplicate'])['status']);
        $closed = $this->call('qs', 'PUT', "/api/subcontracts/$id", ['status' => 'closed']);
        self::assertSame(['closed', '0.00', 3], [$closed['status'], $closed['remaining'], count($closed['claims'])]);
        $row = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['rows'][0];
        self::assertSame(['24000.00', '0.00', '16000.00'], [$row['committed'], $row['committed_remaining'], $row['forecast_to_complete']], 'closing releases the uncommitted rest');
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/subcontracts/$id/claims", '{"period_end":"2026-06-30","claimed_cumulative":"24000.00"}'));
        self::assertSame(409, $this->callAs('qs', 'DELETE', "/api/construction/cost-codes/$code"));
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/subcontracts/999'));
    }

    public function test_site_diary_is_written_by_site_managers_and_the_project_manager(): void
    {
        $this->enable('construction');
        $project = $this->createClientAndProject(['manager_id' => $this->users['manager']->getId()])['project'];
        $uri = "/api/construction/projects/$project/site-diary";
        $entry = ['entry_date' => '2026-11-02', 'weather' => 'Dry, 8°C', 'workforce' => [['trade' => 'Concrete', 'company' => 'Concrete Co', 'headcount' => 6], ['trade' => 'Steel fixers', 'headcount' => 3]], 'work_done' => 'Poured slab 2', 'delays' => ''];

        self::assertSame(403, $this->callAs('user', 'POST', $uri, json_encode($entry)));
        self::assertFalse($this->call('user', 'GET', $uri)['can_write']);
        self::assertInvalid($this->callAs('site', 'POST', $uri, json_encode(['entry_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')])), 'not in advance');
        self::assertInvalid($this->callAs('site', 'POST', $uri, json_encode(['entry_date' => '2026-11-01', 'workforce' => [['trade' => 'Concrete', 'headcount' => 0]]])));
        self::assertInvalid($this->callAs('site', 'POST', $uri, json_encode(['entry_date' => '2026-02-30'])));
        $created = $this->call('site', 'POST', $uri, $entry, 201);
        self::assertSame([9, 'Poured slab 2', '', true], [$created['headcount'], $created['work_done'], $created['delays'], $created['can_edit']]);
        self::assertSame(409, $this->callAs('site', 'POST', $uri, json_encode($entry)), 'one entry per day');

        $id = $created['id'];
        $this->call('manager', 'PUT', "/api/construction/site-diary/$id", ['entry_date' => '2026-11-02', 'weather' => 'Rain from 14:00', 'delays' => 'Pump arrived 2 h late']);
        self::assertSame(403, $this->callAs('user', 'POST', "/api/construction/site-diary/$id/sign-off"));
        $signed = $this->call('site', 'POST', "/api/construction/site-diary/$id/sign-off");
        self::assertSame(['site@example.test', false, 'Pump arrived 2 h late', 0], [$signed['signed_off_by'], $signed['can_edit'], $signed['delays'], $signed['headcount']]);
        self::assertSame(409, $this->callAs('site', 'PUT', "/api/construction/site-diary/$id", json_encode($entry)));
        self::assertSame(409, $this->callAs('site', 'POST', "/api/construction/site-diary/$id/sign-off"));

        $empty = $this->call('site', 'POST', $uri, ['entry_date' => '2026-11-03'], 201)['id'];
        self::assertSame(409, $this->callAs('site', 'POST', "/api/construction/site-diary/$empty/sign-off"), 'an empty day cannot be signed off');
        $list = $this->call('user', 'GET', $uri.'?from=2026-11-01&to=2026-11-02');
        self::assertSame(['2026-11-02'], array_column($list['entries'], 'entry_date'));
        self::assertInvalid($this->callAs('user', 'GET', $uri.'?from=yesterday'));
        self::assertSame(404, $this->callAs('site', 'POST', '/api/construction/site-diary/999/sign-off'));
        self::assertSame(409, $this->callAs('user', 'DELETE', "/api/projects/$project"), 'diary entries block deleting the project');
    }

    public function test_budget_transfers_and_forecast_history(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $ground = $this->costCode($project, '01', '1000.00');
        $frame = $this->costCode($project, '02', '500.00');

        foreach (['300.00', '250.00', '250.00', null] as $value) {
            $this->call('qs', 'PUT', "/api/construction/cost-codes/$ground/forecast", ['forecast_to_complete' => $value]);
        }
        $history = $this->call('qs', 'GET', "/api/construction/cost-codes/$ground/forecast-history");
        self::assertSame([[ '250.00', null], ['300.00', '250.00'], [null, '300.00']], array_map(static fn (array $row): array => [$row['previous'], $row['forecast_to_complete']], $history), 'newest first; an unchanged value is not recorded');
        self::assertSame(403, $this->callAs('user', 'GET', "/api/construction/cost-codes/$ground/forecast-history"));

        $base = "/api/construction/projects/$project/budget-transfers";
        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['from_cost_code_id' => $ground, 'to_cost_code_id' => $ground, 'amount' => '1.00', 'reason' => 'x'])));
        self::assertSame(409, $this->callAs('qs', 'POST', $base, json_encode(['from_cost_code_id' => $ground, 'to_cost_code_id' => $frame, 'amount' => '1000.01', 'reason' => 'Too much'])));
        $first = $this->call('qs', 'POST', $base, ['from_cost_code_id' => $ground, 'to_cost_code_id' => $frame, 'amount' => '400.00', 'reason' => 'Piling moved to frame'], 201);
        self::assertSame(['submitted', '01', '02'], [$first['status'], $first['from_cost_code'], $first['to_cost_code']]);
        $second = $this->call('qs', 'POST', $base, ['from_cost_code_id' => $ground, 'to_cost_code_id' => $frame, 'amount' => '500.00', 'reason' => 'More'], 201);
        $third = $this->call('qs', 'POST', $base, ['from_cost_code_id' => $ground, 'to_cost_code_id' => $frame, 'amount' => '300.00', 'reason' => 'Even more'], 201);

        self::assertSame(409, $this->callAs('qs', 'POST', '/api/construction/budget-transfers/'.$first['id'].'/decision', '{"decision":"approved"}'), 'the requester cannot decide');
        self::assertInvalid($this->callAs('qs2', 'POST', '/api/construction/budget-transfers/'.$first['id'].'/decision', '{"decision":"rejected"}'));
        $this->call('qs2', 'POST', '/api/construction/budget-transfers/'.$first['id'].'/decision', ['decision' => 'approved']);
        $this->call('qs2', 'POST', '/api/construction/budget-transfers/'.$second['id'].'/decision', ['decision' => 'approved']);
        self::assertSame(409, $this->callAs('qs2', 'POST', '/api/construction/budget-transfers/'.$third['id'].'/decision', '{"decision":"approved"}'), '01 has only 100.00 left');
        $this->call('qs2', 'POST', '/api/construction/budget-transfers/'.$third['id'].'/decision', ['decision' => 'rejected', 'comment' => 'Not needed']);
        self::assertSame(409, $this->callAs('qs2', 'POST', '/api/construction/budget-transfers/'.$third['id'].'/decision', '{"decision":"approved"}'));

        $rows = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['rows'];
        self::assertSame([['100.00', '-900.00'], ['1400.00', '900.00']], [[$rows[0]['budget'], $rows[0]['budget_changes']], [$rows[1]['budget'], $rows[1]['budget_changes']]]);
        self::assertSame('1500.00', $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['totals']['budget'], 'transfers do not change the total');
        self::assertSame(['rejected', 'approved', 'approved'], array_column($this->call('qs', 'GET', $base), 'status'));
        self::assertSame(409, $this->callAs('qs', 'DELETE', "/api/construction/cost-codes/$frame"), 'used by a transfer');

        // A change order may not take a code below zero once transfers have moved its budget.
        $co = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Cut', 'cost_lines' => [['cost_code_id' => $ground, 'amount' => '-150.00']]], 201)['id'];
        $this->call('qs', 'POST', "/api/construction/change-orders/$co/submit");
        self::assertSame(409, $this->callAs('qs2', 'POST', "/api/construction/change-orders/$co/decision", '{"decision":"approved"}'));
        self::assertSame(404, $this->callAs('qs2', 'POST', '/api/construction/budget-transfers/999/decision', '{"decision":"approved"}'));
    }

    public function test_advance_payment_is_recovered_from_certificates_and_documents_print(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $contractUri = "/api/construction/projects/$project/contract";
        self::assertInvalid($this->callAs('qs', 'PUT', $contractUri, '{"currency":"EUR","advance_amount":"100.00"}'), 'an advance needs a recovery rate');
        $contract = $this->call('qs', 'PUT', $contractUri, ['currency' => 'EUR', 'advance_amount' => '10000.00', 'advance_recovery_percent' => '20']);
        self::assertSame(['10000.00', '20.00', null], [$contract['advance_amount'], $contract['advance_recovery_percent'], $contract['advance_invoice_id']]);
        $item = $this->item($project, 'A1', '100000.00');

        $advance = $this->call('qs', 'POST', "/api/construction/projects/$project/advance/invoice", ['invoice_date' => '2026-03-01'], 201);
        self::assertSame('10000.00', $this->call('user', 'GET', '/api/invoices/'.$advance['invoice_id'])['total']);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/advance/invoice", '{"invoice_date":"2026-03-01"}'));
        self::assertSame(409, $this->callAs('qs', 'PUT', $contractUri, '{"currency":"EUR","advance_amount":"5000.00","advance_recovery_percent":"20"}'), 'fixed once invoiced');
        self::assertSame(409, $this->callAs('user', 'PUT', '/api/invoices/'.$advance['invoice_id'], json_encode(['project_id' => $project, 'invoice_date' => '2026-03-01', 'currency' => 'EUR', 'items' => [['description' => 'x', 'amount' => '1.00']]])));

        $base = "/api/construction/projects/$project/payment-applications";
        $pa1 = $this->call('qs', 'POST', $base, ['period_end' => '2026-03-31', 'lines' => [['item_id' => $item, 'claimed_cumulative' => '20000.00']]], 201)['id'];
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/submit");
        $first = $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/certify", ['certificate_reference' => 'IPC-1', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-04-02']);
        // 20000 certified - 1000 retention - 4000 advance recovered (20%).
        self::assertSame(['4000.00', '15000.00'], [$first['advance_recovered_to_date'], $first['net_due']]);
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa1/invoice", ['invoice_date' => '2026-04-03'], 201);
        self::assertSame(409, $this->callAs('user', 'DELETE', '/api/invoices/'.$advance['invoice_id']), 'certificates already recover the advance');

        $pa2 = $this->call('qs', 'POST', $base, ['period_end' => '2026-04-30', 'lines' => [['item_id' => $item, 'claimed_cumulative' => '80000.00']]], 201);
        self::assertSame('4000.00', $pa2['previous_advance_recovered']);
        $this->call('qs', 'POST', '/api/construction/payment-applications/'.$pa2['id'].'/submit');
        $second = $this->call('qs', 'POST', '/api/construction/payment-applications/'.$pa2['id'].'/certify', ['certificate_reference' => 'IPC-2', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-05-02']);
        // Recovery is capped at the advance: (80000 - 4000 - 10000) - (20000 - 1000 - 4000) = 51000.
        self::assertSame(['10000.00', '51000.00'], [$second['advance_recovered_to_date'], $second['net_due']]);

        self::assertSame(200, $this->callAs('qs', 'GET', '/api/construction/payment-applications/'.$pa2['id'].'/pdf'));
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', $this->lastBody);
        $co = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Extra <b>door</b>', 'revenue' => '1200.00'], 201)['id'];
        self::assertSame(200, $this->callAs('qs', 'GET', "/api/construction/change-orders/$co/pdf"));
        self::assertStringStartsWith('%PDF', $this->lastBody);
        self::assertSame(403, $this->callAs('user', 'GET', "/api/construction/change-orders/$co/pdf"));
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/construction/payment-applications/999/pdf'));
    }

    public function test_compliance_blocks_claims_until_documents_are_valid_and_finance_bills_approved_claims(): void
    {
        $this->enable('construction', 'subcontracting');
        $this->openLedger(['project_expense' => ['5000', 'expense'], 'accounts_payable' => ['2000', 'liability'], 'cash' => ['1000', 'asset']]);
        $project = $this->contractProject();
        $code = $this->costCode($project, '01', '50000.00');
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUB', 'name' => 'Steel Co'], 201)['id'];
        self::assertInvalid($this->callAs('qs', 'POST', '/api/subcontracts', json_encode(['project_id' => $project, 'supplier_id' => $supplier, 'cost_code_id' => $code, 'title' => 'x', 'value' => '1.00', 'required_documents' => ['horoscope']])));
        $id = $this->call('qs', 'POST', '/api/subcontracts', ['project_id' => $project, 'supplier_id' => $supplier, 'cost_code_id' => $code, 'title' => 'Steel frame', 'value' => '20000.00', 'retention_percent' => '5', 'required_documents' => ['safety_certificate', 'insurance']], 201)['id'];
        $detail = $this->call('qs', 'GET', "/api/subcontracts/$id");
        self::assertSame([['insurance', 'safety_certificate'], false], [$detail['required_documents'], $detail['compliant']]);

        $claim = $this->call('qs', 'POST', "/api/subcontracts/$id/claims", ['period_end' => '2026-03-31', 'claimed_cumulative' => '8000.00', 'supplier_reference' => 'INV-77'], 201)['id'];
        $this->call('site', 'POST', "/api/subcontracts/claims/$claim/verify");
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/subcontracts/claims/$claim/approve", '{}'), 'no documents yet');
        $documents = "/api/subcontracts/suppliers/$supplier/documents";
        self::assertInvalid($this->callAs('qs', 'POST', $documents, '{"kind":"insurance","reference":"","valid_until":"2099-12-31"}'));
        self::assertInvalid($this->callAs('qs', 'POST', $documents, '{"kind":"insurance","reference":"POL-1","valid_until":"soon"}'));
        $this->call('qs', 'POST', $documents, ['kind' => 'insurance', 'reference' => 'POL-1', 'valid_until' => '2099-12-31'], 201);
        $this->call('qs', 'POST', $documents, ['kind' => 'safety_certificate', 'reference' => 'SAFE-1', 'valid_until' => '2020-01-01'], 201);
        self::assertSame([true, false], array_column($this->call('qs', 'GET', "/api/subcontracts/$id")['compliance'], 'valid'));
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/subcontracts/claims/$claim/approve", '{}'), 'the safety certificate expired');
        self::assertSame(403, $this->callAs('qs', 'POST', "/api/subcontracts/claims/$claim/approve", '{"override_reason":"Renewal in the post"}'), 'only administrators override');
        $approved = $this->call('admin', 'POST', "/api/subcontracts/claims/$claim/approve", ['override_reason' => 'Renewal in the post']);
        self::assertSame(['Renewal in the post', 'admin@example.test', '7600.00', true], [$approved['compliance_override'], $approved['compliance_override_by'], $approved['net_payable'], $approved['can_bill']]);

        self::assertSame(403, $this->callAs('qs', 'GET', '/api/subcontracts/claims/payable-queue'));
        $queue = $this->call('finance', 'GET', '/api/subcontracts/claims/payable-queue');
        self::assertSame([[$claim, false]], array_map(static fn (array $row): array => [$row['id'], $row['compliant']], $queue));
        self::assertSame(403, $this->callAs('qs', 'POST', "/api/subcontracts/claims/$claim/payable", '{"bill_date":"2026-04-10"}'));
        $billed = $this->call('finance', 'POST', "/api/subcontracts/claims/$claim/payable", ['bill_date' => '2026-04-10', 'due_date' => '2026-05-10'], 201);
        self::assertSame(false, $billed['can_bill']);
        self::assertNotNull($billed['payable_bill_id']);
        $bills = array_column($this->call('finance', 'GET', '/api/finance/payables'), null, 'id');
        self::assertSame(['Steel Co', 'INV-77', '7600.00'], [$bills[$billed['payable_bill_id']]['vendor_name'], $bills[$billed['payable_bill_id']]['vendor_reference'], $bills[$billed['payable_bill_id']]['total']]);
        self::assertSame(409, $this->callAs('finance', 'POST', "/api/subcontracts/claims/$claim/payable", '{"bill_date":"2026-04-10"}'));
        self::assertSame([], $this->call('finance', 'GET', '/api/subcontracts/claims/payable-queue'));

        // Renewed certificate: the next claim is approved without an override, and billing needs a reference.
        $this->call('qs', 'POST', $documents, ['kind' => 'safety_certificate', 'reference' => 'SAFE-2', 'valid_until' => '2099-06-30'], 201);
        self::assertTrue($this->call('qs', 'GET', "/api/subcontracts/$id")['compliant']);
        $next = $this->call('qs', 'POST', "/api/subcontracts/$id/claims", ['period_end' => '2026-04-30', 'claimed_cumulative' => '12000.00'], 201)['id'];
        $this->call('manager', 'POST', "/api/subcontracts/claims/$next/verify");
        self::assertNull($this->call('qs', 'POST', "/api/subcontracts/claims/$next/approve")['compliance_override']);
        self::assertInvalid($this->callAs('finance', 'POST', "/api/subcontracts/claims/$next/payable", '{"bill_date":"2026-05-10"}'), 'no reference on the claim');
        self::assertSame(409, $this->callAs('finance', 'POST', "/api/subcontracts/claims/$next/payable", '{"bill_date":"2026-05-10","vendor_reference":"INV-77"}'), 'duplicate vendor reference');
        self::assertSame('3800.00', $this->call('finance', 'POST', "/api/subcontracts/claims/$next/payable", ['bill_date' => '2026-05-10', 'vendor_reference' => 'INV-90'], 201)['net_payable']);

        // Expiry reminders go to the quantity surveyor who created the subcontract, once per document and state.
        $reminders = static::getContainer()->get(\App\Service\ReminderGenerator::class);
        $reminders->run(new \DateTimeImmutable('2099-06-15 08:00'));
        $reminders->run(new \DateTimeImmutable('2099-06-16 08:00'));
        $reminders->run(new \DateTimeImmutable('2099-07-02 08:00'));
        $messages = array_map(static fn ($notification): string => $notification->getMessage(), static::getContainer()->get(\App\Repository\NotificationRepository::class)->findBy(['user' => $this->users['qs']->getId()], ['id' => 'ASC']));
        self::assertCount(2, $messages, implode(' | ', $messages));
        self::assertStringContainsString('Safety certificate of Steel Co (SAFE-2, SC-001) expires on 2099-06-30', $messages[0]);
        self::assertStringContainsString('expired on 2099-06-30', $messages[1]);
        self::assertSame(404, $this->callAs('qs', 'GET', '/api/subcontracts/suppliers/999/documents'));
    }

    public function test_crew_time_rfis_and_punch_list(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $task = $this->call('user', 'POST', '/api/tasks', ['title' => 'Formwork', 'description' => 'd', 'project_id' => $project, 'start_datetime' => '2026-11-02T07:00:00+00:00', 'end_datetime' => '2026-11-02T16:00:00+00:00'], 201)['id'];
        $this->call('admin', 'PUT', '/api/operations/users/'.$this->users['user']->getId().'/cost-rate', ['hourly_rate' => '40.00', 'currency' => 'EUR']);
        $crew = "/api/construction/projects/$project/crew-time";
        $sheet = ['work_date' => '2026-11-02', 'description' => 'Formwork level 2', 'task_id' => $task, 'rows' => [['user_id' => $this->users['user']->getId(), 'minutes' => 480], ['user_id' => $this->users['manager']->getId(), 'minutes' => 240, 'task_id' => null]]];

        self::assertSame(403, $this->callAs('user', 'POST', $crew, json_encode($sheet)));
        self::assertInvalid($this->callAs('site', 'POST', $crew, json_encode(['work_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')] + $sheet)));
        self::assertInvalid($this->callAs('site', 'POST', $crew, json_encode(['rows' => [['user_id' => 999, 'minutes' => 60]]] + $sheet)));
        self::assertInvalid($this->callAs('site', 'POST', $crew, json_encode(['rows' => [['user_id' => $this->users['user']->getId(), 'minutes' => 1500]]] + $sheet)));
        self::assertSame(409, $this->callAs('site', 'POST', $crew, json_encode(['billable' => true] + $sheet)), 'billable time needs a project rate');
        $recorded = $this->call('site', 'POST', $crew, $sheet, 201);
        self::assertSame([720, 'site@example.test', [$task, null]], [$recorded['total_minutes'], $recorded['recorded_by'], array_column($recorded['rows'], 'task_id')]);
        $own = $this->call('user', 'GET', "/api/operations/time-entries?project_id=$project");
        self::assertSame([[480, 'pending_approval', 'Formwork level 2', $task]], array_map(static fn (array $entry): array => [$entry['duration_minutes'], $entry['approval_status'], $entry['description'], $entry['task_id']], $own), 'one entry in the worker\'s name, for normal approval');
        self::assertSame(403, $this->callAs('user', 'GET', $crew));
        self::assertCount(1, $this->call('finance', 'GET', $crew));
        self::assertCount(1, $this->call('manager', 'GET', $crew), 'the project manager runs the site too');

        // RFIs: open → answered → closed, with reopening.
        $rfis = "/api/construction/projects/$project/rfis";
        self::assertSame(403, $this->callAs('user', 'POST', $rfis, '{"subject":"x","question":"y","addressed_to":"z","due_date":"2026-11-10"}'));
        self::assertFalse($this->call('user', 'GET', $rfis)['can_write']);
        self::assertInvalid($this->callAs('qs', 'POST', $rfis, '{"subject":"Beam size","question":"","addressed_to":"Architect Ltd","due_date":"2026-11-10"}'));
        $rfi = $this->call('qs', 'POST', $rfis, ['subject' => 'Beam size at grid C', 'question' => 'Drawing S-101 and A-201 disagree.', 'addressed_to' => 'Structural Partners', 'due_date' => '2026-11-10'], 201);
        self::assertSame(['RFI-001', 'open'], [$rfi['reference'], $rfi['status']]);
        $act = '/api/construction/rfis/'.$rfi['id'].'/actions';
        self::assertSame(409, $this->callAs('site', 'POST', $act, '{"action":"close"}'));
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"answer"}'));
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"fly"}'));
        $this->call('manager', 'POST', $act, ['action' => 'edit', 'due_date' => '2026-11-12']);
        self::assertSame('answered', $this->call('site', 'POST', $act, ['action' => 'answer', 'answer' => 'Use HEB 300.', 'answered_by' => 'J. Engineer', 'answered_on' => '2026-11-09'])['status']);
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"reopen","due_date":"2026-11-20"}'));
        $reopened = $this->call('site', 'POST', $act, ['action' => 'reopen', 'due_date' => '2026-11-20', 'reason' => 'Connection detail still missing']);
        self::assertSame(['open', null], [$reopened['status'], $reopened['answer']]);
        self::assertStringContainsString('Previous answer from J. Engineer (2026-11-09)', $reopened['question']);
        $this->call('site', 'POST', $act, ['action' => 'answer', 'answer' => 'Detail SK-12 attached.', 'answered_by' => 'J. Engineer', 'answered_on' => '2026-11-18']);
        self::assertSame(['closed', 'qs@example.test'], [$this->call('qs', 'POST', $act, ['action' => 'close'])['status'], $this->json()['closed_by']]);
        $late = $this->call('qs', 'POST', $rfis, ['subject' => 'Door finish', 'question' => 'Which RAL?', 'addressed_to' => 'Architect Ltd', 'due_date' => '2026-11-10'], 201);
        self::assertSame('RFI-002', $late['reference']);
        self::assertSame(['RFI-002'], array_column($this->call('user', 'GET', "$rfis?status=open")['items'], 'reference'));
        self::assertInvalid($this->callAs('user', 'GET', "$rfis?status=lost"));
        static::getContainer()->get(\App\Service\ReminderGenerator::class)->run(new \DateTimeImmutable('2026-11-20 08:00'));
        $notes = $this->call('qs', 'GET', '/api/notifications');
        $rfiNotes = array_values(array_filter($notes['items'] ?? $notes, static fn (array $note): bool => ($note['subject_type'] ?? null) === 'rfi'));
        self::assertCount(1, $rfiNotes, 'only the open, overdue RFI reminds');
        self::assertStringContainsString('RFI-002', $rfiNotes[0]['message']);

        // Punch list: open → ready → closed with evidence; reopen; defects-period items after practical completion.
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'TIL', 'name' => 'Tiling Co'], 201)['id'];
        $punch = "/api/construction/projects/$project/punch-items";
        self::assertSame(403, $this->callAs('user', 'POST', $punch, '{"title":"x","location":"y"}'));
        self::assertInvalid($this->callAs('site', 'POST', $punch, json_encode(['title' => 'Cracked tile', 'location' => 'Bath 2.04', 'supplier_id' => 999])));
        $item = $this->call('site', 'POST', $punch, ['title' => 'Cracked tile', 'description' => 'Two tiles by the shower', 'location' => 'Bath 2.04', 'supplier_id' => $supplier, 'due_date' => '2026-11-15'], 201);
        self::assertSame(['D-001', 'Tiling Co', false, 'open'], [$item['reference'], $item['responsible'], $item['defects_period'], $item['status']]);
        $act = '/api/construction/punch-items/'.$item['id'].'/actions';
        self::assertSame(409, $this->callAs('site', 'POST', $act, '{"action":"close","evidence":"ok"}'));
        $this->call('qs', 'POST', $act, ['action' => 'ready']);
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"close"}'));
        $closed = $this->call('site', 'POST', $act, ['action' => 'close', 'evidence' => 'Inspected 2026-11-14, tiles replaced']);
        self::assertSame(['closed', 'site@example.test'], [$closed['status'], $closed['closed_by']]);
        self::assertSame(409, $this->callAs('site', 'POST', $act, json_encode(['action' => 'edit', 'title' => 'x', 'location' => 'y'])));
        $reopened = $this->call('manager', 'POST', $act, ['action' => 'reopen', 'reason' => 'Grout cracked again']);
        self::assertSame(['open', null], [$reopened['status'], $reopened['evidence']]);
        $this->call('site', 'POST', $act, ['action' => 'edit', 'title' => 'Cracked tile and grout', 'location' => 'Bath 2.04', 'description' => $reopened['description']]);
        self::assertSame('Own team', $this->json()['responsible'], 'an edit replaces the responsible party');

        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR', 'retention_percent' => '5', 'practical_completion_date' => '2026-11-01']);
        self::assertTrue($this->call('site', 'POST', $punch, ['title' => 'Door rubs', 'location' => 'Flat 3'], 201)['defects_period']);
        self::assertSame(['D-002', 'D-001'], array_column($this->call('user', 'GET', $punch)['items'], 'reference'));
        self::assertSame(404, $this->callAs('site', 'POST', '/api/construction/punch-items/999/actions', '{"action":"ready"}'));
        self::assertSame(409, $this->callAs('user', 'DELETE', "/api/projects/$project"));
    }

    public function test_cost_report_drill_down_and_portfolio(): void
    {
        $this->enable('construction', 'subcontracting');
        $this->openLedger(self::LEDGER);
        $project = $this->contractProject();
        $ground = $this->costCode($project, '01', '500.00');
        $frame = $this->costCode($project, '02', '300.00');
        $this->item($project, 'A1', '1000.00');
        $this->call('admin', 'PUT', '/api/operations/users/'.$this->users['user']->getId().'/cost-rate', ['hourly_rate' => '40.00', 'currency' => 'EUR']);
        $task = $this->call('user', 'POST', '/api/tasks', ['title' => 'Excavate', 'description' => 'd', 'project_id' => $project, 'start_datetime' => '2026-03-02T09:00:00+00:00', 'end_datetime' => '2026-03-03T17:00:00+00:00'], 201)['id'];
        $this->call('qs', 'PUT', "/api/construction/tasks/$task/cost-code", ['cost_code_id' => $ground]);
        $entry = $this->call('user', 'POST', '/api/operations/time-entries', ['project_id' => $project, 'task_id' => $task, 'work_date' => '2026-03-02', 'duration_minutes' => 120, 'description' => 'Dig', 'billable' => false], 201)['id'];
        $this->call('manager', 'POST', "/api/operations/time-entries/$entry/decision", ['decision' => 'approved']);
        foreach (['25.00' => $frame, '10.00' => null] as $amount => $code) {
            $id = $this->call('user', 'POST', '/api/operations/expenses', ['project_id' => $project, 'description' => 'Hire '.$amount, 'amount' => (string) $amount, 'currency' => 'EUR', 'expense_date' => '2026-03-03'], 201)['id'];
            $this->call('manager', 'POST', "/api/operations/expenses/$id/decision", ['decision' => 'approved']);
            if ($code !== null) {
                $this->call('qs', 'PUT', "/api/construction/expenses/$id/cost-code", ['cost_code_id' => $code]);
            }
        }
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUB', 'name' => 'Ground Co'], 201)['id'];
        $this->call('qs', 'POST', '/api/subcontracts', ['project_id' => $project, 'supplier_id' => $supplier, 'cost_code_id' => $ground, 'title' => 'Earthworks', 'value' => '300.00', 'required_documents' => []], 201);

        $sources = "/api/construction/projects/$project/cost-report/sources";
        self::assertSame(403, $this->callAs('user', 'GET', "$sources?cost_code_id=$ground"));
        $groundRows = $this->call('qs', 'GET', "$sources?cost_code_id=$ground");
        self::assertSame([['Excavate', 120, '80.00']], array_map(static fn (array $row): array => [$row['task_title'], $row['minutes'], $row['cost']], $groundRows['time_by_task']));
        self::assertSame([[], ['SC-001']], [$groundRows['expenses'], array_column($groundRows['subcontracts'], 'reference')]);
        self::assertSame(['Hire 25.00'], array_column($this->call('qs', 'GET', "$sources?cost_code_id=$frame")['expenses'], 'description'));
        $unallocated = $this->call('qs', 'GET', $sources);
        self::assertSame([['Hire 10.00'], [], []], [array_column($unallocated['expenses'], 'description'), $unallocated['time_by_task'], $unallocated['subcontracts']]);
        self::assertSame(404, $this->callAs('qs', 'GET', "$sources?cost_code_id=999"));
        self::assertInvalid($this->callAs('qs', 'GET', "$sources?cost_code_id=abc"));

        // Portfolio: forecast cost 01 = 80 + 300 committed + 120 rest = 500; 02 = 25 + 275 = 300; unallocated 10.
        $finished = $this->contractProject();
        $this->item($finished, 'B1', '200.00');
        $this->call('user', 'PUT', "/api/projects/$finished", ['status' => 'completed']);
        self::assertSame(403, $this->callAs('user', 'GET', '/api/construction/portfolio'));
        $portfolio = $this->call('qs', 'GET', '/api/construction/portfolio');
        self::assertCount(1, $portfolio['projects'], 'finished projects are left out by default');
        $row = $portfolio['projects'][0];
        self::assertSame(['1000.00', '0.00', '1000.00', '810.00', '115.00', '190.00', '0.00', 0, 0], [$row['contract'], $row['certified'], $row['backlog'], $row['forecast_cost'], $row['actual_cost'], $row['margin'], $row['retention_receivable'], $row['open_rfis'], $row['open_punch_items']]);
        $all = $this->call('qs', 'GET', '/api/construction/portfolio?include_finished=1');
        self::assertCount(2, $all['projects']);
        self::assertSame([['EUR', '1200.00', '1200.00']], array_map(static fn (array $total): array => [$total['currency'], $total['contract'], $total['backlog']], $all['totals']));
    }
}

