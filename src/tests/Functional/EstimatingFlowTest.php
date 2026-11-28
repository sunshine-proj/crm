<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Cost database, bills of quantities with build-ups and markups, versions, CSV, tenders and conversion into a contract. */
final class EstimatingFlowTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        foreach (['estimator' => ['ROLE_ESTIMATOR'], 'qs' => ['ROLE_QUANTITY_SURVEYOR']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@example.test')->setPasswordHash('x')->setRoles($roles);
            $entityManager->persist($user);
            $this->users[$name] = $user;
        }
        $entityManager->flush();
        foreach (['construction', 'estimating'] as $module) {
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/'.$module, '{"enabled":true}'), $this->lastBody);
        }
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    /** @return array{client: int, deal: int} */
    private function deal(): array
    {
        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Harbour Ltd', 'notes' => 'n'], 201)['id'];
        $deal = $this->call('user', 'POST', '/api/deals', ['client_id' => $client, 'title' => 'Harbour offices', 'amount' => '200000.00', 'currency' => 'EUR'], 201)['id'];

        return ['client' => $client, 'deal' => $deal];
    }

    public function test_cost_database_keeps_price_history_and_validates(): void
    {
        self::assertSame(403, $this->callAs('user', 'GET', '/api/estimating/resources'));
        self::assertSame(403, $this->callAs('qs', 'POST', '/api/estimating/resources', '{}'));
        self::assertInvalid($this->callAs('estimator', 'POST', '/api/estimating/resources', json_encode(['code' => 'C30', 'name' => 'Concrete', 'kind' => 'stone', 'unit' => 'm3', 'unit_price' => '95.00', 'currency' => 'EUR', 'price_date' => '2026-11-01'])));
        self::assertInvalid($this->callAs('estimator', 'POST', '/api/estimating/resources', json_encode(['code' => 'C30', 'name' => 'Concrete', 'kind' => 'material', 'unit' => 'm3', 'unit_price' => '95.00', 'currency' => 'EUR', 'price_date' => '2026-11-01', 'wastage_percent' => '101'])));
        $resource = $this->call('estimator', 'POST', '/api/estimating/resources', ['code' => 'C30', 'name' => 'Concrete C30/37', 'kind' => 'material', 'unit' => 'm3', 'unit_price' => '95.00', 'currency' => 'EUR', 'wastage_percent' => '3', 'price_date' => '2026-11-01'], 201);
        self::assertSame(['95.00', '3.00', true], [$resource['unit_price'], $resource['wastage_percent'], $resource['active']]);
        self::assertSame(409, $this->callAs('estimator', 'POST', '/api/estimating/resources', json_encode(['code' => 'C30', 'name' => 'Again', 'kind' => 'material', 'unit' => 'm3', 'unit_price' => '1.00', 'currency' => 'EUR', 'price_date' => '2026-11-01'])));
        $uri = '/api/estimating/resources/'.$resource['id'];
        $this->call('estimator', 'PUT', $uri, ['name' => 'Concrete C30/37 ready-mix']);
        $this->call('estimator', 'PUT', $uri, ['unit_price' => '98.50', 'price_date' => '2026-12-01']);
        self::assertSame(['98.50', '95.00'], array_column($this->call('estimator', 'GET', $uri.'/prices'), 'unit_price'), 'one history row per price change, newest first');
        $this->call('estimator', 'PUT', $uri, ['active' => false]);
        self::assertSame([], $this->call('estimator', 'GET', '/api/estimating/resources'));
        self::assertCount(1, $this->call('estimator', 'GET', '/api/estimating/resources?include_inactive=1&kind=material'));
        self::assertInvalid($this->callAs('estimator', 'GET', '/api/estimating/resources?kind=stone'));
        self::assertSame(404, $this->callAs('estimator', 'PUT', '/api/estimating/resources/999', '{}'));
    }

    public function test_estimate_versions_markups_csv_tender_and_conversion(): void
    {
        $ids = $this->deal();
        $concrete = $this->call('estimator', 'POST', '/api/estimating/resources', ['code' => 'C30', 'name' => 'Concrete', 'kind' => 'material', 'unit' => 'm3', 'unit_price' => '95.00', 'currency' => 'EUR', 'wastage_percent' => '3', 'price_date' => '2026-11-01'], 201)['id'];
        $labour = $this->call('estimator', 'POST', '/api/estimating/resources', ['code' => 'LAB', 'name' => 'Labourer', 'kind' => 'labour', 'unit' => 'h', 'unit_price' => '40.00', 'currency' => 'EUR', 'price_date' => '2026-11-01'], 201)['id'];
        $usd = $this->call('estimator', 'POST', '/api/estimating/resources', ['code' => 'IMP', 'name' => 'Imported', 'kind' => 'material', 'unit' => 'nr', 'unit_price' => '1.00', 'currency' => 'USD', 'price_date' => '2026-11-01'], 201)['id'];

        $deal = $ids['deal'];
        $v1 = $this->call('estimator', 'POST', "/api/estimating/deals/$deal/estimates", ['title' => 'Harbour offices tender', 'currency' => 'EUR', 'markups' => ['overhead' => '10', 'contingency' => '5', 'risk' => '0', 'profit' => '8']], 201);
        self::assertSame([1, 'draft'], [$v1['version'], $v1['status']]);
        $this->call('estimator', 'PUT', '/api/estimating/estimates/'.$v1['id'], ['markups' => ['overhead' => '10', 'contingency' => '5', 'risk' => '0', 'profit' => '8']]);
        $estimate = $this->call('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/sections', ['code' => 'A', 'title' => 'Substructure'], 201);
        $section = $estimate['sections'][0]['id'];
        self::assertSame(409, $this->callAs('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/sections', '{"code":"A","title":"Again"}'));
        self::assertInvalid($this->callAs('estimator', 'POST', "/api/estimating/sections/$section/items", json_encode(['code' => '1', 'description' => 'x', 'unit' => 'm3', 'quantity' => '1', 'cost_code' => '01', 'build_up' => [['resource_id' => $usd, 'quantity_per_unit' => '1']]])), 'resources must be in the estimate currency');
        self::assertInvalid($this->callAs('estimator', 'POST', "/api/estimating/sections/$section/items", json_encode(['code' => '1', 'description' => 'x', 'unit' => 'm3', 'quantity' => '1.0005', 'cost_code' => '01', 'rate' => '1.00'])));
        self::assertInvalid($this->callAs('estimator', 'POST', "/api/estimating/sections/$section/items", json_encode(['code' => '1', 'description' => 'x', 'unit' => 'm3', 'quantity' => '1', 'cost_code' => '01'])), 'needs a rate or a build-up');
        $this->call('estimator', 'POST', "/api/estimating/sections/$section/items", ['code' => '1', 'description' => 'Concrete to slabs', 'unit' => 'm3', 'quantity' => '12.5', 'cost_code' => '01', 'build_up' => [['resource_id' => $concrete, 'quantity_per_unit' => '1'], ['resource_id' => $labour, 'quantity_per_unit' => '1.5']]], 201);
        $estimate = $this->call('estimator', 'POST', "/api/estimating/sections/$section/items", ['code' => '2', 'description' => 'Formwork', 'unit' => 'm2', 'quantity' => '40', 'cost_code' => '01', 'rate' => '33.33'], 201);
        // Same numbers as EstimateCalculatorTest: cost 3306.33, price 4106.46 (3306.33 + 330.63 + 165.32 + 304.18) with 10% + 5% on cost and 8% profit.
        self::assertSame(['157.85', '1973.13', 'build_up'], [$estimate['sections'][0]['items'][0]['unit_rate'], $estimate['sections'][0]['items'][0]['cost'], $estimate['sections'][0]['items'][0]['rate_mode']]);
        self::assertSame(['3306.33', '4106.46'], [$estimate['totals']['cost'], $estimate['totals']['price']]);

        // CSV import adds a section of hand-priced items; export protects formula-like cells.
        $csv = "section_code,section_title,item_code,description,unit,quantity,rate,cost_code\nB,Superstructure,1,=SUM(A1),m2,100,50.00,02\nB,Superstructure,2,Steel,t,2.5,1200.00,02\n";
        self::assertInvalid($this->callAs('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/import', json_encode(['csv' => "code,qty\n1,2"])));
        self::assertInvalid($this->callAs('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/import', json_encode(['csv' => "section_code,section_title,item_code,description,unit,quantity,rate,cost_code\nC,Roof,1,Tiles,m2,ten,5.00,03"])));
        self::assertCount(1, $this->call('estimator', 'GET', '/api/estimating/estimates/'.$v1['id'])['sections'], 'a failed import adds nothing');
        $imported = $this->call('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/import', ['csv' => $csv]);
        self::assertSame([2, 2, '8000.00'], [$imported['imported'], count($imported['sections']), $imported['sections'][1]['cost']]);
        self::assertSame(200, $this->callAs('estimator', 'GET', '/api/estimating/estimates/'.$v1['id'].'/export'));
        self::assertStringContainsString("B,Superstructure,1,'=SUM(A1),m2,100.000,50.00,02,5000.00,", $this->lastBody);

        // Section with its own (zero) markups, then a new version and a comparison.
        $superstructure = $imported['sections'][1]['id'];
        $own = $this->call('estimator', 'PUT', "/api/estimating/sections/$superstructure", ['markups' => ['overhead' => '0', 'contingency' => '0', 'risk' => '0', 'profit' => '0']]);
        self::assertSame([true, '8000.00'], [$own['sections'][1]['own_markups'], $own['sections'][1]['price']]);
        $this->call('estimator', 'PUT', "/api/estimating/sections/$superstructure", ['inherit_markups' => true]);
        $this->call('estimator', 'POST', '/api/estimating/estimates/'.$v1['id'].'/finalize');
        self::assertSame(409, $this->callAs('estimator', 'POST', "/api/estimating/sections/$section/items", json_encode(['code' => '9', 'description' => 'x', 'unit' => 'nr', 'quantity' => '1', 'cost_code' => '01', 'rate' => '1.00'])), 'a final estimate is frozen');
        $v2 = $this->call('estimator', 'POST', "/api/estimating/deals/$deal/estimates", ['based_on_id' => $v1['id']], 201);
        self::assertSame([2, 'draft', $v1['id'], 2], [$v2['version'], $v2['status'], $v2['based_on_id'], count($v2['sections'])]);
        self::assertSame('superseded', $this->call('estimator', 'GET', '/api/estimating/estimates/'.$v1['id'])['status']);
        $steel = $v2['sections'][1]['items'][1]['id'];
        $this->call('estimator', 'PUT', "/api/estimating/items/$steel", ['quantity' => '3']);
        $formwork = $v2['sections'][0]['items'][1]['id'];
        $this->call('estimator', 'DELETE', "/api/estimating/items/$formwork");
        $diff = $this->call('estimator', 'GET', '/api/estimating/estimates/'.$v1['id'].'/compare/'.$v2['id']);
        self::assertSame([['A/2', 'removed'], ['B/2', 'changed']], array_map(static fn (array $row): array => [$row['key'], $row['change']], $diff['rows']));
        self::assertSame(['2.500', '3.000'], [$diff['rows'][1]['quantity_before'], $diff['rows'][1]['quantity_after']]);

        // Tender: plan, submit the final version, win.
        $tenderUri = "/api/estimating/deals/$deal/tender";
        self::assertSame(404, $this->callAs('estimator', 'GET', $tenderUri));
        self::assertInvalid($this->callAs('estimator', 'PUT', $tenderUri, '{"currency":"EUR","submission_deadline":"2026-12-15","bid_bond":"5000.00"}'), 'a bid bond needs an expiry');
        $tender = $this->call('estimator', 'PUT', $tenderUri, ['currency' => 'EUR', 'submission_deadline' => '2026-12-15', 'bid_bond' => '5000.00', 'bid_bond_expiry' => '2027-03-15']);
        self::assertSame(['pending', '5000.00'], [$tender['result'], $tender['bid_bond']]);
        self::assertSame(409, $this->callAs('estimator', 'POST', "$tenderUri/submit", json_encode(['estimate_id' => $v2['id']])), 'only final estimates are submitted');
        self::assertSame(409, $this->callAs('estimator', 'POST', "$tenderUri/result", '{"result":"won"}'), 'not submitted yet');
        $this->call('estimator', 'POST', '/api/estimating/estimates/'.$v2['id'].'/finalize');
        $v2priced = $this->call('estimator', 'GET', '/api/estimating/estimates/'.$v2['id']);
        $submitted = $this->call('estimator', 'POST', "$tenderUri/submit", ['estimate_id' => $v2['id']]);
        self::assertSame($v2priced['totals']['price'], $submitted['submitted_price']);
        self::assertSame(409, $this->callAs('estimator', 'POST', '/api/estimating/estimates/'.$v2['id'].'/reopen'), 'a submitted estimate stays as submitted');
        self::assertInvalid($this->callAs('estimator', 'POST', "$tenderUri/result", '{"result":"lost"}'), 'a loss needs a reason');
        self::assertSame('won', $this->call('estimator', 'POST', "$tenderUri/result", ['result' => 'won'])['result']);
        self::assertSame(409, $this->callAs('estimator', 'POST', "$tenderUri/result", '{"result":"lost","reason":"x"}'));
        self::assertCount(1, $this->call('estimator', 'GET', '/api/estimating/tenders'));

        // Conversion into the contract of a project of the same client.
        $project = $this->call('user', 'POST', '/api/projects', ['title' => 'Harbour offices', 'description' => 'd', 'client_id' => $ids['client'], 'status' => 'active'], 201)['id'];
        self::assertSame(404, $this->callAs('qs', 'POST', "/api/construction/projects/$project/import-estimate", json_encode(['estimate_id' => $v2['id']])), 'the project needs a contract first');
        $this->call('qs', 'PUT', "/api/construction/projects/$project/contract", ['currency' => 'EUR']);
        self::assertSame(403, $this->callAs('estimator', 'POST', "/api/construction/projects/$project/import-estimate", json_encode(['estimate_id' => $v2['id']])), 'conversion is quantity-surveyor work');
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/import-estimate", json_encode(['estimate_id' => $v1['id']])), 'only the submitted estimate of the won tender');
        self::assertSame([[$v2['id'], 2]], array_map(static fn (array $row): array => [$row['estimate_id'], $row['version']], $this->call('qs', 'GET', "/api/construction/projects/$project/importable-estimates")));
        $converted = $this->call('qs', 'POST', "/api/construction/projects/$project/import-estimate", ['estimate_id' => $v2['id']], 201);
        self::assertSame([3, 2], [$converted['items'], $converted['cost_codes']]);
        $contract = $this->call('qs', 'GET', "/api/construction/projects/$project/contract");
        self::assertSame(['A.1', 'B.1', 'B.2'], array_column($contract['items'], 'code'));
        self::assertSame($v2priced['totals']['price'], $contract['contract_value'], 'the contract value is the tender price');
        $codes = $this->call('qs', 'GET', "/api/construction/projects/$project/cost-codes");
        self::assertSame([['01', '1973.13'], ['02', '8600.00']], array_map(static fn (array $code): array => [$code['code'], $code['budget']], $codes), 'budgets are the estimated cost per cost code');
        self::assertSame([], $this->call('qs', 'GET', "/api/construction/projects/$project/importable-estimates"));
        self::assertSame(['converted', $project], [$this->call('estimator', 'GET', '/api/estimating/estimates/'.$v2['id'])['status'], $this->json()['converted_to_project_id']]);
        self::assertSame(409, $this->callAs('qs', 'POST', "/api/construction/projects/$project/import-estimate", json_encode(['estimate_id' => $v2['id']])));
    }
}
