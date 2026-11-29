<?php

namespace App\Tests\Functional;

/** Business profiles: administrators switch business-specific configuration on and off, like modules. */
final class BusinessProfileFlowTest extends ApiTestCase
{
    /** @return array<string, array<string, mixed>> */
    private function modules(): array
    {
        self::assertSame(200, $this->callAs('user', 'GET', '/api/settings/modules'), $this->lastBody);

        return array_column($this->json()['modules'], null, 'key');
    }

    /** @return list<string> */
    private function enabled(): array
    {
        return array_keys(array_filter($this->modules(), static fn (array $module): bool => $module['enabled']));
    }

    private function switch(string $key, bool $active, int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs('admin', 'PUT', '/api/settings/business-profiles/'.$key, json_encode(['active' => $active])), $this->lastBody);

        return $this->json();
    }

    private function preview(string $key, bool $active): array
    {
        self::assertSame(200, $this->callAs('admin', 'GET', '/api/settings/business-profiles/'.$key.'/preview?active='.($active ? 'true' : 'false')), $this->lastBody);

        return $this->json();
    }

    public function test_everyone_reads_profiles_and_only_administrators_switch_them(): void
    {
        self::assertSame(200, $this->callAs('user', 'GET', '/api/settings/business-profiles'));
        $profiles = array_column($this->json(), null, 'key');
        self::assertSame(['services', 'wholesale', 'construction', 'ecommerce', 'documents'], array_keys($profiles));
        self::assertSame([false, [], null], [$profiles['construction']['active'], $profiles['construction']['added_modules'], $profiles['construction']['updated_by']]);
        self::assertSame([['module' => 'time_tracking', 'name' => 'missing_time_reminders', 'label' => 'Remind people who logged no time on the previous working day', 'value' => false]], $profiles['construction']['settings']);
        self::assertContains('subcontracting', $profiles['construction']['modules']);
        self::assertSame([], $this->call('user', '/api/settings/modules')['active_profiles'], 'no profile: modules stay exactly as they are');

        self::assertSame(403, $this->callAs('user', 'PUT', '/api/settings/business-profiles/construction', '{"active":true}'));
        self::assertSame(403, $this->callAs('finance', 'GET', '/api/settings/business-profiles/construction/preview?active=true'));
        self::assertSame(404, $this->callAs('admin', 'PUT', '/api/settings/business-profiles/lending', '{"active":true}'));
        self::assertSame(400, $this->callAs('admin', 'PUT', '/api/settings/business-profiles/construction', '{"active":"yes"}'));
        self::assertSame(400, $this->callAs('admin', 'GET', '/api/settings/business-profiles/construction/preview'));
    }

    public function test_switching_on_turns_on_modules_and_applies_settings_nobody_changed(): void
    {
        self::assertSame(404, $this->callAs('admin', 'GET', '/api/construction/portfolio'));
        $before = $this->enabled();
        $preview = $this->preview('construction', true);
        self::assertSame($before, $this->enabled(), 'a preview changes nothing');
        self::assertSame(['construction', 'subcontracting', 'estimating', 'equipment', 'site_safety_quality', 'drawings', 'planning'], array_column($preview['modules_on'], 'key'));
        self::assertSame([['module' => 'time_tracking', 'name' => 'missing_time_reminders', 'from' => true, 'to' => false]], array_map(static fn (array $setting): array => array_diff_key($setting, ['label' => 0]), $preview['settings']));

        $result = $this->switch('construction', true);
        self::assertSame([true, 'admin@example.test'], [$result['profile']['active'], $result['profile']['updated_by']]);
        self::assertSame(array_column($preview['modules_on'], 'key'), $result['profile']['added_modules']);
        self::assertFalse($this->modules()['time_tracking']['settings']['missing_time_reminders']);
        self::assertSame(['construction'], $this->call('user', '/api/settings/modules')['active_profiles']);
        self::assertSame(200, $this->callAs('admin', 'GET', '/api/construction/portfolio'), 'construction routes are open');

        self::assertSame(200, $this->callAs('admin', 'GET', '/api/settings/modules/history'));
        $actors = array_unique(array_column($this->json(), 'actor'));
        self::assertSame(['admin@example.test (profile Construction contractor on)'], array_values($actors), 'module history names the profile');
        self::assertSame([], $this->switch('construction', true)['changes']['modules_on'], 'switching on twice changes nothing');
    }

    public function test_a_setting_an_administrator_changed_is_kept(): void
    {
        foreach ([false, true] as $value) {
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/time_tracking', json_encode(['settings' => ['missing_time_reminders' => $value]])));
        }
        $preview = $this->preview('construction', true);
        self::assertSame([], $preview['settings']);
        self::assertSame([['time_tracking', 'missing_time_reminders', true, false]], array_map(static fn (array $setting): array => [$setting['module'], $setting['name'], $setting['value'], $setting['profile_value']], $preview['settings_kept']));
        $this->switch('construction', true);
        self::assertTrue($this->modules()['time_tracking']['settings']['missing_time_reminders']);
    }

    public function test_switching_off_turns_off_only_what_the_profile_turned_on_and_keeps_data(): void
    {
        // An administrator turned construction on before the profile; that choice stays.
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/construction', '{"enabled":true}'), $this->lastBody);
        $this->switch('construction', true);
        $project = $this->createClientAndProject()['project'];
        self::assertSame(200, $this->callAs('admin', 'PUT', "/api/construction/projects/$project/contract", '{"currency":"EUR","retention_percent":"5"}'), $this->lastBody);

        $preview = $this->preview('construction', false);
        self::assertSame(['subcontracting', 'estimating', 'equipment', 'site_safety_quality', 'drawings', 'planning'], array_column($preview['modules_off'], 'key'));
        self::assertContains('construction', array_column($preview['kept_on'], 'key'));
        $result = $this->switch('construction', false);
        self::assertSame([false, []], [$result['profile']['active'], $result['profile']['added_modules']]);
        self::assertFalse($this->modules()['time_tracking']['settings']['missing_time_reminders'], 'settings are not reverted');
        self::assertFalse($this->modules()['planning']['enabled']);
        self::assertSame(200, $this->callAs('admin', 'GET', "/api/construction/projects/$project/contract"), 'construction itself stays on');

        // Off entirely and back on: the contract is still there.
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/construction', '{"enabled":false}'), $this->lastBody);
        self::assertSame(404, $this->callAs('admin', 'GET', "/api/construction/projects/$project/contract"));
        $this->switch('construction', true);
        self::assertSame(200, $this->callAs('admin', 'GET', "/api/construction/projects/$project/contract"));
        self::assertSame('EUR', $this->json()['currency']);
    }

    public function test_profiles_share_modules_and_hand_them_over_when_one_is_switched_off(): void
    {
        self::assertSame(200, $this->callAs('admin', 'POST', '/api/settings/modules/presets/documents'), $this->lastBody);
        $this->switch('services', true);
        self::assertSame(['clients', 'sales_pipeline', 'projects', 'time_tracking', 'project_operations', 'invoices'], $this->switch('services', true)['profile']['added_modules']);
        $construction = $this->switch('construction', true)['profile']['added_modules'];
        self::assertNotContains('projects', $construction, 'already on through services');
        self::assertSame(['services', 'construction', 'documents'], $this->call('user', '/api/settings/modules')['active_profiles']);

        // Construction needs everything services turned on, so nothing turns off; construction now owns those modules.
        self::assertSame([], array_column($this->preview('services', false)['modules_off'], 'key'));
        $this->switch('services', false);
        self::assertContains('projects', $this->enabled());
        $profiles = array_column($this->call('user', '/api/settings/business-profiles'), null, 'key');
        self::assertContains('projects', $profiles['construction']['added_modules']);

        // Switching construction off returns to the document management set the preset started from (and its profile stays on).
        $this->switch('construction', false);
        self::assertSame(['news', 'organization_structure', 'document_management'], $this->enabled());
        self::assertSame(['documents'], $this->call('user', '/api/settings/modules')['active_profiles']);
    }

    public function test_presets_switch_their_profiles_and_profiles_switch_off_like_hand_made_ones(): void
    {
        self::assertSame(200, $this->callAs('admin', 'POST', '/api/settings/modules/presets/full'), $this->lastBody);
        self::assertSame(['services', 'wholesale', 'construction', 'ecommerce', 'documents'], $this->json()['active_profiles']);
        $profiles = array_column($this->call('user', '/api/settings/business-profiles'), null, 'key');
        self::assertContains('projects', $profiles['services']['added_modules']);
        self::assertNotContains('projects', $profiles['construction']['added_modules'], 'each module is credited to one profile');
        $presets = array_column($this->call('user', '/api/settings/modules')['presets'], null, 'key');
        self::assertSame([['key' => 'construction', 'label' => 'Construction contractor']], $presets['construction']['profiles']);

        // A preset with fewer profiles switches the others off.
        self::assertSame(200, $this->callAs('admin', 'POST', '/api/settings/modules/presets/sales_inventory'), $this->lastBody);
        self::assertSame(['wholesale'], $this->json()['active_profiles']);
        self::assertSame(['clients', 'sales_pipeline', 'sales', 'inventory', 'invoices', 'accounting', 'bank'], $this->enabled());
        $this->switch('wholesale', false);
        self::assertSame([], $this->enabled(), 'everything came from the profile');
    }

    public function test_active_profiles_shape_navigation_wording_and_the_dashboard(): void
    {
        $overview = $this->call('user', '/api/settings/modules');
        self::assertSame(['sections' => [], 'terms' => [], 'dashboard' => ['headline' => null, 'metrics' => []]], $overview['experience']);
        self::assertSame([], $this->call('user', '/api/dashboard/summary')['metrics']);

        $this->switch('wholesale', true);
        $experience = $this->call('user', '/api/settings/modules')['experience'];
        self::assertSame([['Sales', 'Inventory', 'Invoices'], 'Customers'], [$experience['sections'], $experience['terms']['clients']]);
        self::assertSame(201, $this->callAs('admin', 'POST', '/api/inventory/suppliers', '{"code":"SUP","name":"Supplier"}'));
        $supplier = $this->json()['id'];
        self::assertSame(201, $this->callAs('finance', 'POST', '/api/products', '{"sku":"P-1","name":"Widget","currency":"EUR","unit_price":"5.00"}'));
        $product = $this->json()['id'];
        self::assertSame(201, $this->callAs('inventory', 'POST', '/api/inventory/purchase-orders', json_encode(['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-11-02', 'items' => [['product_id' => $product, 'quantity' => 2, 'unit_cost' => '3.00']]])), $this->lastBody);
        $metrics = array_column($this->call('user', '/api/dashboard/summary')['metrics'], 'value', 'key');
        self::assertSame(['open_sales_orders' => 0, 'purchase_orders_awaiting_delivery' => 1], $metrics);

        // Figures of a module the user cannot open are left out.
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/inventory', '{"allowed_roles":["ROLE_INVENTORY"]}'), $this->lastBody);
        self::assertSame(['open_sales_orders'], array_column($this->call('user', '/api/dashboard/summary')['metrics'], 'key'));
        self::assertSame(['open_sales_orders', 'purchase_orders_awaiting_delivery'], array_column($this->call('inventory', '/api/dashboard/summary')['metrics'], 'key'));
    }

    /** @return array<mixed> */
    private function call(string $as, string $uri): array
    {
        self::assertSame(200, $this->callAs($as, 'GET', $uri), $this->lastBody);

        return $this->json();
    }
}
