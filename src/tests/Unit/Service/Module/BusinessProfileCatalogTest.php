<?php

namespace App\Tests\Unit\Service\Module;

use App\Service\Module\BusinessProfileCatalog;
use App\Service\Module\ModuleCatalog;
use PHPUnit\Framework\TestCase;

/** Pins the business profile catalog: known modules, valid settings, and dependencies resolved. */
final class BusinessProfileCatalogTest extends TestCase
{
    public function test_profiles_name_known_modules_and_valid_settings(): void
    {
        self::assertSame(['services', 'wholesale', 'construction', 'ecommerce', 'documents'], BusinessProfileCatalog::keys());
        foreach (BusinessProfileCatalog::PROFILES as $key => $profile) {
            self::assertMatchesRegularExpression('/^[a-z_]{1,40}$/', $key);
            self::assertNotSame('', $profile['label']);
            self::assertNotSame([], $profile['modules'], $key);
            foreach ($profile['modules'] as $module) {
                self::assertTrue(ModuleCatalog::exists($module), sprintf('%s names unknown module %s', $key, $module));
            }
            foreach ($profile['settings'] ?? [] as $module => $values) {
                self::assertContains($module, BusinessProfileCatalog::modulesWithDependencies($key), sprintf('%s sets %s without using it', $key, $module));
                foreach ($values as $name => $value) {
                    $definition = ModuleCatalog::SETTINGS[$module][$name] ?? null;
                    self::assertNotNull($definition, sprintf('%s sets unknown setting %s.%s', $key, $module, $name));
                    if ($definition['type'] === 'bool') {
                        self::assertIsBool($value);
                    } else {
                        self::assertIsInt($value);
                        self::assertGreaterThanOrEqual($definition['min'], $value);
                        self::assertLessThanOrEqual($definition['max'], $value);
                    }
                }
            }
        }
    }

    public function test_modules_with_dependencies_include_every_requirement_in_catalog_order(): void
    {
        // Documents needs nothing else; construction pulls in what its modules require.
        self::assertSame(['news', 'organization_structure', 'document_management'], BusinessProfileCatalog::modulesWithDependencies('documents'));
        foreach (BusinessProfileCatalog::keys() as $key) {
            $modules = BusinessProfileCatalog::modulesWithDependencies($key);
            foreach ($modules as $module) {
                foreach (ModuleCatalog::MODULES[$module]['requires'] as $required) {
                    self::assertContains($required, $modules, sprintf('%s: %s needs %s', $key, $module, $required));
                }
            }
            self::assertSame(array_values(array_intersect(ModuleCatalog::keys(), $modules)), $modules, 'catalog order');
        }
        self::assertSame([], BusinessProfileCatalog::modulesWithDependencies('unknown'));
    }

    public function test_sections_terms_and_metrics_are_known_and_metrics_count_the_profiles_own_modules(): void
    {
        foreach (BusinessProfileCatalog::PROFILES as $key => $profile) {
            self::assertSame([], array_diff($profile['sections'], BusinessProfileCatalog::SECTIONS), $key);
            self::assertSame([], array_diff_key($profile['terms'] ?? [], BusinessProfileCatalog::TERMS), $key);
            foreach ($profile['dashboard']['metrics'] as $metric) {
                self::assertArrayHasKey($metric, BusinessProfileCatalog::METRICS, $key);
                self::assertContains(BusinessProfileCatalog::METRICS[$metric]['module'], BusinessProfileCatalog::modulesWithDependencies($key), sprintf('%s shows %s without its module', $key, $metric));
            }
            self::assertNotSame('', $profile['dashboard']['headline']);
        }
        foreach (BusinessProfileCatalog::PRESETS as $name => $preset) {
            self::assertNotSame([], $preset['profiles'], $name);
            self::assertSame([], array_diff($preset['profiles'], BusinessProfileCatalog::keys()), $name);
        }
    }

    public function test_the_experience_combines_active_profiles(): void
    {
        self::assertSame(['sections' => [], 'terms' => [], 'dashboard' => ['headline' => null, 'metrics' => []]], BusinessProfileCatalog::experience([]));
        $wholesale = BusinessProfileCatalog::experience(['wholesale']);
        self::assertSame(['Sales', 'Inventory', 'Invoices'], $wholesale['sections']);
        self::assertSame(['client' => 'Customer', 'clients' => 'Customers'], $wholesale['terms']);
        self::assertSame('Orders, stock and customers at a glance.', $wholesale['dashboard']['headline']);

        // Catalog order, no repeated sections, figures combined, and no headline once several profiles are on.
        $combined = BusinessProfileCatalog::experience(['construction', 'wholesale']);
        self::assertSame(['Sales', 'Inventory', 'Invoices', 'Construction', 'Projects', 'Estimating', 'Equipment'], $combined['sections']);
        self::assertSame(['open_sales_orders', 'purchase_orders_awaiting_delivery', 'open_rfis', 'open_punch_items'], $combined['dashboard']['metrics']);
        self::assertNull($combined['dashboard']['headline']);
        self::assertSame(['client' => 'Customer', 'clients' => 'Customers'], $combined['terms'], 'a profile without the term does not object');

        $profile = static fn (array $terms): array => ['sections' => [], 'terms' => $terms, 'dashboard' => ['headline' => 'h', 'metrics' => []]];
        $profiles = ['a' => $profile(['clients' => 'Customers', 'deals' => 'Tenders']), 'b' => $profile(['clients' => 'Patients', 'deals' => 'Tenders'])];
        self::assertSame(['deals' => 'Tenders'], BusinessProfileCatalog::experience(['a', 'b'], $profiles)['terms'], 'disagreeing profiles fall back to the default word');
    }
}
