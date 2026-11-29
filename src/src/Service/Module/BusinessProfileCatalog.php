<?php

namespace App\Service\Module;

/**
 * Business profiles: the business-specific configuration of an installation, grouped by type of business. A profile
 * names the modules that business needs (their dependencies are added when it is switched on) and module settings
 * that suit it. Administrators switch profiles on and off independently, so one installation can combine several
 * (for example construction and wholesale). Profiles never hold data of their own.
 */
final class BusinessProfileCatalog
{
    /** Navigation sections a profile may put first (the sidebar sections of the frontend). */
    public const SECTIONS = ['News', 'Clients', 'Deals', 'Projects', 'Project Management', 'Construction', 'Estimating', 'Equipment', 'E-commerce', 'Fulfilment', 'Tasks', 'Timesheet', 'Time Report', 'Sales', 'Inventory', 'Operations', 'Invoices', 'Finance', 'Bank', 'Documents', 'Organization'];

    /** Words a profile may change, with the default wording. */
    public const TERMS = ['client' => 'Client', 'clients' => 'Clients', 'deal' => 'Deal', 'deals' => 'Deals'];

    /** Dashboard figures a profile may add, with the module whose data they count. */
    public const METRICS = [
        'open_sales_orders' => ['label' => 'Open sales orders', 'module' => 'sales'],
        'purchase_orders_awaiting_delivery' => ['label' => 'Purchase orders awaiting delivery', 'module' => 'inventory'],
        'open_rfis' => ['label' => 'Open RFIs', 'module' => 'construction'],
        'open_punch_items' => ['label' => 'Open defects', 'module' => 'construction'],
        'online_orders_awaiting_payment' => ['label' => 'Online orders awaiting payment', 'module' => 'ecommerce'],
        'online_orders_to_ship' => ['label' => 'Paid online orders to ship', 'module' => 'ecommerce'],
    ];

    /**
     * Ready-made combinations of profiles. Applying one switches exactly these profiles on (the others off) and their
     * modules on (every other module off), so a preset is the same as switching its profiles on from nothing.
     *
     * @var array<string, array{label: string, profiles: list<string>}>
     */
    public const PRESETS = [
        'full' => ['label' => 'Everything', 'profiles' => ['services', 'wholesale', 'construction', 'ecommerce', 'documents']],
        'projects_invoicing' => ['label' => 'Projects and invoicing', 'profiles' => ['services']],
        'sales_inventory' => ['label' => 'Sales and inventory', 'profiles' => ['wholesale']],
        'documents' => ['label' => 'Document management only', 'profiles' => ['documents']],
        'construction' => ['label' => 'Construction contractor', 'profiles' => ['construction']],
        'ecommerce' => ['label' => 'Online shop', 'profiles' => ['ecommerce']],
    ];

    /**
     * sections: navigation sections shown first while the profile is on; terms: wording (see TERMS); dashboard: the
     * headline and figures (see METRICS) it adds.
     *
     * @var array<string, array{label: string, description: string, modules: list<string>, settings?: array<string, array<string, int|bool>>, sections: list<string>, terms?: array<string, string>, dashboard: array{headline: string, metrics: list<string>}}>
     */
    public const PROFILES = [
        'services' => [
            'label' => 'Services and projects',
            'description' => 'Client work run as projects: deals, projects and tasks, time tracking with approval, project expenses and profitability, and invoicing.',
            'modules' => ['clients', 'news', 'sales_pipeline', 'projects', 'time_tracking', 'project_operations', 'invoices'],
            'sections' => ['Projects', 'Project Management', 'Timesheet', 'Invoices'],
            'dashboard' => ['headline' => 'Your clients and projects, in focus.', 'metrics' => []],
        ],
        'wholesale' => [
            'label' => 'Wholesale and inventory',
            'description' => 'Selling stocked goods to business customers: product catalog, quotes and sales orders, warehouses, purchasing and receipts, stock valuation, invoicing, accounting and bank.',
            'modules' => ['clients', 'sales_pipeline', 'sales', 'inventory', 'invoices', 'accounting', 'bank'],
            'sections' => ['Sales', 'Inventory', 'Invoices'],
            'terms' => ['client' => 'Customer', 'clients' => 'Customers'],
            'dashboard' => ['headline' => 'Orders, stock and customers at a glance.', 'metrics' => ['open_sales_orders', 'purchase_orders_awaiting_delivery']],
        ],
        'construction' => [
            'label' => 'Construction contractor',
            'description' => 'A general contractor from tender to handover: estimating, contracts and cost codes, change orders, progress billing with retention, subcontracts, site operations, equipment, safety and quality, drawings and planning.',
            'modules' => ['clients', 'news', 'sales_pipeline', 'projects', 'time_tracking', 'project_operations', 'sales', 'inventory', 'invoices', 'accounting', 'bank', 'construction', 'subcontracting', 'estimating', 'equipment', 'site_safety_quality', 'drawings', 'planning'],
            // Site workers' hours are recorded on crew sheets by the site manager, so daily "no time logged" reminders are noise.
            'settings' => ['time_tracking' => ['missing_time_reminders' => false]],
            'sections' => ['Construction', 'Projects', 'Estimating', 'Equipment'],
            'dashboard' => ['headline' => 'Your projects and sites at a glance.', 'metrics' => ['open_rfis', 'open_punch_items']],
        ],
        'ecommerce' => [
            'label' => 'E-commerce',
            'description' => 'Selling online through the own webshop, shop platforms and marketplaces: channels and channel prices, online orders with stock reservation and payment, fulfilment from the warehouse, invoicing, accounting and bank.',
            'modules' => ['clients', 'sales', 'inventory', 'invoices', 'accounting', 'bank', 'ecommerce', 'promotions', 'payments', 'fulfilment'],
            'sections' => ['E-commerce', 'Fulfilment', 'Sales', 'Inventory'],
            'dashboard' => ['headline' => 'Your online orders and stock, in focus.', 'metrics' => ['online_orders_awaiting_payment', 'online_orders_to_ship']],
        ],
        'documents' => [
            'label' => 'Document management',
            'description' => 'Registered documents with approval routes, acknowledgements and records management, on the organization structure.',
            'modules' => ['news', 'organization_structure', 'document_management'],
            'sections' => ['Documents', 'Organization'],
            'dashboard' => ['headline' => 'Your documents and acknowledgements, in focus.', 'metrics' => []],
        ],
    ];

    public static function exists(string $key): bool
    {
        return isset(self::PROFILES[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::PROFILES);
    }

    /**
     * Modules of a preset: what its profiles need, in catalog order.
     *
     * @return list<string>
     */
    public static function presetModules(string $preset): array
    {
        $modules = [];
        foreach (self::PRESETS[$preset]['profiles'] ?? [] as $profile) {
            array_push($modules, ...self::modulesWithDependencies($profile));
        }

        return array_values(array_intersect(ModuleCatalog::keys(), $modules));
    }

    /**
     * What the active profiles change in the user interface, combined. Sections come in profile order without
     * repeats. A term applies only when every active profile that sets it agrees, so combined profiles never fight over
     * a word. The headline is the profile's own only when exactly one active profile is on; figures are combined.
     *
     * @param list<string> $active
     * @param array<string, array<string, mixed>> $profiles the catalog (other definitions only in tests)
     * @return array{sections: list<string>, terms: array<string, string>, dashboard: array{headline: ?string, metrics: list<string>}}
     */
    public static function experience(array $active, array $profiles = self::PROFILES): array
    {
        $active = array_values(array_filter(array_keys($profiles), static fn (string $key): bool => in_array($key, $active, true)));
        $sections = [];
        $metrics = [];
        $proposed = [];
        foreach ($active as $key) {
            $profile = $profiles[$key];
            array_push($sections, ...$profile['sections']);
            array_push($metrics, ...$profile['dashboard']['metrics']);
            foreach ($profile['terms'] ?? [] as $term => $word) {
                $proposed[$term][] = $word;
            }
        }
        $terms = [];
        foreach ($proposed as $term => $words) {
            if (count(array_unique($words)) === 1) {
                $terms[$term] = $words[0];
            }
        }

        return [
            'sections' => array_values(array_unique($sections)),
            'terms' => $terms,
            'dashboard' => ['headline' => count($active) === 1 ? $profiles[$active[0]]['dashboard']['headline'] : null, 'metrics' => array_values(array_unique($metrics))],
        ];
    }

    /**
     * The profile's modules with every module they need, in catalog order.
     *
     * @return list<string>
     */
    public static function modulesWithDependencies(string $key): array
    {
        $needed = [];
        $pending = self::PROFILES[$key]['modules'] ?? [];
        while ($pending !== []) {
            $module = array_pop($pending);
            if (isset($needed[$module])) {
                continue;
            }
            $needed[$module] = true;
            array_push($pending, ...ModuleCatalog::MODULES[$module]['requires']);
        }

        return array_values(array_filter(ModuleCatalog::keys(), static fn (string $module): bool => isset($needed[$module])));
    }
}
