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
        foreach (['qs' => ['ROLE_QUANTITY_SURVEYOR'], 'qs2' => ['ROLE_QUANTITY_SURVEYOR'], 'site' => ['ROLE_SITE_MANAGER'], 'hse' => ['ROLE_HSE']] as $name => $roles) {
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
        // The finance profitability report splits the same approved cost by cost code; costs stay finance-only.
        self::assertSame(403, $this->callAs('qs', 'GET', "/api/operations/projects/$project/profitability?currency=EUR"));
        $profitability = $this->call('finance', 'GET', "/api/operations/projects/$project/profitability?currency=EUR");
        self::assertSame([['01', '80.00', '0.00', '80.00'], ['02', '0.00', '25.00', '25.00'], [null, '0.00', '10.00', '10.00']], array_map(static fn (array $row): array => [$row['code'], $row['labor_cost'], $row['expense_cost'], $row['total_cost']], $profitability['cost_codes']));
        self::assertSame(['115.00', 'Unallocated'], [$profitability['total_cost'], $profitability['cost_codes'][2]['name']]);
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

    public function test_equipment_register_usage_costs_and_reminders(): void
    {
        $this->enable('construction', 'equipment');
        $project = $this->contractProject();
        $code = $this->costCode($project, '05', '5000.00');
        $hireCo = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'HIRE', 'name' => 'Plant Hire Ltd'], 201)['id'];

        self::assertSame(403, $this->callAs('qs', 'POST', '/api/equipment', '{}'));
        $excavator = $this->call('site', 'POST', '/api/equipment', ['code' => 'EX-01', 'name' => '13 t excavator', 'category' => 'Earthmoving', 'ownership' => 'owned', 'currency' => 'EUR', 'charge_rate' => '65.00', 'meter_hours' => '1200.0', 'inspection_valid_until' => '2026-12-05', 'next_service_date' => '2026-12-01', 'responsible_id' => $this->users['site']->getId()], 201);
        self::assertSame(['available', '1200.0', '65.00'], [$excavator['status'], $excavator['meter_hours'], $excavator['charge_rate']]);
        self::assertInvalid($this->callAs('site', 'POST', '/api/equipment', json_encode(['code' => 'CR-01', 'name' => 'Crane', 'category' => 'Lifting', 'ownership' => 'hired', 'currency' => 'EUR', 'charge_rate' => '120.00'])), 'hired equipment needs hire terms');
        $crane = $this->call('site', 'POST', '/api/equipment', ['code' => 'CR-01', 'name' => 'Mobile crane', 'category' => 'Lifting', 'ownership' => 'hired', 'currency' => 'EUR', 'charge_rate' => '120.00', 'hire_supplier_id' => $hireCo, 'hire_rate' => '850.00', 'on_hire_date' => '2026-11-01', 'planned_off_hire_date' => '2026-11-20', 'responsible_id' => $this->users['site']->getId()], 201);
        self::assertSame(409, $this->callAs('site', 'POST', '/api/equipment', json_encode(['code' => 'EX-01', 'name' => 'x', 'category' => 'y', 'ownership' => 'owned', 'currency' => 'EUR', 'charge_rate' => '1.00'])));
        $this->call('site', 'POST', '/api/equipment/'.$excavator['id'].'/assign', ['project_id' => $project]);
        self::assertSame(['on_project', $project], [$this->call('user', 'GET', "/api/equipment?project_id=$project")[0]['status'], $this->json()[0]['project_id']]);

        $usage = '/api/equipment/'.$excavator['id'].'/usage';
        self::assertSame(403, $this->callAs('user', 'POST', $usage, json_encode(['project_id' => $project, 'work_date' => '2026-11-02', 'hours' => '7.5'])));
        self::assertInvalid($this->callAs('site', 'POST', $usage, json_encode(['project_id' => $project, 'work_date' => '2026-11-02', 'hours' => '25'])));
        self::assertInvalid($this->callAs('site', 'POST', $usage, json_encode(['project_id' => $project, 'work_date' => '2026-11-02', 'hours' => '7.5', 'meter_hours' => '1100.0'])), 'meters never go backwards');
        $logged = $this->call('manager', 'POST', $usage, ['project_id' => $project, 'cost_code_id' => $code, 'work_date' => '2026-11-02', 'hours' => '7.5', 'meter_hours' => '1207.5', 'note' => 'Bulk dig'], 201);
        self::assertSame(['487.50', '7.5'], [$logged['charge'], $logged['hours']], '7.5 h at 65.00');
        $this->call('site', 'POST', '/api/equipment/'.$crane['id'].'/usage', ['project_id' => $project, 'work_date' => '2026-11-03', 'hours' => '2'], 201);
        self::assertCount(2, $this->call('user', 'GET', "/api/equipment/projects/$project/usage"));

        self::assertSame(403, $this->callAs('user', 'GET', '/api/equipment/'.$excavator['id'].'/costs'));
        self::assertInvalid($this->callAs('site', 'POST', '/api/equipment/'.$excavator['id'].'/costs', json_encode(['kind' => 'fuel', 'cost_date' => '2026-11-02', 'amount' => '0', 'description' => 'Diesel'])));
        $this->call('site', 'POST', '/api/equipment/'.$excavator['id'].'/costs', ['kind' => 'fuel', 'cost_date' => '2026-11-02', 'amount' => '112.40', 'description' => 'Diesel 80 l', 'project_id' => $project, 'cost_code_id' => $code], 201);
        $this->call('site', 'POST', '/api/equipment/'.$excavator['id'].'/costs', ['kind' => 'repair', 'cost_date' => '2026-11-04', 'amount' => '300.00', 'description' => 'Hydraulic hose (yard)'], 201);
        $report = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-report");
        // On 05: 487.50 usage + 112.40 fuel; the crane's 240.00 has no cost code; the yard repair is not a project cost.
        self::assertSame('599.90', $report['rows'][0]['actual_equipment']);
        self::assertSame('240.00', $report['rows'][1]['actual_equipment']);

        // Off-hire, retire, and reminders for service, inspection and an overrun hire.
        self::assertSame(409, $this->callAs('site', 'POST', '/api/equipment/'.$excavator['id'].'/off-hire', '{"off_hire_date":"2026-11-25"}'), 'owned equipment is not hired');
        static::getContainer()->get(\App\Service\ReminderGenerator::class)->run(new \DateTimeImmutable('2026-11-25 08:00'));
        $messages = array_map(static fn ($note): string => $note->getMessage(), static::getContainer()->get(\App\Repository\NotificationRepository::class)->findBy(['user' => $this->users['site']->getId()], ['id' => 'ASC']));
        self::assertSame(['Service of EX-01 13 t excavator is due on 2026-12-01.', 'Inspection certificate of EX-01 13 t excavator is due on 2026-12-05.', 'Planned off-hire of CR-01 Mobile crane was due on 2026-11-20; the machine is still on hire.'], $messages);
        self::assertTrue($this->call('user', 'GET', '/api/equipment')[0]['hire_overrun']);
        self::assertSame(409, $this->callAs('site', 'POST', '/api/equipment/'.$crane['id'].'/retire'), 'off-hire before retiring');
        self::assertSame('off_hired', $this->call('site', 'POST', '/api/equipment/'.$crane['id'].'/off-hire', ['off_hire_date' => '2026-11-25'])['status']);
        self::assertSame(409, $this->callAs('site', 'POST', '/api/equipment/'.$crane['id'].'/assign', json_encode(['project_id' => $project])));
        self::assertSame('retired', $this->call('site', 'POST', '/api/equipment/'.$excavator['id'].'/retire')['status']);
        self::assertSame(['CR-01'], array_column($this->call('user', 'GET', '/api/equipment'), 'code'));
        self::assertSame(409, $this->callAs('site', 'POST', $usage, json_encode(['project_id' => $project, 'work_date' => '2026-11-26', 'hours' => '1'])));
        self::assertSame(404, $this->callAs('site', 'PUT', '/api/equipment/999', '{}'));
    }

    public function test_safety_register_incidents_inspections_and_warranty(): void
    {
        $this->enable('construction', 'site_safety_quality');
        $project = $this->createClientAndProject(['manager_id' => $this->users['manager']->getId()])['project'];
        $records = "/api/safety/projects/$project/records";

        // Inductions, toolbox talks and permits: safety officers and the site team.
        self::assertSame(403, $this->callAs('user', 'POST', $records, '{"kind":"induction","record_date":"2026-11-02","subject":"A. Worker"}'));
        $this->call('hse', 'POST', $records, ['kind' => 'induction', 'record_date' => '2026-11-02', 'subject' => 'A. Worker', 'party' => 'Steel Co'], 201);
        self::assertInvalid($this->callAs('site', 'POST', $records, '{"kind":"toolbox_talk","record_date":"2026-11-03","subject":"Ladders","attendees":[]}'));
        self::assertSame(['A. Worker', 'B. Worker'], $this->call('site', 'POST', $records, ['kind' => 'toolbox_talk', 'record_date' => '2026-11-03', 'subject' => 'Ladders', 'attendees' => ['A. Worker', ' B. Worker ', 'A. Worker']], 201)['attendees']);
        self::assertInvalid($this->callAs('site', 'POST', $records, json_encode(['kind' => 'permit', 'permit_type' => 'hot_work', 'subject' => 'Welding', 'location' => 'Roof', 'party' => 'Steel Co', 'valid_from' => '2026-11-04T08:00', 'valid_until' => '2026-11-14T08:00'])), 'permits last up to a week');
        $permit = $this->call('manager', 'POST', $records, ['kind' => 'permit', 'permit_type' => 'hot_work', 'subject' => 'Welding brackets', 'location' => 'Roof', 'party' => 'Steel Co', 'valid_from' => '2026-11-04T08:00', 'valid_until' => '2026-11-04T17:00'], 201);
        self::assertSame(['issued', 'hot_work'], [$permit['status'], $permit['permit_type']]);
        self::assertInvalid($this->callAs('site', 'POST', '/api/safety/records/'.$permit['id'].'/close', '{"outcome":"closed"}'));
        self::assertSame('closed', $this->call('site', 'POST', '/api/safety/records/'.$permit['id'].'/close', ['outcome' => 'closed', 'note' => 'Fire watch 60 min, area clear'])['status']);
        self::assertSame(409, $this->callAs('site', 'POST', '/api/safety/records/'.$permit['id'].'/close', '{"outcome":"cancelled","note":"x"}'));
        self::assertCount(1, $this->call('user', 'GET', "$records?kind=permit")['items']);

        // Incidents: anyone reports; investigation, actions and closing by the safety team.
        $incidents = "/api/safety/projects/$project/incidents";
        self::assertInvalid($this->callAs('user', 'POST', $incidents, '{"kind":"near_miss","severity":"first_aid","occurred_at":"2026-11-05T10:30","location":"Scaffold","description":"Dropped clamp"}'), 'a near miss has no injury');
        $incident = $this->call('user', 'POST', $incidents, ['kind' => 'near_miss', 'occurred_at' => '2026-11-05T10:30', 'location' => 'Scaffold level 3', 'description' => 'Clamp dropped past the toe board'], 201);
        self::assertSame(['INC-001', 'open', 'user@example.test'], [$incident['reference'], $incident['status'], $incident['reported_by']]);
        $act = '/api/safety/incidents/'.$incident['id'].'/actions';
        self::assertSame(403, $this->callAs('user', 'POST', $act, '{"action":"investigate","root_cause":"x"}'));
        self::assertSame(409, $this->callAs('hse', 'POST', $act, '{"action":"close"}'), 'investigate first');
        $this->call('hse', 'POST', $act, ['action' => 'investigate', 'root_cause' => 'Toe board missing at bay 4', 'findings' => 'Inspection gap after the weekend']);
        $withAction = $this->call('hse', 'POST', $act, ['action' => 'add_action', 'description' => 'Fit toe boards and re-inspect', 'assignee_id' => $this->users['user']->getId(), 'due_date' => '2026-11-06']);
        self::assertSame(409, $this->callAs('hse', 'POST', $act, '{"action":"close"}'), 'open actions block closing');
        self::assertCount(1, $this->call('user', 'GET', '/api/safety/my-actions'));
        $actionId = $withAction['actions'][0]['id'];
        static::getContainer()->get(\App\Service\ReminderGenerator::class)->run(new \DateTimeImmutable('2026-11-08 08:00'));
        self::assertContains('safety_action', array_column($this->call('user', 'GET', '/api/notifications')['items'], 'subject_type'), 'overdue actions remind the assignee');
        self::assertSame(403, $this->callAs('qs', 'POST', "/api/safety/corrective-actions/$actionId/complete", '{"note":"done"}'));
        $this->call('user', 'POST', "/api/safety/corrective-actions/$actionId/complete", ['note' => 'Toe boards fitted, bay 4 re-inspected']);
        self::assertSame('closed', $this->call('hse', 'POST', $act, ['action' => 'close'])['status']);

        // Checklists and inspections; failed quality checks raise punch items.
        self::assertSame(403, $this->callAs('site', 'POST', '/api/safety/templates', '{}'));
        $template = $this->call('hse', 'POST', '/api/safety/templates', ['name' => 'Rebar before pour', 'discipline' => 'quality', 'stage' => 'Concrete', 'questions' => ['Cover spacers in place', 'Laps as drawn', ' ']], 201);
        self::assertSame(['Cover spacers in place', 'Laps as drawn'], $template['questions']);
        $inspection = $this->call('site', 'POST', "/api/safety/projects/$project/inspections", ['template_id' => $template['id'], 'location' => 'Slab level 2, bay C', 'inspection_date' => '2026-11-06'], 201);
        $uri = '/api/safety/inspections/'.$inspection['id'];
        self::assertSame(409, $this->callAs('site', 'PUT', $uri, json_encode(['answers' => [['index' => 0, 'result' => 'pass']], 'signed_by' => 'S. Manager'])), 'every question must be answered');
        self::assertSame(409, $this->callAs('site', 'PUT', $uri, json_encode(['answers' => [['index' => 0, 'result' => 'pass'], ['index' => 1, 'result' => 'fail']], 'signed_by' => 'S. Manager'])), 'failures need a note');
        $done = $this->call('site', 'PUT', $uri, ['answers' => [['index' => 0, 'result' => 'pass'], ['index' => 1, 'result' => 'fail', 'note' => 'Laps 300 short at grid 4']], 'signed_by' => 'S. Manager', 'raise_defects' => true]);
        self::assertSame(['completed', 1, ['D-001']], [$done['status'], $done['failed'], $done['raised_defects']]);
        self::assertSame(409, $this->callAs('site', 'PUT', $uri, json_encode(['answers' => [['index' => 0, 'result' => 'fail', 'note' => 'x']]])));
        $punch = $this->call('user', 'GET', "/api/construction/projects/$project/punch-items")['items'][0];
        self::assertSame(['Laps as drawn', 'Slab level 2, bay C'], [$punch['title'], $punch['location']]);

        $report = $this->call('user', 'GET', "/api/safety/projects/$project/report");
        self::assertSame([1, 0, ['near_miss' => 1]], [$report['incidents']['total'], $report['incidents']['open'], $report['incidents']['by_kind']]);
        self::assertSame([1, 1, 1, 1, 0], [$report['inspections']['completed'], $report['inspections']['failed_checks'], $report['inductions'], $report['toolbox_talks'], $report['live_permits']]);
        self::assertSame([['responsible' => 'Own team', 'open' => 1, 'overdue' => 0]], $report['open_defects_by_responsible']);

        // Warranty claims after handover.
        $warranty = "/api/construction/projects/$project/warranty-claims";
        self::assertSame(403, $this->callAs('user', 'POST', $warranty, '{}'));
        $claim = $this->call('site', 'POST', $warranty, ['reported_on' => '2027-02-01', 'reported_by' => 'Client facilities', 'location' => 'Roof outlet', 'description' => 'Leak after heavy rain'], 201);
        self::assertSame(['WC-001', 'open', 'Own team'], [$claim['reference'], $claim['status'], $claim['responsible']]);
        $act = '/api/construction/warranty-claims/'.$claim['id'].'/actions';
        self::assertSame(409, $this->callAs('site', 'POST', $act, '{"action":"fix","fixed_on":"2027-02-03","resolution":"x"}'), 'accept first');
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"reject"}'), 'a rejection needs a reason');
        $this->call('qs', 'POST', $act, ['action' => 'accept']);
        $fixed = $this->call('site', 'POST', $act, ['action' => 'fix', 'fixed_on' => '2027-02-03', 'resolution' => 'Outlet resealed', 'remedy_cost' => '180.00']);
        self::assertSame(['fixed', '180.00'], [$fixed['status'], $fixed['remedy_cost']]);
        self::assertSame(409, $this->callAs('user', 'DELETE', "/api/projects/$project"));
    }

    /** @param array<string, string> $fields */
    private function upload(string $as, string $uri, ?string $content, string $name, array $fields = []): int
    {
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $this->users[$as]->getId()), 'api');
        $files = [];
        if ($content !== null) {
            $path = tempnam(sys_get_temp_dir(), 'upl');
            file_put_contents($path, $content);
            $files['file'] = new \Symfony\Component\HttpFoundation\File\UploadedFile($path, $name, null, null, true);
        }
        $this->client->request('POST', $uri, $fields, $files);
        $this->lastBody = (string) $this->client->getResponse()->getContent();

        return $this->client->getResponse()->getStatusCode();
    }

    public function test_drawings_transmittals_approvals_submittals_photos_and_handover(): void
    {
        $this->enable('construction', 'drawings');
        $project = $this->contractProject();
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        self::assertSame(403, $this->callAs('user', 'POST', "/api/construction/projects/$project/drawings", '{"number":"A-101","title":"Plan","discipline":"architectural"}'));
        self::assertInvalid($this->callAs('site', 'POST', "/api/construction/projects/$project/drawings", '{"number":"A-101","title":"Plan","discipline":"poetry"}'));
        $drawing = $this->call('site', 'POST', "/api/construction/projects/$project/drawings", ['number' => 'A-101', 'title' => 'Ground floor plan', 'discipline' => 'architectural'], 201)['id'];
        self::assertSame(409, $this->callAs('site', 'POST', "/api/construction/projects/$project/drawings", '{"number":"A-101","title":"Again","discipline":"architectural"}'));
        $revisions = "/api/construction/drawings/$drawing/revisions";
        self::assertInvalid($this->upload('site', $revisions, null, 'x.pdf', ['revision' => 'A', 'status' => 'preliminary', 'issued_on' => '2026-10-01']));
        self::assertInvalid($this->upload('site', $revisions, 'MZ binary', 'x.exe', ['revision' => 'A', 'status' => 'preliminary', 'issued_on' => '2026-10-01']), 'unsupported file types are refused');
        self::assertSame(201, $this->upload('site', $revisions, $pdf, 'A-101.pdf', ['revision' => 'A', 'status' => 'preliminary', 'issued_on' => '2026-10-01']), $this->lastBody);
        $revA = $this->json();
        self::assertSame(409, $this->upload('site', $revisions, $pdf, 'A-101.pdf', ['revision' => 'A', 'status' => 'for_construction', 'issued_on' => '2026-10-05']));
        self::assertSame(201, $this->upload('qs', $revisions, $pdf, 'A-101 rev B.pdf', ['revision' => 'B', 'status' => 'for_construction', 'issued_on' => '2026-10-15']), $this->lastBody);
        $revB = $this->json();
        $list = $this->call('user', 'GET', "/api/construction/projects/$project/drawings");
        self::assertSame(['B', 'for_construction'], [$list['items'][0]['current']['revision'], $list['items'][0]['current']['status']], 'the latest revision is current');
        self::assertCount(2, $this->call('user', 'GET', "/api/construction/projects/$project/drawings?all_revisions=1")['items'][0]['revisions']);
        self::assertSame(200, $this->callAs('user', 'GET', '/api/construction/files/'.$revB['file']['id']));
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Transmittals and acknowledgement.
        $tr = $this->call('site', 'POST', "/api/construction/projects/$project/transmittals", ['recipient' => 'Steel Co', 'purpose' => 'for_construction', 'sent_on' => '2026-10-16', 'revision_ids' => [$revB['id']]], 201);
        self::assertSame(['TR-001', 'B'], [$tr['reference'], $tr['revisions'][0]['revision']]);
        self::assertInvalid($this->callAs('site', 'POST', '/api/construction/transmittals/'.$tr['id'].'/acknowledge', '{"acknowledged_on":"2026-10-10","acknowledged_by":"J. Smith"}'), 'not before it was sent');
        self::assertSame('J. Smith', $this->call('site', 'POST', '/api/construction/transmittals/'.$tr['id'].'/acknowledge', ['acknowledged_on' => '2026-10-17', 'acknowledged_by' => 'J. Smith'])['acknowledged_by']);
        self::assertSame(409, $this->callAs('site', 'POST', '/api/construction/transmittals/'.$tr['id'].'/acknowledge', '{"acknowledged_on":"2026-10-18","acknowledged_by":"x"}'));

        // Authority approvals with reminders; submittals in revisions.
        $permit = $this->call('site', 'POST', "/api/construction/projects/$project/authority-approvals", ['kind' => 'building_permit', 'title' => 'Building permit', 'authority' => 'City planning office', 'reference' => 'BP-2026-114', 'due_date' => '2026-11-20'], 201);
        $inspection = $this->call('site', 'POST', "/api/construction/projects/$project/authority-approvals", ['kind' => 'inspection', 'title' => 'Foundation inspection', 'authority' => 'Building control', 'due_date' => '2026-11-10'], 201);
        self::assertInvalid($this->callAs('site', 'POST', '/api/construction/authority-approvals/'.$inspection['id'].'/decision', '{"outcome":"granted","decided_on":"2026-11-10"}'), 'inspections pass or fail');
        self::assertInvalid($this->callAs('site', 'POST', '/api/construction/authority-approvals/'.$inspection['id'].'/decision', '{"outcome":"failed","decided_on":"2026-11-10"}'), 'failures need the reasons');
        self::assertSame('passed', $this->call('site', 'POST', '/api/construction/authority-approvals/'.$inspection['id'].'/decision', ['outcome' => 'passed', 'decided_on' => '2026-11-10'])['status']);
        $sub = $this->call('qs', 'POST', "/api/construction/projects/$project/submittals", ['title' => 'Curtain wall shop drawings', 'kind' => 'shop_drawing', 'due_date' => '2026-11-12'], 201);
        self::assertSame(['SUB-001', 1, 'submitted'], [$sub['reference'], $sub['revision'], $sub['status']]);
        self::assertSame(200, $this->upload('qs', '/api/construction/submittals/'.$sub['id'].'/file', $pdf, 'CW-shop.pdf'), $this->lastBody);
        $act = '/api/construction/submittals/'.$sub['id'].'/actions';
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"review","status":"revise_resubmit"}'));
        $this->call('site', 'POST', $act, ['action' => 'review', 'status' => 'revise_resubmit', 'comment' => 'Show bracket fixings']);
        $resubmitted = $this->call('qs', 'POST', $act, ['action' => 'resubmit', 'due_date' => '2026-11-26']);
        self::assertSame([2, 'submitted', null], [$resubmitted['revision'], $resubmitted['status'], $resubmitted['file']]);
        $this->upload('qs', '/api/construction/submittals/'.$sub['id'].'/file', $pdf, 'CW-shop rev 2.pdf');
        $approved = $this->call('site', 'POST', $act, ['action' => 'review', 'status' => 'approved']);
        self::assertSame(['approved', 2], [$approved['status'], count($approved['history'])]);
        static::getContainer()->get(\App\Service\ReminderGenerator::class)->run(new \DateTimeImmutable('2026-11-18 08:00'));
        self::assertContains('authority', array_column($this->call('site', 'GET', '/api/notifications')['items'], 'subject_type'), 'a pending permit reminds before its due date');

        // RFIs reference drawings; punch items are pinned on them and carry photos.
        $rfi = $this->call('qs', 'POST', "/api/construction/projects/$project/rfis", ['subject' => 'Door width', 'question' => 'D12 width?', 'addressed_to' => 'Architect', 'due_date' => '2026-11-20', 'drawing_id' => $drawing], 201);
        self::assertSame('A-101', $rfi['drawing_number']);
        self::assertInvalid($this->callAs('site', 'POST', "/api/construction/projects/$project/punch-items", json_encode(['title' => 'Chipped frame', 'location' => 'D12', 'drawing_id' => $drawing, 'pin_x' => '120'])));
        $item = $this->call('site', 'POST', "/api/construction/projects/$project/punch-items", ['title' => 'Chipped frame', 'location' => 'Door D12', 'drawing_id' => $drawing, 'pin_x' => '37.5', 'pin_y' => '62.25'], 201);
        self::assertSame(['A-101', '37.50', '62.25'], [$item['drawing_number'], $item['pin_x'], $item['pin_y']]);
        $photos = "/api/construction/projects/$project/photos";
        self::assertInvalid($this->upload('site', $photos, $pdf, 'x.pdf', ['subject_type' => 'punch_item', 'subject_id' => (string) $item['id']]), 'photos are images');
        self::assertSame(404, $this->upload('site', $photos, $png, 'x.png', ['subject_type' => 'punch_item', 'subject_id' => '999']));
        self::assertSame(403, $this->upload('user', $photos, $png, 'x.png', ['subject_type' => 'punch_item', 'subject_id' => (string) $item['id']]));
        self::assertSame(201, $this->upload('site', $photos, $png, 'frame.png', ['subject_type' => 'punch_item', 'subject_id' => (string) $item['id'], 'caption' => 'Left jamb', 'taken_at' => '2026-11-18T09:15', 'latitude' => '52.370216', 'longitude' => '4.895168']), $this->lastBody);
        $photo = $this->json();
        self::assertSame(['image/png', '52.370216', '4.895168', 'Left jamb'], [$photo['mime_type'], $photo['latitude'], $photo['longitude'], $photo['caption']]);
        self::assertCount(1, $this->call('user', 'GET', "$photos?subject_type=punch_item&subject_id=".$item['id']));

        // Handover: only as-built revisions go in, with a manifest listing what is missing.
        self::assertSame(201, $this->upload('site', $revisions, $pdf, 'A-101 as built.pdf', ['revision' => 'C', 'status' => 'as_built', 'issued_on' => '2027-01-10']));
        $second = $this->call('site', 'POST', "/api/construction/projects/$project/drawings", ['number' => 'S-201', 'title' => '=Foundation', 'discipline' => 'structural'], 201)['id'];
        self::assertSame(200, $this->callAs('user', 'GET', "/api/construction/projects/$project/handover-package"));
        self::assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
        $zip = $this->lastBody;
        self::assertStringStartsWith("PK\x03\x04", $zip);
        self::assertStringContainsString('as-built/A-101 rev C - A-101 as built.pdf', $zip);
        self::assertStringContainsString('approved-submittals/SUB-001 rev 2 - CW-shop rev 2.pdf', $zip);
        self::assertStringContainsString("S-201,'=Foundation,structural,,\"no revision\",,\"NOT INCLUDED: no as-built revision\",", $zip, 'formula-like cells are quoted');
        self::assertStringEndsWith("\x00\x00", $zip, 'the end-of-central-directory record closes the archive');
        unset($second, $revA, $permit);
    }

    public function test_planning_schedule_baseline_look_ahead_resources_and_delays(): void
    {
        $this->enable('construction', 'planning', 'equipment', 'drawings');
        $project = $this->contractProject();
        $task = fn (string $title, string $start, string $end): int => $this->call('user', 'POST', '/api/tasks', ['title' => $title, 'description' => 'd', 'project_id' => $project, 'start_datetime' => $start.'T08:00:00+00:00', 'end_datetime' => $end.'T17:00:00+00:00'], 201)['id'];
        $dig = $task('Excavate', '2026-12-01', '2026-12-05');
        $pour = $task('Pour foundations', '2026-12-06', '2026-12-08');
        $drain = $task('Drainage', '2026-12-06', '2026-12-06');
        $walls = $task('Walls', '2026-12-09', '2026-12-10');
        $this->call('user', 'PUT', "/api/tasks/$pour/dependencies", ['depends_on_ids' => [$dig]]);
        $this->call('user', 'PUT', "/api/tasks/$drain/dependencies", ['depends_on_ids' => [$dig]]);
        $this->call('user', 'PUT', "/api/tasks/$walls/dependencies", ['depends_on_ids' => [$pour, $drain]]);

        $schedule = $this->call('user', 'GET', "/api/planning/projects/$project/schedule");
        $rows = array_column($schedule['tasks'], null, 'task_id');
        self::assertSame(['2026-12-01', '2026-12-10', false], [$schedule['start'], $schedule['finish'], $schedule['can_plan']]);
        self::assertSame([true, true, false, true], [$rows[$dig]['critical'], $rows[$pour]['critical'], $rows[$drain]['critical'], $rows[$walls]['critical']]);
        self::assertSame([2, '2026-12-08'], [$rows[$drain]['float_days'], $rows[$drain]['late_finish']]);
        self::assertSame([$pour, $drain], $rows[$walls]['predecessors']);

        self::assertSame(403, $this->callAs('user', 'POST', "/api/planning/projects/$project/baselines", '{"name":"Contract programme"}'));
        $baseline = $this->call('manager', 'POST', "/api/planning/projects/$project/baselines", ['name' => 'Contract programme'], 201)['id'];
        $this->call('user', 'PUT', "/api/tasks/$walls", ['start_datetime' => '2026-12-11T08:00:00+00:00', 'end_datetime' => '2026-12-14T17:00:00+00:00']);
        $variance = array_column($this->call('user', 'GET', "/api/planning/baselines/$baseline/variance"), null, 'id');
        self::assertSame([2, 4], [$variance[$walls]['start_slip_days'], $variance[$walls]['finish_slip_days']]);
        self::assertSame(0, $variance[$dig]['finish_slip_days']);

        // Look-ahead from 2026-11-28 is relative to today, so only check its shape and the constraint list.
        $this->call('qs', 'POST', "/api/construction/projects/$project/rfis", ['subject' => 'Pile caps', 'question' => 'Depth?', 'addressed_to' => 'Engineer', 'due_date' => '2026-12-02'], 201);
        $ahead = $this->call('user', 'GET', "/api/planning/projects/$project/look-ahead?weeks=4");
        self::assertSame([4, 'rfi'], [$ahead['weeks'], $ahead['constraints'][0]['type']]);
        self::assertInvalid($this->callAs('user', 'GET', "/api/planning/projects/$project/look-ahead?weeks=8"));

        // Resource bookings across projects, with a double-booked machine.
        $other = $this->contractProject();
        $machine = $this->call('site', 'POST', '/api/equipment', ['code' => 'EX-02', 'name' => 'Excavator', 'category' => 'Earthmoving', 'ownership' => 'owned', 'currency' => 'EUR', 'charge_rate' => '50.00'], 201)['id'];
        self::assertInvalid($this->callAs('site', 'POST', "/api/planning/projects/$project/bookings", '{"week_start":"2026-12-02","trade":"Groundworkers","headcount":4}'), 'weeks start on Monday');
        self::assertSame(403, $this->callAs('user', 'POST', "/api/planning/projects/$project/bookings", '{"week_start":"2026-11-30","trade":"Groundworkers","headcount":4}'));
        $this->call('site', 'POST', "/api/planning/projects/$project/bookings", ['week_start' => '2026-11-30', 'trade' => 'Groundworkers', 'headcount' => 4], 201);
        $this->call('site', 'POST', "/api/planning/projects/$other/bookings", ['week_start' => '2026-11-30', 'trade' => 'Groundworkers', 'headcount' => 3], 201);
        $this->call('site', 'POST', "/api/planning/projects/$project/bookings", ['week_start' => '2026-11-30', 'equipment_id' => $machine], 201);
        $second = $this->call('site', 'POST', "/api/planning/projects/$other/bookings", ['week_start' => '2026-11-30', 'equipment_id' => $machine], 201)['id'];
        $week = $this->call('user', 'GET', '/api/planning/resources?from=2026-12-01&weeks=2')['weeks'][0];
        self::assertSame(['2026-11-30', 7, ['EX-02']], [$week['week_start'], $week['trades']['Groundworkers']['total'], $week['conflicts']]);
        $this->call('site', 'DELETE', "/api/planning/bookings/$second", [], 204);
        self::assertSame([], $this->call('user', 'GET', '/api/planning/resources?from=2026-11-30&weeks=1')['weeks'][0]['conflicts']);

        // Delay register: record, claim, decide with a link to the change order that carries the time.
        $delay = $this->call('site', 'POST', "/api/planning/projects/$project/delays", ['title' => 'Late design of pile caps', 'cause' => 'design', 'start_date' => '2026-12-02', 'evidence' => 'RFI-001 open, site diary 2-4 Dec'], 201);
        self::assertSame(['DL-001', 'open'], [$delay['reference'], $delay['status']]);
        $act = '/api/planning/delays/'.$delay['id'].'/actions';
        self::assertInvalid($this->callAs('site', 'POST', $act, '{"action":"claim","end_date":"2026-12-04","days_claimed":5}'), 'more days than the delay lasted');
        $this->call('site', 'POST', $act, ['action' => 'claim', 'end_date' => '2026-12-04', 'days_claimed' => 3]);
        self::assertSame(403, $this->callAs('site', 'POST', $act, '{"action":"decide","days_granted":3}'), 'quantity surveyors decide');
        $co = $this->call('qs', 'POST', "/api/construction/projects/$project/change-orders", ['title' => 'Extension of time DL-001', 'time_impact_days' => 2], 201)['id'];
        self::assertInvalid($this->callAs('qs', 'POST', $act, '{"action":"decide","days_granted":2}'), 'fewer days need a reason');
        $decided = $this->call('qs', 'POST', $act, ['action' => 'decide', 'days_granted' => 2, 'note' => 'One day concurrent with weather', 'change_order_id' => $co]);
        self::assertSame(['granted', 2, 'CO-001'], [$decided['status'], $decided['days_granted'], $decided['change_order_reference']]);
        self::assertCount(1, $this->call('user', 'GET', "/api/planning/projects/$project/delays"));
    }

    public function test_construction_postings_reconcile_with_the_ledger(): void
    {
        $this->enable('construction', 'subcontracting');
        $this->openLedger([
            'accounts_receivable' => ['1100', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'], 'accounts_payable' => ['2000', 'liability'],
            'project_expense' => ['5000', 'expense'], 'retention_receivable' => ['1150', 'asset'], 'retention_payable' => ['2150', 'liability'],
            'advance_received' => ['2300', 'liability'], 'contract_wip' => ['1200', 'asset'],
        ]);
        $project = $this->contractProject();
        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR', 'retention_percent' => '5', 'advance_amount' => '10000.00', 'advance_recovery_percent' => '20']);
        $item = $this->item($project, 'A1', '100000.00');
        $code = $this->costCode($project, '01', '50000.00');

        // Advance: invoiced and issued; the reclass moves it from revenue to advance received.
        $advance = $this->call('qs', 'POST', "/api/construction/projects/$project/advance/invoice", ['invoice_date' => '2026-03-01'], 201)['invoice_id'];
        $this->call('finance', 'POST', "/api/invoices/$advance/issue");
        // Certificate: 20000 certified, 1000 retention, 4000 advance recovered; invoiced and issued for 15000.
        $pa = $this->call('qs', 'POST', "/api/construction/projects/$project/payment-applications", ['period_end' => '2026-03-31', 'lines' => [['item_id' => $item, 'claimed_cumulative' => '20000.00']]], 201)['id'];
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa/submit");
        $this->call('qs', 'POST', "/api/construction/payment-applications/$pa/certify", ['certificate_reference' => 'IPC-1', 'certifier_name' => 'J. Engineer', 'certified_on' => '2026-04-05']);
        $certificateInvoice = $this->call('qs', 'POST', "/api/construction/payment-applications/$pa/invoice", ['invoice_date' => '2026-04-06'], 201)['invoice_id'];
        $this->call('finance', 'POST', "/api/invoices/$certificateInvoice/issue");
        // Retention release of 500 after practical completion.
        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR', 'retention_percent' => '5', 'advance_amount' => '10000.00', 'advance_recovery_percent' => '20', 'practical_completion_date' => '2026-05-01']);
        $release = $this->call('qs', 'POST', "/api/construction/projects/$project/retention/releases", ['amount' => '500.00', 'reason' => 'Practical completion', 'invoice_date' => '2026-05-02'], 201)['invoice_id'];
        $this->call('finance', 'POST', "/api/invoices/$release/issue");
        // Subcontract claim of 10000 with 5% retention, billed by finance.
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUB', 'name' => 'Frame Co'], 201)['id'];
        $agreement = $this->call('qs', 'POST', '/api/subcontracts', ['project_id' => $project, 'supplier_id' => $supplier, 'cost_code_id' => $code, 'title' => 'Frame', 'value' => '30000.00', 'retention_percent' => '5', 'required_documents' => []], 201)['id'];
        $claim = $this->call('qs', 'POST', "/api/subcontracts/$agreement/claims", ['period_end' => '2026-04-30', 'claimed_cumulative' => '10000.00', 'supplier_reference' => 'F-1'], 201)['id'];
        $this->call('site', 'POST', "/api/subcontracts/claims/$claim/verify");
        $this->call('qs', 'POST', "/api/subcontracts/claims/$claim/approve");
        $this->call('finance', 'POST', "/api/subcontracts/claims/$claim/payable", ['bill_date' => '2026-05-05'], 201);
        // Revenue recognition: forecast nothing more to come, so 10000 actual of 30000 at completion = 33.33% of 100000.
        $this->call('qs', 'PUT', "/api/construction/cost-codes/$code/forecast", ['forecast_to_complete' => '0.00']);
        self::assertSame(403, $this->callAs('qs', 'POST', "/api/construction/projects/$project/revenue-recognition", '{"as_of":"2026-11-27"}'));
        $run = $this->call('finance', 'POST', "/api/construction/projects/$project/revenue-recognition", ['as_of' => '2026-11-27'], 201);
        self::assertSame(['33.33', '33330.00', '20000.00', '13330.00', '13330.00'], [$run['percent_complete'], $run['earned'], $run['certified'], $run['position'], $run['change']]);
        self::assertInvalid($this->callAs('finance', 'POST', "/api/construction/projects/$project/revenue-recognition", '{"as_of":"2026-11-01"}'), 'runs move forward');
        $again = $this->call('finance', 'POST', "/api/construction/projects/$project/revenue-recognition", ['as_of' => '2026-11-27'], 201);
        self::assertSame('0.00', $again['change'], 'nothing changed, nothing posted');

        $balances = array_column($this->call('finance', 'GET', '/api/finance/reports/trial-balance?currency=EUR')['accounts'], 'balance', 'code');
        self::assertTrue($this->json()['balanced']);
        // Retention receivable 1000 withheld − 500 released; advance 10000 received − 4000 recovered; WIP 13330; retention payable 500.
        self::assertSame(['500.00', '-6000.00', '13330.00', '-500.00'], [$balances['1150'], $balances['2300'], $balances['1200'], $balances['2150']]);
        // Revenue: 15000 certificate invoice + 1000 retention + 4000 advance recovered + 13330 WIP; the advance and release invoices are reclassified.
        self::assertSame('-33330.00', $balances['4000']);
        $reconciliation = $this->call('finance', 'GET', '/api/finance/reports/reconciliation');
        self::assertTrue($reconciliation['reconciled'], json_encode($reconciliation));
        self::assertTrue($this->call('finance', 'GET', '/api/finance/reports/subledger-reconciliation?currency=EUR')['reconciled'], $this->lastBody);
        self::assertCount(2, $this->call('finance', 'GET', "/api/construction/projects/$project/revenue-recognition")['runs']);

        // Reports: cash flow, subcontractor commitments, payroll export.
        $flow = $this->call('qs', 'GET', '/api/construction/portfolio/cash-flow?months=3');
        self::assertSame(['EUR', 4], [$flow[0]['currency'], count($flow[0]['months'])]);
        self::assertInvalid($this->callAs('qs', 'GET', '/api/construction/portfolio/cash-flow?months=48'));
        $commitments = $this->call('qs', 'GET', '/api/construction/portfolio/subcontractors');
        self::assertSame([['Frame Co', '30000.00', '10000.00', '20000.00', '500.00']], array_map(static fn (array $row): array => [$row['supplier_name'], $row['value'], $row['approved'], $row['remaining'], $row['retention_held']], $commitments));
        $this->call('admin', 'PUT', '/api/operations/users/'.$this->users['user']->getId().'/cost-rate', ['hourly_rate' => '40.00', 'currency' => 'EUR']);
        $entry = $this->call('user', 'POST', '/api/operations/time-entries', ['project_id' => $project, 'work_date' => '2026-11-02', 'duration_minutes' => 600, 'description' => 'Pour', 'billable' => false], 201)['id'];
        $this->call('admin', 'POST', "/api/operations/time-entries/$entry/decision", ['decision' => 'approved']);
        self::assertSame(403, $this->callAs('qs', 'GET', '/api/construction/payroll-export?from=2026-11-01&to=2026-11-30'));
        self::assertSame(200, $this->callAs('finance', 'GET', '/api/construction/payroll-export?from=2026-11-01&to=2026-11-30'));
        self::assertStringContainsString('user@example.test,2026-11-02,10.00,8.00,2.00,Build,yes', $this->lastBody);
        self::assertInvalid($this->callAs('finance', 'GET', '/api/construction/payroll-export?from=2026-01-01&to=2026-12-31'));
    }

    public function test_contract_bonds_with_expiry_reminders_and_cost_code_templates(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $bonds = "/api/construction/projects/$project/bonds";

        self::assertSame(403, $this->callAs('site', 'GET', $bonds));
        $bond = ['kind' => 'performance', 'issuer' => 'First Bank', 'reference' => 'PB-778', 'amount' => '50000.00', 'issued_on' => '2026-10-01', 'expires_on' => '2026-12-10'];
        self::assertInvalid($this->callAs('qs', 'POST', $bonds, json_encode(['kind' => 'surety'] + $bond)));
        self::assertInvalid($this->callAs('qs', 'POST', $bonds, json_encode(['amount' => '0'] + $bond)));
        self::assertInvalid($this->callAs('qs', 'POST', $bonds, json_encode(['expires_on' => '2026-09-30'] + $bond)), 'expiry before issue');
        $performance = $this->call('qs', 'POST', $bonds, $bond, 201);
        self::assertSame(['50000.00', 'EUR', 'held', 'qs@example.test'], [$performance['amount'], $performance['currency'], $performance['status'], $performance['recorded_by']], 'in the contract currency');
        $retention = $this->call('qs', 'POST', $bonds, ['kind' => 'retention', 'issuer' => 'Insurer AG', 'reference' => 'RB-1', 'amount' => '2500.00', 'issued_on' => '2026-10-01', 'expires_on' => '2027-06-30'], 201);
        self::assertSame('55000.00', $this->call('qs2', 'PUT', '/api/construction/bonds/'.$performance['id'], ['amount' => '55000.00'] + $bond)['amount']);
        $listed = $this->call('qs', 'GET', $bonds);
        self::assertSame([30, ['PB-778', 'RB-1']], [$listed['warning_days'], array_column($listed['bonds'], 'reference')], 'soonest expiry first');

        // Only held bonds within the warning window remind their recorder, once per state.
        $reminders = static::getContainer()->get(\App\Service\ReminderGenerator::class);
        $reminders->run(new \DateTimeImmutable('2026-11-28 08:00'));
        $reminders->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $messages = fn (): array => array_map(static fn ($note): string => $note->getMessage(), static::getContainer()->get(\App\Repository\NotificationRepository::class)->findBy(['user' => $this->users['qs']->getId()], ['id' => 'ASC']));
        self::assertSame(['Performance bond PB-778 (First Bank) expires on 2026-12-10.'], $messages());
        $reminders->run(new \DateTimeImmutable('2026-12-11 08:00'));
        self::assertSame('Performance bond PB-778 (First Bank) expired on 2026-12-10 and is still recorded as held.', $messages()[1]);

        self::assertInvalid($this->callAs('qs', 'POST', '/api/construction/bonds/'.$performance['id'].'/close', '{"status":"held"}'));
        self::assertInvalid($this->callAs('qs', 'POST', '/api/construction/bonds/'.$performance['id'].'/close', '{"status":"returned","closed_on":"2999-01-01"}'), 'not in advance');
        $closed = $this->call('qs', 'POST', '/api/construction/bonds/'.$performance['id'].'/close', ['status' => 'returned', 'closed_on' => '2026-11-27']);
        self::assertSame(['returned', '2026-11-27'], [$closed['status'], $closed['closed_on']]);
        self::assertSame(409, $this->callAs('qs', 'PUT', '/api/construction/bonds/'.$performance['id'], json_encode($bond)), 'closed bonds are fixed');
        self::assertSame(409, $this->callAs('qs', 'POST', '/api/construction/bonds/'.$performance['id'].'/close', '{"status":"called"}'));
        self::assertSame('called', $this->call('qs', 'POST', '/api/construction/bonds/'.$retention['id'].'/close', ['status' => 'called'])['status']);
        self::assertSame(404, $this->callAs('qs', 'PUT', '/api/construction/bonds/999', json_encode($bond)));
        $other = $this->createClientAndProject()['project'];
        self::assertSame(404, $this->callAs('qs', 'POST', "/api/construction/projects/$other/bonds", json_encode($bond)), 'needs a contract');

        // Company cost code templates: saved from one project, applied to another without overwriting its codes.
        self::assertSame(403, $this->callAs('site', 'GET', '/api/construction/cost-code-templates'));
        self::assertInvalid($this->callAs('qs', 'POST', '/api/construction/cost-code-templates', json_encode(['name' => 'Building', 'lines' => []])));
        self::assertInvalid($this->callAs('qs', 'POST', '/api/construction/cost-code-templates', json_encode(['name' => 'Building', 'lines' => [['code' => '01', 'name' => 'A'], ['code' => '01', 'name' => 'B']]])), 'codes are unique');
        $template = $this->call('qs', 'POST', '/api/construction/cost-code-templates', ['name' => 'Building', 'lines' => [['code' => '01', 'name' => 'Groundworks'], ['code' => '02', 'name' => 'Frame'], ['code' => '03', 'name' => 'Envelope']]], 201);
        self::assertSame(409, $this->callAs('qs', 'POST', '/api/construction/cost-code-templates', json_encode(['name' => 'Building', 'lines' => [['code' => '9', 'name' => 'x']]])), 'names are unique');
        $this->costCode($project, '02', '1000.00');
        $applied = $this->call('qs', 'POST', "/api/construction/projects/$project/cost-codes/from-template", ['template_id' => $template['id']], 201);
        self::assertSame([2, 1, ['01', '03'], ['0.00', '0.00']], [$applied['created'], $applied['skipped'], array_column($applied['cost_codes'], 'code'), array_column($applied['cost_codes'], 'budget')]);
        $codes = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-codes");
        self::assertSame([['01', '0.00'], ['02', '1000.00'], ['03', '0.00']], array_map(static fn (array $code): array => [$code['code'], $code['budget']], $codes), 'the existing 02 keeps its budget');
        self::assertSame(0, $this->call('qs', 'POST', "/api/construction/projects/$project/cost-codes/from-template", ['template_id' => $template['id']], 201)['created']);
        self::assertInvalid($this->callAs('qs', 'POST', "/api/construction/projects/$project/cost-codes/from-template", '{}'));
        self::assertSame(404, $this->callAs('qs', 'POST', "/api/construction/projects/$other/cost-codes/from-template", json_encode(['template_id' => $template['id']])));
        $renamed = $this->call('qs2', 'PUT', '/api/construction/cost-code-templates/'.$template['id'], ['name' => 'Building (2027)', 'lines' => [['code' => '01', 'name' => 'Groundworks']]]);
        self::assertSame(['Building (2027)', 1], [$renamed['name'], count($renamed['lines'])]);
        self::assertSame(['Building (2027)'], array_column($this->call('qs', 'GET', '/api/construction/cost-code-templates'), 'name'));
    }

    public function test_change_orders_priced_like_bill_items_and_the_signed_copy(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $base = "/api/construction/projects/$project/change-orders";
        $lines = [['description' => 'Extra footing', 'unit' => 'm3', 'quantity' => '12.5', 'rate' => '180.00'], ['description' => 'Omit kerb', 'unit' => 'm', 'quantity' => '3.333', 'rate' => '-15.50']];
        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['title' => 'Footings', 'priced_lines' => [['description' => 'x', 'unit' => 'm', 'quantity' => '0', 'rate' => '1.00']]])), 'quantities are positive');
        self::assertInvalid($this->callAs('qs', 'POST', $base, json_encode(['title' => 'Footings', 'priced_lines' => [['description' => '', 'unit' => 'm', 'quantity' => '1', 'rate' => '1.00']]])));
        $order = $this->call('qs', 'POST', $base, ['title' => 'Footings', 'revenue' => '99.00', 'priced_lines' => $lines], 201);
        // 12.5 × 180.00 = 2250.00; 3.333 × -15.50 = -51.6615 → -51.66 (half up on the magnitude); the lines set the price.
        self::assertSame(['2250.00', '-51.66'], array_column($order['priced_lines'], 'amount'));
        self::assertSame(['12.500', '3.333'], array_column($order['priced_lines'], 'quantity'));
        self::assertSame('2198.34', $order['revenue']);
        self::assertSame('150.00', $this->call('qs', 'POST', $base, ['title' => 'Only priced', 'priced_lines' => [['description' => 'Door', 'unit' => 'nr', 'quantity' => '1', 'rate' => '150.00']]], 201)['revenue'], 'no price change needs to be typed');
        $kept = $this->call('qs', 'PUT', '/api/construction/change-orders/'.$order['id'], ['title' => 'Footings and kerb']);
        self::assertSame(['2198.34', 2], [$kept['revenue'], count($kept['priced_lines'])], 'omitting priced_lines keeps them');
        $cleared = $this->call('qs', 'PUT', '/api/construction/change-orders/'.$order['id'], ['title' => 'Footings', 'revenue' => '500.00', 'priced_lines' => []]);
        self::assertSame(['500.00', []], [$cleared['revenue'], $cleared['priced_lines']]);
        $this->call('qs', 'PUT', '/api/construction/change-orders/'.$order['id'], ['title' => 'Footings', 'priced_lines' => $lines]);

        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $signed = '/api/construction/change-orders/'.$order['id'].'/signed-copy';
        self::assertSame(409, $this->upload('qs', $signed, $pdf, 'co-001-signed.pdf'), 'only approved change orders are signed');
        $this->call('qs', 'POST', '/api/construction/change-orders/'.$order['id'].'/submit');
        $this->call('qs2', 'POST', '/api/construction/change-orders/'.$order['id'].'/decision', ['decision' => 'approved']);
        self::assertSame(403, $this->upload('site', $signed, $pdf, 'co-001-signed.pdf'));
        self::assertInvalid($this->upload('qs', $signed, null, 'co-001-signed.pdf'));
        self::assertSame(404, $this->callAs('qs', 'GET', $signed), 'nothing attached yet');
        self::assertSame(200, $this->upload('qs', $signed, $pdf, 'co-001-signed.pdf'), $this->lastBody);
        $attached = $this->json()['signed_copy'];
        self::assertSame(['co-001-signed.pdf', hash('sha256', $pdf), 'qs@example.test'], [$attached['file_name'], $attached['sha256'], $attached['uploaded_by']]);
        self::assertSame(200, $this->callAs('qs', 'GET', $signed), 'the stored copy downloads (its hash is checked above)');
        self::assertSame(403, $this->callAs('site', 'GET', $signed));
        $item = array_values(array_filter($this->call('qs', 'GET', "/api/construction/projects/$project/contract")['items'], static fn (array $item): bool => $item['code'] === 'CO-001'));
        self::assertSame('2198.34', $item[0]['amount'], 'the approved priced total becomes the contract item');
        self::assertSame(200, $this->callAs('qs', 'GET', '/api/construction/change-orders/'.$order['id'].'/pdf'));
        self::assertStringStartsWith('%PDF', $this->lastBody);
    }

    public function test_purchase_orders_on_cost_codes_site_stores_and_stock_transfers(): void
    {
        $this->enable('construction');
        $project = $this->contractProject();
        $code = $this->costCode($project, '03', '5000.00');
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Builders Merchant'], 201)['id'];
        $yard = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'YARD', 'name' => 'Yard'], 201)['id'];
        $site = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'SITE1', 'name' => 'Site store 1'], 201)['id'];
        $product = $this->call('finance', 'POST', '/api/products', ['sku' => 'CEM-25', 'name' => 'Cement 25 kg', 'currency' => 'EUR', 'unit_price' => '12.00'], 201)['id'];

        self::assertSame(403, $this->callAs('inventory', 'PUT', "/api/inventory/warehouses/$site/site", json_encode(['project_id' => $project])), 'administrators mark site stores');
        self::assertSame($project, $this->call('admin', 'PUT', "/api/inventory/warehouses/$site/site", ['project_id' => $project])['site_project_id']);
        $order = fn (): int => $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-11-02', 'items' => [['product_id' => $product, 'quantity' => 10, 'unit_cost' => '10.00']]], 201)['id'];
        $charged = $order();
        $receipt = fn (int $warehouse, int $quantity): string => json_encode(['warehouse_id' => $warehouse, 'received_at' => '2026-11-03', 'items' => [['product_id' => $product, 'quantity' => $quantity]]]);
        self::assertSame(409, $this->callAs('inventory', 'POST', "/api/inventory/purchase-orders/$charged/receipts", $receipt($site, 10)), 'a site store receives only orders charged to its project');

        self::assertSame(403, $this->callAs('inventory', 'PUT', "/api/construction/purchase-orders/$charged/allocation", json_encode(['cost_code_id' => $code])));
        self::assertSame([$project, $code], array_values(array_intersect_key($this->call('qs', 'PUT', "/api/construction/purchase-orders/$charged/allocation", ['cost_code_id' => $code]), ['project_id' => 0, 'cost_code_id' => 0])));
        $row = array_values(array_filter($this->call('qs', 'GET', "/api/construction/projects/$project/cost-report")['rows'], static fn (array $row): bool => $row['cost_code_id'] === $code))[0];
        self::assertSame(['100.00', '0.00'], [$row['committed'], $row['actual_purchases']], 'the order value is committed until billed');
        self::assertSame(201, $this->callAs('inventory', 'POST', "/api/inventory/purchase-orders/$charged/receipts", $receipt($site, 10)), $this->lastBody);

        $other = $this->createClientAndProject()['project'];
        self::assertSame(409, $this->callAs('inventory', 'POST', '/api/inventory/purchase-orders/'.$order().'/receipts', $receipt($site, 1)), 'unallocated orders go to the yard');
        self::assertSame(201, $this->callAs('inventory', 'POST', '/api/inventory/purchase-orders/'.$order().'/receipts', $receipt($yard, 5)));

        // Transfers move stock between the yard and site stores.
        $transfer = ['product_id' => $product, 'from_warehouse_id' => $site, 'to_warehouse_id' => $yard, 'quantity' => 4, 'moved_on' => '2026-11-04'];
        self::assertSame(403, $this->callAs('user', 'POST', '/api/inventory/transfers', json_encode($transfer)));
        self::assertInvalid($this->callAs('inventory', 'POST', '/api/inventory/transfers', json_encode(['to_warehouse_id' => $site] + $transfer)), 'two different warehouses');
        self::assertInvalid($this->callAs('inventory', 'POST', '/api/inventory/transfers', json_encode(['quantity' => 0] + $transfer)));
        self::assertSame(['SITE1', 'YARD', 4], array_values(array_intersect_key($this->call('inventory', 'POST', '/api/inventory/transfers', $transfer, 201), ['from' => 0, 'to' => 0, 'quantity' => 0])));
        $stock = [];
        foreach ($this->call('user', 'GET', '/api/inventory/stock') as $level) {
            $stock[$level['warehouse_code']] = $level['quantity_on_hand'];
        }
        ksort($stock);
        self::assertSame(['SITE1' => 6, 'YARD' => 9], $stock);
        self::assertSame(null, $this->call('admin', 'PUT', "/api/inventory/warehouses/$site/site", [])['site_project_id'], 'the site link can be removed');
        self::assertSame(404, $this->callAs('admin', 'PUT', "/api/inventory/warehouses/$site/site", json_encode(['project_id' => $other + 100])));
    }
}
