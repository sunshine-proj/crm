<?php

namespace App\Service\Module;

/**
 * The functional modules an administrator can switch on or off for this installation, which API routes and
 * scheduled jobs belong to them, what they depend on, and the settings they expose. Core routes (sign-in, users,
 * notes, notifications, history, dashboard, organization settings and modules) are never switched off.
 *
 * Routes are assigned by route-name prefix (longest match wins); ROUTE_REQUIREMENTS adds modules a single route
 * also needs, for example creating an invoice from approved time needs both invoices and time tracking.
 */
final class ModuleCatalog
{
    /**
     * Modules switch on by default unless `default_enabled` is false: modules added after an installation went live
     * (construction, subcontracting) stay off until an administrator turns them on.
     *
     * @var array<string, array{label: string, description: string, requires: list<string>, route_prefixes: list<string>, default_enabled?: bool}>
     */
    public const MODULES = [
        'clients' => [
            'label' => 'Clients', 'description' => 'Client records, contacts and the client activity timeline.',
            'requires' => [], 'route_prefixes' => ['api_clients_', 'api_client_contacts_', 'api_client_activities_'],
        ],
        'news' => [
            'label' => 'News', 'description' => 'Internal news items on the dashboard.',
            'requires' => [], 'route_prefixes' => ['api_news_'],
        ],
        'sales_pipeline' => [
            'label' => 'Deals', 'description' => 'Sales pipeline: deals, stages and win/loss reasons.',
            'requires' => ['clients'], 'route_prefixes' => ['api_deals_'],
        ],
        'projects' => [
            'label' => 'Project management', 'description' => 'Projects, milestones, tasks, the timetable and the task board.',
            'requires' => ['clients'], 'route_prefixes' => ['api_projects_', 'api_tasks_'],
        ],
        'time_tracking' => [
            'label' => 'Time tracking', 'description' => 'Time entries and approval, timesheet, task timer, time report and workload.',
            'requires' => ['projects'], 'route_prefixes' => ['api_operations_time_', 'api_operations_user_cost_rate'],
        ],
        'project_operations' => [
            'label' => 'Project expenses', 'description' => 'Project expenses and reimbursements, project documents and profitability.',
            'requires' => ['projects'], 'route_prefixes' => ['api_operations_expense', 'api_operations_documents_', 'api_operations_project_profitability'],
        ],
        'sales' => [
            'label' => 'Sales', 'description' => 'Product catalog, quotes, sales orders and shipments.',
            'requires' => ['clients'], 'route_prefixes' => ['api_sales_products_', 'api_sales_quotes_', 'api_sales_orders_', 'api_sales_shipments_'],
        ],
        'inventory' => [
            'label' => 'Inventory and procurement', 'description' => 'Warehouses, suppliers, purchase orders and approval, receipts, stock, dispatch, returns and valuation.',
            'requires' => ['sales'], 'route_prefixes' => ['api_inventory_', 'api_purchasing_'],
        ],
        'invoices' => [
            'label' => 'Invoices', 'description' => 'Customer invoices, PDFs, credit notes and payments.',
            'requires' => ['clients'], 'route_prefixes' => ['api_invoices_', 'api_credit_notes_', 'api_sales_payments_'],
        ],
        'accounting' => [
            'label' => 'Accounting', 'description' => 'Ledger, fiscal periods, journals, payables, tax, jurisdiction rules, statements and reconciliation; automatic postings.',
            'requires' => [], 'route_prefixes' => ['api_finance_', 'api_jurisdiction_'],
        ],
        'bank' => [
            'label' => 'Bank', 'description' => 'Bank accounts linked to ledger accounts, statement import and matching to receipts and payments.',
            'requires' => ['invoices', 'accounting'], 'route_prefixes' => ['api_bank_'],
        ],
        'organization_structure' => [
            'label' => 'Organization structure', 'description' => 'Units, positions, employments, reporting lines and deputies.',
            'requires' => [], 'route_prefixes' => ['api_org_', 'api_delegations_'],
        ],
        'document_management' => [
            'label' => 'Document management', 'description' => 'Document registry, approval routes, acknowledgements and records management.',
            'requires' => ['organization_structure'], 'route_prefixes' => ['api_dms_'],
        ],
        'construction' => [
            'label' => 'Construction', 'description' => 'Construction contracts and cost codes, cost control and forecast, change orders, progress billing with retention, and the site diary.',
            'requires' => ['projects', 'invoices'], 'route_prefixes' => ['api_construction_'], 'default_enabled' => false,
        ],
        'subcontracting' => [
            'label' => 'Subcontracting', 'description' => 'Subcontract agreements with suppliers, committed cost, and subcontractor claims with site verification, approval and retention.',
            'requires' => ['construction', 'inventory'], 'route_prefixes' => ['api_subcontracts_'], 'default_enabled' => false,
        ],
        'estimating' => [
            'label' => 'Estimating and tendering', 'description' => 'Cost database, priced bills of quantities with build-ups, markups and versions, CSV import and export, tenders on deals, and won estimates turned into contracts.',
            'requires' => ['construction', 'sales_pipeline'], 'route_prefixes' => ['api_estimating_'], 'default_enabled' => false,
        ],
        'equipment' => [
            'label' => 'Equipment and plant', 'description' => 'Equipment register (owned and hired), assignments to projects, hours meters, service and inspection dates, usage charged to projects, running costs and off-hire reminders.',
            'requires' => ['projects', 'inventory'], 'route_prefixes' => ['api_equipment_'], 'default_enabled' => false,
        ],
        'site_safety_quality' => [
            'label' => 'Safety and quality', 'description' => 'Site inductions, toolbox talks and permits to work, incidents and near misses with corrective actions, safety and quality inspection checklists, and project safety reports.',
            'requires' => ['construction'], 'route_prefixes' => ['api_safety_'], 'default_enabled' => false,
        ],
        'drawings' => [
            'label' => 'Drawings and site files', 'description' => 'Drawing register with revisions, transmittals, building permits and authority inspections, submittals, site photos and the handover package.',
            'requires' => ['construction'], 'route_prefixes' => ['api_construction_files_'], 'default_enabled' => false,
        ],
        'planning' => [
            'label' => 'Planning', 'description' => 'Schedule with critical path and actual dates, baselines and slippage, look-ahead for site meetings, crew and equipment bookings across projects, and the delay register for extensions of time.',
            'requires' => ['construction'], 'route_prefixes' => ['api_planning_'], 'default_enabled' => false,
        ],
        'ecommerce' => [
            'label' => 'E-commerce', 'description' => 'Sales channels (own webshop, shop platforms, marketplaces) with their prices, online orders imported once per channel order, stock reserved for them, payment and cancellation.',
            'requires' => ['sales', 'inventory', 'invoices'], 'route_prefixes' => ['api_ecommerce_', 'api_storefront_', 'api_connectors_'], 'default_enabled' => false,
        ],
        'fulfilment' => [
            'label' => 'Fulfilment', 'description' => 'Warehouse work for orders: packing queue, batch pick lists, packing with scan checks, carriers and tracking, shipping methods and rates at checkout, several warehouses per channel, and 3PL and dropship partners.',
            'requires' => ['sales', 'inventory'], 'route_prefixes' => ['api_fulfilment_', 'api_connectors_fulfilment_'], 'default_enabled' => false,
        ],
        'payments' => [
            'label' => 'Payments', 'description' => 'Online payments: card payments through Stripe captured on order or on shipment, bank transfer and cash on delivery, gift cards, refunds with finance approval above a limit, chargebacks, and payouts reconciled with the bank statement.',
            'requires' => ['ecommerce'], 'route_prefixes' => ['api_payments_'], 'default_enabled' => false,
        ],
        'promotions' => [
            'label' => 'Promotions', 'description' => 'Discount codes and automatic promotions for online orders: percentage or fixed off, free shipping, buy X get Y, with minimum order, validity and usage limits.',
            'requires' => ['ecommerce'], 'route_prefixes' => ['api_promotions_'], 'default_enabled' => false,
        ],
    ];

    /** Route-name prefixes that are always available. */
    public const CORE_ROUTE_PREFIXES = [
        'api_login', 'api_dashboard_', 'api_notes_',
        'api_notifications_', 'api_history_', 'api_records_', 'api_organization_settings_', 'api_modules_',
        // Shared lookups used by several modules: the user picker and the currency list.
        'api_projects_managers', 'api_finance_currencies',
    ];

    /** Routes without a user session (storefront API, connectors): only the module switch applies, not role limits. */
    public const PUBLIC_ROUTE_PREFIXES = ['api_storefront_', 'api_connectors_', 'api_payments_stripe_webhook'];

    /** Single routes that also need another module. */
    public const ROUTE_REQUIREMENTS = [
        'api_invoices_from_approved_time' => ['time_tracking'],
        'api_invoices_from_milestone' => ['projects'],
        'api_invoices_create' => ['projects'],
        'api_sales_orders_invoice' => ['invoices'],
        'api_construction_allocations_expense' => ['project_operations'],
        'api_construction_allocations_purchase_order' => ['inventory'],
        'api_subcontracts_claims_payable' => ['accounting'],
        'api_construction_estimate_convert' => ['estimating'],
        'api_construction_estimate_importable' => ['estimating'],
        'api_construction_payroll_export' => ['time_tracking'],
        'api_construction_revenue_recognition_list' => ['accounting'],
        'api_construction_revenue_recognition_run' => ['accounting'],
        'api_construction_site_crew_time_list' => ['time_tracking'],
        'api_construction_site_crew_time_create' => ['time_tracking'],
        'api_subcontracts_claims_payable_queue' => ['accounting'],
        // Shipping methods and channel warehouses belong to online selling.
        'api_fulfilment_channel_warehouses' => ['ecommerce'],
        'api_fulfilment_channel_warehouses_save' => ['ecommerce'],
        'api_fulfilment_methods' => ['ecommerce'],
        'api_fulfilment_methods_save' => ['ecommerce'],
    ];

    /** Roles an administrator may restrict a module to (administrators always see enabled modules). */
    public const RESTRICTABLE_ROLES = ['ROLE_FINANCE', 'ROLE_INVENTORY', 'ROLE_DMS_ADMIN', 'ROLE_QUANTITY_SURVEYOR', 'ROLE_SITE_MANAGER', 'ROLE_ESTIMATOR', 'ROLE_HSE', 'ROLE_ECOMMERCE_MANAGER', 'ROLE_CUSTOMER_SERVICE'];

    /**
     * Per-module settings with their type, range and default (today's behavior).
     *
     * @var array<string, array<string, array{label: string, type: 'int'|'bool'|'text', min?: int, max?: int, pattern?: string, hint?: string, options?: array<int, string>, default: int|bool|string}>>
     */
    public const SETTINGS = [
        'time_tracking' => [
            'weekly_capacity_hours' => ['label' => 'Standard weekly capacity (hours) for the workload view', 'type' => 'int', 'min' => 1, 'max' => 80, 'default' => 40],
            'missing_time_reminders' => ['label' => 'Remind people who logged no time on the previous working day', 'type' => 'bool', 'default' => true],
        ],
        'project_operations' => [
            'budget_warning_percent' => ['label' => 'Warn when approved cost reaches this share of the budget (%)', 'type' => 'int', 'min' => 1, 'max' => 100, 'default' => 80],
        ],
        'construction' => [
            'default_retention_percent' => ['label' => 'Retention on new client contracts (%)', 'type' => 'int', 'min' => 0, 'max' => 20, 'default' => 5],
            'margin_warning_percent' => ['label' => 'Warn when the forecast margin falls below this share of the contract value (%)', 'type' => 'int', 'min' => 0, 'max' => 100, 'default' => 5],
            'overtime_after_hours' => ['label' => 'Payroll export: hours per day before overtime', 'type' => 'int', 'min' => 1, 'max' => 24, 'default' => 8],
            'bond_warning_days' => ['label' => 'Remind this many days before a bond or guarantee held by the client expires', 'type' => 'int', 'min' => 1, 'max' => 180, 'default' => 30],
        ],
        'equipment' => [
            'reminder_days' => ['label' => 'Remind this many days before a service, an inspection expiry or a planned off-hire date', 'type' => 'int', 'min' => 1, 'max' => 90, 'default' => 14],
        ],
        'payments' => [
            'capture_on_shipment' => ['label' => 'Capture card payments when the order has fully shipped (otherwise when the customer pays)', 'type' => 'bool', 'default' => false],
            'bank_transfer' => ['label' => 'Offer payment by bank transfer at checkout', 'type' => 'bool', 'default' => true],
            'cash_on_delivery' => ['label' => 'Offer cash on delivery at checkout', 'type' => 'bool', 'default' => false],
            'refund_limit' => ['label' => 'Refunds up to this amount (in the order currency) need no finance approval', 'type' => 'int', 'min' => 0, 'max' => 100000, 'default' => 100],
            'gift_cards' => ['label' => 'Sell gift cards (products of kind gift card) and accept them as payment', 'type' => 'bool', 'default' => false],
            'gift_card_validity_months' => ['label' => 'Gift cards expire this many months after they are issued (0: never; check the consumer rules of the countries you sell to)', 'type' => 'int', 'min' => 0, 'max' => 120, 'default' => 0],
        ],
        'subcontracting' => [
            'compliance_warning_days' => ['label' => 'Remind this many days before a required subcontractor document expires', 'type' => 'int', 'min' => 1, 'max' => 180, 'default' => 30],
        ],
        'ecommerce' => [
            'reserve_on_payment' => ['label' => 'Reserve stock for an online order only once it is paid (otherwise when it is imported)', 'type' => 'bool', 'default' => false],
            'unpaid_reservation_hours' => ['label' => 'Release stock reserved for unpaid online orders after this many hours (0: keep it until cancelled)', 'type' => 'int', 'min' => 0, 'max' => 720, 'default' => 0],
            'auto_invoice' => ['label' => 'Create the draft invoice of an online order automatically', 'type' => 'int', 'min' => 0, 'max' => 2, 'default' => 0, 'options' => [0 => 'No, finance creates it', 1 => 'When the order is paid', 2 => 'When the order has fully shipped']],
            'oss_registered' => ['label' => 'Registered for the EU One-Stop Shop: charge the destination country\'s VAT on consumer sales to other EU countries', 'type' => 'bool', 'default' => false],
            'order_number_prefix' => ['label' => 'Number online orders with this prefix instead of SO (letters and digits, up to 10; empty keeps SO)', 'type' => 'text', 'max' => 10, 'pattern' => '/^[A-Z0-9]{0,10}$/D', 'hint' => 'up to 10 capital letters or digits.', 'default' => ''],
            'default_channel' => ['label' => 'Channel chosen first when customer service enters an order (channel id; 0 for none)', 'type' => 'int', 'min' => 0, 'max' => 1000000, 'default' => 0],
            'return_window_days' => ['label' => 'Days after delivery within which online orders may be returned (consumers always get at least the 14-day withdrawal period)', 'type' => 'int', 'min' => 0, 'max' => 365, 'default' => 30],
            'ioss_registered' => ['label' => 'Registered for the EU Import One-Stop Shop: charge destination VAT on consignments up to EUR 150 shipped into the EU from outside', 'type' => 'bool', 'default' => false],
        ],
    ];

    public static function exists(string $key): bool
    {
        return isset(self::MODULES[$key]);
    }

    public static function defaultEnabled(string $key): bool
    {
        return self::MODULES[$key]['default_enabled'] ?? true;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::MODULES);
    }

    /** @return list<string> modules that list $key as a dependency */
    public static function dependents(string $key): array
    {
        return array_keys(array_filter(self::MODULES, static fn (array $module): bool => in_array($key, $module['requires'], true)));
    }

    /**
     * Modules a route needs: an empty list for core routes, null for routes this catalog does not know
     * (non-API routes such as the profiler).
     *
     * @return list<string>|null
     */
    public static function modulesForRoute(string $route): ?array
    {
        $best = null;
        $bestLength = -1;
        foreach (self::CORE_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($route, $prefix) && strlen($prefix) > $bestLength) {
                [$best, $bestLength] = [null, strlen($prefix)];
            }
        }
        $core = $bestLength >= 0;
        foreach (self::MODULES as $key => $module) {
            foreach ($module['route_prefixes'] as $prefix) {
                if (str_starts_with($route, $prefix) && strlen($prefix) > $bestLength) {
                    [$best, $bestLength, $core] = [$key, strlen($prefix), false];
                }
            }
        }
        if ($core) {
            return [];
        }
        if ($best === null) {
            return null;
        }

        return array_values(array_unique([$best, ...(self::ROUTE_REQUIREMENTS[$route] ?? [])]));
    }
}
