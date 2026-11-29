<?php

namespace App\Tests\Unit\Security;

use App\Command\SetUserRolesCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the declared role requirement of every API route. A new route fails this test until it is
 * classified, which forces an explicit least-privilege decision. Routes that also enforce record-level
 * rules inline (ownership, project manager, submitter) are listed in RECORD_LEVEL.
 */
final class ApiAccessPolicyTest extends TestCase
{
    /** Routes any authenticated user may call. */
    private const USER_ROUTES = [
        'api_ecommerce_returns_list',
        'api_ecommerce_tax_rates_list',
        'api_client_activities_list', 'api_client_activities_create',
        'api_client_contacts_list', 'api_clients_list', 'api_clients_show', 'api_dashboard_summary',
        'api_finance_currencies',
        'api_inventory_warehouses_list', 'api_inventory_suppliers_list', 'api_inventory_purchase_orders_list',
        'api_inventory_stock_list', 'api_inventory_movements_list', 'api_inventory_pending_sales_shipments',
        'api_inventory_dispatched_sales_shipments', 'api_inventory_returns_list',
        'api_invoices_list', 'api_invoices_create', 'api_invoices_from_approved_time', 'api_invoices_from_milestone',
        'api_invoices_show', 'api_invoices_update', 'api_invoices_pdf', 'api_invoices_delete',
        'api_deals_list', 'api_deals_summary', 'api_deals_create', 'api_deals_show', 'api_deals_update', 'api_deals_stage', 'api_deals_history',
        'api_notifications_list', 'api_notifications_read', 'api_notifications_read_all', 'api_notifications_preferences_show', 'api_notifications_preferences_update',
        'api_history_show', 'api_purchasing_history',
        'api_notes_list', 'api_notes_create',
        'api_operations_time_entries_list', 'api_operations_time_entries_create', 'api_operations_time_entry_decision',
        'api_operations_time_entry_reopen', 'api_operations_time_entry_withdraw', 'api_operations_time_entry_history',
        // Time reports and the timesheet batch: data is limited inline by TimeVisibility (finance/admin all, managers their projects, others their own).
        'api_operations_time_entries_batch', 'api_operations_time_report', 'api_operations_time_report_export', 'api_operations_time_report_workload',
        'api_operations_expenses_list', 'api_operations_expenses_create', 'api_operations_expenses_pending',
        'api_operations_expense_decision', 'api_operations_expense_reimbursements_list',
        'api_operations_documents_list', 'api_operations_documents_upload', 'api_operations_documents_download',
        'api_operations_documents_delete',
        'api_organization_settings_show', 'api_modules_list', 'api_modules_profiles_list',
        'api_projects_list', 'api_projects_managers', 'api_projects_create', 'api_projects_show',
        'api_projects_milestones_list', 'api_projects_milestones_create', 'api_projects_milestones_complete',
        'api_projects_update', 'api_projects_delete',
        'api_sales_products_list', 'api_sales_quotes_list', 'api_sales_quotes_create', 'api_sales_quotes_status',
        'api_sales_quotes_convert', 'api_sales_orders_list', 'api_sales_shipments_create', 'api_sales_orders_invoice',
        'api_tasks_list', 'api_tasks_create', 'api_tasks_show', 'api_tasks_dependencies_list',
        'api_tasks_dependencies_update', 'api_tasks_update', 'api_tasks_delete',
        'api_org_units_list', 'api_org_units_members', 'api_org_positions_list', 'api_org_employments_list',
        'api_org_people', 'api_org_me', 'api_org_reporting_line',
        // Delegations: own records only; naming a deputy for someone else, listing all and revoking others' need ROLE_ADMIN inline.
        'api_delegations_list', 'api_delegations_create', 'api_delegations_revoke',
        'api_dms_types_list',
        // Documents: author, named readers, owner-unit heads and registry clerks decide access inline (DocumentAccess).
        'api_dms_documents_list', 'api_dms_documents_create', 'api_dms_documents_show', 'api_dms_documents_update',
        'api_dms_documents_delete', 'api_dms_documents_versions_upload', 'api_dms_documents_versions_file',
        'api_dms_documents_checkout', 'api_dms_documents_checkin', 'api_dms_documents_readers',
        'api_dms_documents_attachments_upload', 'api_dms_documents_attachments_file', 'api_dms_documents_attachments_delete',
        'api_dms_documents_links_create', 'api_dms_documents_links_delete', 'api_dms_documents_card_pdf',
        'api_dms_documents_review', 'api_dms_documents_audit',
        // Approval: assignee or deputy, author or clerk, checked inline by ApprovalService.
        'api_dms_approvals_inbox', 'api_dms_approvals_counts', 'api_dms_approvals_decide', 'api_dms_approvals_forward',
        'api_dms_approvals_forward_candidates', 'api_dms_approvals_history', 'api_dms_approvals_candidates',
        'api_dms_approvals_submit', 'api_dms_approvals_withdraw', 'api_dms_approvals_reviewers',
        'api_dms_review_comments_list', 'api_dms_review_comments_create', 'api_dms_review_comments_resolve', 'api_dms_review_compare',
        // Acknowledgement: senders (unit heads, clerks), managers of affected units and recipients, checked inline by AcknowledgementService.
        'api_dms_ack_inbox', 'api_dms_ack_counts', 'api_dms_ack_history', 'api_dms_ack_list', 'api_dms_ack_show', 'api_dms_ack_export', 'api_dms_ack_sheet',
        'api_dms_ack_remind', 'api_dms_ack_deadline', 'api_dms_ack_recipients', 'api_dms_ack_close', 'api_dms_ack_reissue', 'api_dms_ack_acknowledge',
        'api_dms_ack_excuse', 'api_dms_ack_reinstate', 'api_dms_ack_document', 'api_dms_ack_audience', 'api_dms_ack_send',
        // Site diary and claim verification: readable by all; writing needs ROLE_SITE_MANAGER or the project manager (SiteAccess, inline).
        'api_construction_site_diary_list', 'api_construction_site_diary_create', 'api_construction_site_diary_update', 'api_construction_site_diary_sign_off',
        'api_subcontracts_claims_queue', 'api_subcontracts_claims_verify',
        // Rejecting a claim: quantity surveyors any open claim, site managers and project managers a submitted one (inline).
        'api_subcontracts_claims_reject',
        // RFIs and punch list: readable by all; site managers, project managers and quantity surveyors write (inline).
        'api_construction_site_rfis_list', 'api_construction_site_rfis_create', 'api_construction_site_rfis_progress',
        'api_construction_site_punch_items_list', 'api_construction_site_punch_items_create', 'api_construction_site_punch_items_progress',
        // Crew sheets: site managers and the project manager record; they and finance read (inline).
        'api_construction_site_crew_time_list', 'api_construction_site_crew_time_create',
        // Equipment register and usage are readable by all; logging usage needs SiteAccess on the project (inline).
        'api_equipment_list', 'api_equipment_usage_list', 'api_equipment_usage_create', 'api_equipment_project_usage', 'api_equipment_project_cost_codes',
        // Warranty claims: readable by all; site team and quantity surveyors write (inline).
        'api_construction_site_warranty_list', 'api_construction_site_warranty_create', 'api_construction_site_warranty_progress',
        // Safety and quality: readable by all, incidents reported by anyone; ROLE_HSE or the site team keep records (inline).
        'api_safety_records_list', 'api_safety_records_create', 'api_safety_permits_close', 'api_safety_incidents_list', 'api_safety_incidents_create',
        'api_safety_incidents_progress', 'api_safety_actions_mine', 'api_safety_actions_complete', 'api_safety_templates_list',
        'api_safety_inspections_list', 'api_safety_inspections_create', 'api_safety_inspections_answer', 'api_safety_report',
        // Drawings and site files: readable by all; the site team and quantity surveyors write (inline, DrawingService).
        'api_construction_files_drawings_list', 'api_construction_files_drawings_create', 'api_construction_files_drawings_update',
        'api_construction_files_revisions_create', 'api_construction_files_transmittals_list', 'api_construction_files_transmittals_create',
        'api_construction_files_transmittals_acknowledge', 'api_construction_files_approvals_list', 'api_construction_files_approvals_create',
        'api_construction_files_approvals_decide', 'api_construction_files_submittals_list', 'api_construction_files_submittals_create',
        'api_construction_files_submittals_file', 'api_construction_files_submittals_progress', 'api_construction_files_photos_list',
        'api_construction_files_photos_create', 'api_construction_files_download', 'api_construction_files_handover',
        // Planning: readable by all; the site team plans, quantity surveyors decide extensions of time (inline).
        'api_planning_schedule', 'api_planning_baselines_create', 'api_planning_baselines_variance', 'api_planning_look_ahead',
        'api_planning_resources', 'api_planning_bookings_create', 'api_planning_bookings_delete', 'api_planning_delays_list',
        'api_planning_delays_create', 'api_planning_delays_progress',
        // Subcontractor rating: quantity surveyors and the site team of the project (inline SiteAccess check).
        'api_subcontracts_rating_save',
    ];

    /** Checklist templates, which require ROLE_HSE (administrators inherit it). */
    private const HSE_ROUTES = ['api_safety_templates_create', 'api_safety_templates_update'];

    /** Routes that require ROLE_SITE_MANAGER (administrators inherit it). */
    private const SITE_MANAGER_ROUTES = [
        'api_equipment_create', 'api_equipment_update', 'api_equipment_assign', 'api_equipment_off_hire', 'api_equipment_retire',
        'api_equipment_costs_list', 'api_equipment_costs_create',
    ];

    /** Estimating routes that require ROLE_ESTIMATOR (administrators inherit it). */
    private const ESTIMATOR_ROUTES = [
        'api_estimating_resources_list', 'api_estimating_resources_create', 'api_estimating_resources_update', 'api_estimating_resources_prices',
        'api_estimating_tenders_list', 'api_estimating_estimates_list', 'api_estimating_estimates_create', 'api_estimating_estimates_show',
        'api_estimating_estimates_update', 'api_estimating_estimates_finalize', 'api_estimating_estimates_reopen', 'api_estimating_estimates_compare',
        'api_estimating_estimates_export', 'api_estimating_estimates_import', 'api_estimating_sections_create', 'api_estimating_sections_update',
        'api_estimating_sections_delete', 'api_estimating_items_create', 'api_estimating_items_update', 'api_estimating_items_delete',
        'api_estimating_tender_show', 'api_estimating_tender_save', 'api_estimating_tender_submit', 'api_estimating_tender_result',
    ];

    /** Construction commercial routes that require ROLE_QUANTITY_SURVEYOR (administrators inherit it). */
    private const QUANTITY_SURVEYOR_ROUTES = [
        'api_construction_contract_show', 'api_construction_contract_save',
        'api_construction_contract_items_create', 'api_construction_contract_items_update', 'api_construction_contract_items_delete',
        'api_construction_cost_codes_list', 'api_construction_cost_codes_create', 'api_construction_cost_codes_update',
        'api_construction_cost_codes_forecast', 'api_construction_cost_codes_delete',
        'api_construction_allocations_list', 'api_construction_allocations_task', 'api_construction_allocations_expense',
        'api_construction_cost_report',
        'api_construction_change_orders_list', 'api_construction_change_orders_create', 'api_construction_change_orders_update',
        'api_construction_change_orders_submit', 'api_construction_change_orders_decide', 'api_construction_change_orders_withdraw',
        'api_construction_payment_applications_list', 'api_construction_payment_applications_create',
        'api_construction_payment_applications_show', 'api_construction_payment_applications_update',
        'api_construction_payment_applications_delete', 'api_construction_payment_applications_submit',
        'api_construction_payment_applications_return', 'api_construction_payment_applications_certify',
        'api_construction_payment_applications_invoice', 'api_construction_retention_show', 'api_construction_retention_release',
        'api_subcontracts_list', 'api_subcontracts_create', 'api_subcontracts_show', 'api_subcontracts_update',
        'api_subcontracts_claims_create', 'api_subcontracts_claims_approve',
        'api_construction_cost_codes_forecast_history', 'api_construction_budget_transfers_list',
        'api_construction_budget_transfers_create', 'api_construction_budget_transfers_decide',
        'api_construction_change_orders_pdf', 'api_construction_change_orders_signed_copy_upload', 'api_construction_change_orders_signed_copy_download', 'api_construction_payment_applications_pdf', 'api_construction_advance_invoice',
        'api_subcontracts_documents_list', 'api_subcontracts_documents_create',
        'api_construction_cost_report_sources', 'api_construction_portfolio', 'api_construction_portfolio_cash_flow', 'api_construction_portfolio_subcontractors',
        // Converting a won estimate creates contract data: quantity surveyors (on top of the estimating class role).
        'api_construction_estimate_convert', 'api_construction_estimate_importable',
        // Purchase order allocation, subcontract variations, back-charges, ratings and document files, bonds and cost code templates.
        'api_construction_allocations_purchase_order', 'api_subcontracts_variations_create', 'api_subcontracts_variations_decide', 'api_subcontracts_back_charges_create', 'api_subcontracts_back_charges_cancel', 'api_subcontracts_supplier_ratings', 'api_subcontracts_documents_file_upload', 'api_subcontracts_documents_file_download', 'api_subcontracts_documents_review', 'api_construction_bonds_list', 'api_construction_bonds_create', 'api_construction_bonds_update', 'api_construction_bonds_close', 'api_construction_cost_code_templates_list', 'api_construction_cost_code_templates_create', 'api_construction_cost_code_templates_update', 'api_construction_cost_codes_from_template',
    ];

    /** Routes that require ROLE_FINANCE (administrators inherit it). */
    private const FINANCE_ROUTES = [
        'api_ecommerce_tax_rates_save', 'api_ecommerce_tax_rates_delete', 'api_ecommerce_reports_margins', 'api_ecommerce_reports_oss', 'api_ecommerce_reports_reconciliation',
        'api_payments_config', 'api_payments_gift_cards_issue', 'api_payments_gift_cards_expiry', 'api_payments_gift_cards_void', 'api_payments_gift_cards_liability', 'api_payments_refunds', 'api_payments_refund_approve', 'api_payments_refund_reject', 'api_payments_payouts', 'api_payments_payout_match', 'api_payments_payout_auto_match',
        'api_finance_account_mappings',
        'api_finance_accounts_list',
        'api_finance_periods_list',
        'api_finance_journal_list',
        'api_finance_journal_create',
        'api_finance_tax_list',
        'api_finance_payables_list',
        'api_finance_payables_create',
        'api_finance_payables_payment',
        'api_finance_trial_balance',
        'api_finance_financial_statements',
        'api_finance_reconciliation',
        'api_finance_ar_ap',
        'api_finance_subledger_reconciliation',
        'api_invoices_issue',
        'api_bank_accounts', 'api_bank_account_create', 'api_bank_imports', 'api_bank_import', 'api_bank_lines', 'api_bank_suggestions',
        'api_bank_match', 'api_bank_unmatch', 'api_bank_ignore', 'api_bank_auto_match', 'api_bank_reconciliation',
        'api_credit_notes_list', 'api_credit_notes_create', 'api_credit_notes_pdf',
        'api_jurisdiction_overview', 'api_jurisdiction_validations', 'api_jurisdiction_legal_profile',
        'api_inventory_valuation_report', 'api_inventory_valuation_opening',
        'api_purchasing_policy_show', 'api_purchasing_approve', 'api_purchasing_reject',
        'api_operations_project_profitability',
        'api_operations_expense_reimbursements_create',
        'api_sales_products_create',
        'api_sales_products_update',
        'api_sales_payments_list',
        'api_sales_payments_create',
        // Subcontractor claims are billed as vendor bills by finance (payables).
        'api_subcontracts_claims_payable_queue', 'api_subcontracts_claims_payable',
        // Construction accounting: revenue recognition runs and the site payroll export.
        'api_construction_revenue_recognition_list', 'api_construction_revenue_recognition_run', 'api_construction_payroll_export',
    ];

    /** Stock-changing routes that require ROLE_INVENTORY (administrators inherit it; finance users do not). */
    private const INVENTORY_ROUTES = [
        'api_ecommerce_returns_receive',
        'api_fulfilment_queue', 'api_fulfilment_pick_lists', 'api_fulfilment_pick_lists_create', 'api_fulfilment_pick_lists_picked', 'api_fulfilment_order', 'api_fulfilment_scan', 'api_fulfilment_pack', 'api_fulfilment_partners',
        'api_inventory_purchase_orders_create', 'api_inventory_goods_receipt_create',
        'api_inventory_sales_shipment_dispatch', 'api_inventory_returns_create',
        // Stock transfers between warehouses and site stores.
        'api_inventory_transfers_create',
    ];

    /** Registry routes that require ROLE_DMS_ADMIN (administrators inherit it). */
    private const DMS_ADMIN_ROUTES = [
        'api_dms_types_create', 'api_dms_types_update', 'api_dms_documents_register', 'api_dms_documents_archive',
        'api_dms_documents_legal_hold_place', 'api_dms_documents_legal_hold_release',
        'api_dms_records_disposals_eligible', 'api_dms_records_disposals_list', 'api_dms_records_disposals_propose', 'api_dms_records_reports',
    ];

    /** Routes that require ROLE_ADMIN. */
    private const ADMIN_ROUTES = [
        'api_payments_config_stripe', 'api_fulfilment_partners_create', 'api_fulfilment_partners_update',
        'api_client_contacts_create', 'api_client_contacts_update', 'api_client_contacts_delete',
        'api_clients_create', 'api_clients_update', 'api_clients_delete',
        'api_finance_account_mappings_update',
        'api_finance_accounts_create', 'api_finance_accounts_update',
        'api_finance_periods_create', 'api_finance_periods_close', 'api_finance_periods_reopen',
        'api_finance_opening_balance', 'api_finance_journal_reverse',
        'api_finance_tax_create',


        'api_inventory_adjustment_create',
        'api_inventory_warehouses_create', 'api_inventory_warehouses_update',
        'api_inventory_suppliers_create', 'api_inventory_suppliers_update',
        'api_deals_delete', 'api_purchasing_policy_update',
        'api_jurisdiction_validation_create', 'api_jurisdiction_validation_revoke', 'api_jurisdiction_standard_tax_code', 'api_jurisdiction_legal_profile_update',
        'api_records_revisions_list', 'api_records_revisions_restore',

        'api_operations_user_cost_rate',
        'api_modules_update', 'api_modules_preset', 'api_modules_history', 'api_modules_restore', 'api_modules_profiles_preview', 'api_modules_profiles_update',
        'api_organization_settings_update', 'api_organization_settings_restore',
        'api_org_units_create', 'api_org_units_update', 'api_org_units_archive', 'api_org_units_restore', 'api_org_units_delete',
        'api_org_positions_create', 'api_org_positions_update', 'api_org_positions_archive', 'api_org_positions_delete',
        'api_org_employments_create', 'api_org_employments_update', 'api_org_employments_delete',
        // Disposal decisions: an administrator other than the proposing clerk (checked in DisposalService).
        'api_dms_records_disposals_approve', 'api_dms_records_disposals_reject',

        // Marking a warehouse as a project site store.
        'api_inventory_warehouses_site',
    ];

    /** Routes whose authorization is an ownership check inside the controller. */
    private const RECORD_LEVEL = [
        'api_news_list', 'api_news_create', 'api_news_show', 'api_news_update', 'api_news_delete',
        'api_notes_update', 'api_notes_delete',
    ];

    /** Routes reachable without a token. */
    /** Online orders: ROLE_CUSTOMER_SERVICE (e-commerce managers and administrators inherit it). */
    private const CUSTOMER_SERVICE_ROUTES = [
        'api_ecommerce_channels_list', 'api_ecommerce_listings_list', 'api_ecommerce_availability', 'api_ecommerce_orders_import',
        'api_ecommerce_orders_list', 'api_ecommerce_orders_show', 'api_ecommerce_orders_payment', 'api_ecommerce_orders_allocate', 'api_ecommerce_orders_cancel', 'api_ecommerce_orders_delivered',
        'api_ecommerce_catalog_categories_list', 'api_ecommerce_catalog_items_list', 'api_ecommerce_catalog_items_show', 'api_ecommerce_catalog_products_show',
        'api_ecommerce_catalog_images_file', 'api_ecommerce_catalog_export',
        'api_ecommerce_customers_list', 'api_ecommerce_customers_create', 'api_ecommerce_customers_show', 'api_ecommerce_customers_update', 'api_ecommerce_customers_consent',
        'api_promotions_list',
        'api_ecommerce_returns_order', 'api_ecommerce_returns_create', 'api_ecommerce_returns_approve', 'api_ecommerce_returns_reject', 'api_ecommerce_returns_refund', 'api_ecommerce_returns_exchange',
        'api_fulfilment_methods', 'api_fulfilment_channel_warehouses',
        'api_payments_order', 'api_payments_gift_cards', 'api_payments_gift_cards_show', 'api_payments_gift_cards_lookup', 'api_payments_gift_cards_block', 'api_payments_gift_cards_new_code', 'api_payments_gift_card_redeem', 'api_payments_start', 'api_payments_capture', 'api_payments_refund', 'api_payments_disputes',
        'api_ecommerce_customers_addresses_create', 'api_ecommerce_customers_addresses_update', 'api_ecommerce_customers_addresses_delete', 'api_ecommerce_customers_export',
    ];

    /** Sales channels and channel prices: ROLE_ECOMMERCE_MANAGER. */
    private const ECOMMERCE_MANAGER_ROUTES = [
        'api_ecommerce_channels_create', 'api_ecommerce_channels_update', 'api_ecommerce_listings_save',
        'api_ecommerce_catalog_categories_create', 'api_ecommerce_catalog_categories_update', 'api_ecommerce_catalog_items_create', 'api_ecommerce_catalog_items_update',
        'api_ecommerce_catalog_variants_create', 'api_ecommerce_catalog_products_describe', 'api_ecommerce_catalog_components_save', 'api_ecommerce_catalog_images_create',
        'api_ecommerce_catalog_images_delete', 'api_ecommerce_catalog_import', 'api_ecommerce_customers_erase',
        'api_promotions_create', 'api_promotions_update', 'api_ecommerce_reports_sales', 'api_ecommerce_reports_returns', 'api_ecommerce_reports_stock', 'api_fulfilment_methods_save', 'api_fulfilment_channel_warehouses_save',
        'api_ecommerce_integration_show', 'api_ecommerce_integration_keys_create', 'api_ecommerce_integration_keys_revoke', 'api_ecommerce_integration_connector_secret',
        'api_ecommerce_integration_origins', 'api_ecommerce_integration_endpoints_create', 'api_ecommerce_integration_endpoints_update', 'api_ecommerce_integration_endpoints_rotate',
        'api_ecommerce_integration_endpoints_delete', 'api_ecommerce_integration_sync', 'api_ecommerce_integration_sync_log', 'api_ecommerce_integration_outbox', 'api_ecommerce_integration_outbox_retry',
    ];

    private const PUBLIC_ROUTES = [
        'api_login',
        // Storefront (channel API key, StorefrontRequestSubscriber) and connector (signed body) routes: no user session.
        'api_storefront_catalog', 'api_storefront_catalog_item', 'api_storefront_image', 'api_storefront_carts_create', 'api_storefront_carts_show',
        'api_storefront_carts_update', 'api_storefront_carts_checkout', 'api_storefront_carts_gift_card', 'api_storefront_carts_payment', 'api_storefront_gift_card_balance', 'api_connectors_orders', 'api_connectors_cancellations', 'api_connectors_returns',
        // Stripe webhooks: verified by the Stripe-Signature header.
        'api_payments_stripe_webhook',
        // Fulfilment partners: signed with the partner secret.
        'api_connectors_fulfilment_shipments', 'api_connectors_fulfilment_stock',
    ];

    public function test_every_api_route_is_classified_and_declares_the_expected_role(): void
    {
        $routes = $this->declaredRoutes();
        $classified = [...self::USER_ROUTES, ...self::FINANCE_ROUTES, ...self::INVENTORY_ROUTES, ...self::DMS_ADMIN_ROUTES, ...self::QUANTITY_SURVEYOR_ROUTES, ...self::ESTIMATOR_ROUTES, ...self::SITE_MANAGER_ROUTES, ...self::HSE_ROUTES, ...self::CUSTOMER_SERVICE_ROUTES, ...self::ECOMMERCE_MANAGER_ROUTES, ...self::ADMIN_ROUTES, ...self::RECORD_LEVEL, ...self::PUBLIC_ROUTES];

        self::assertSame([], array_values(array_diff(array_keys($routes), $classified)), 'Unclassified route: add it to the access policy.');
        self::assertSame([], array_values(array_diff($classified, array_keys($routes))), 'Policy lists a route that no longer exists.');
        self::assertSame(array_unique($classified), $classified, 'A route is classified twice.');

        foreach (self::FINANCE_ROUTES as $name) {
            self::assertContains('ROLE_FINANCE', $routes[$name], sprintf('%s must require ROLE_FINANCE.', $name));
        }
        foreach (self::INVENTORY_ROUTES as $name) {
            self::assertContains('ROLE_INVENTORY', $routes[$name], sprintf('%s must require ROLE_INVENTORY.', $name));
        }
        foreach (self::ADMIN_ROUTES as $name) {
            self::assertContains('ROLE_ADMIN', $routes[$name], sprintf('%s must require ROLE_ADMIN.', $name));
        }
        foreach (self::DMS_ADMIN_ROUTES as $name) {
            self::assertContains('ROLE_DMS_ADMIN', $routes[$name], sprintf('%s must require ROLE_DMS_ADMIN.', $name));
        }
        foreach (self::QUANTITY_SURVEYOR_ROUTES as $name) {
            self::assertContains('ROLE_QUANTITY_SURVEYOR', $routes[$name], sprintf('%s must require ROLE_QUANTITY_SURVEYOR.', $name));
        }
        foreach (self::CUSTOMER_SERVICE_ROUTES as $name) {
            self::assertSame(['ROLE_CUSTOMER_SERVICE'], $routes[$name], sprintf('%s must require ROLE_CUSTOMER_SERVICE.', $name));
        }
        foreach (self::ECOMMERCE_MANAGER_ROUTES as $name) {
            self::assertSame(['ROLE_CUSTOMER_SERVICE', 'ROLE_ECOMMERCE_MANAGER'], $routes[$name], sprintf('%s must require ROLE_ECOMMERCE_MANAGER.', $name));
        }
        foreach (self::HSE_ROUTES as $name) {
            self::assertSame(['ROLE_HSE'], $routes[$name], sprintf('%s must require ROLE_HSE.', $name));
        }
        foreach (self::SITE_MANAGER_ROUTES as $name) {
            self::assertSame(['ROLE_SITE_MANAGER'], $routes[$name], sprintf('%s must require ROLE_SITE_MANAGER.', $name));
        }
        foreach (self::ESTIMATOR_ROUTES as $name) {
            self::assertSame(['ROLE_ESTIMATOR'], $routes[$name], sprintf('%s must require ROLE_ESTIMATOR.', $name));
        }
        foreach (self::USER_ROUTES as $name) {
            self::assertContains('ROLE_USER', $routes[$name], sprintf('%s must require at least ROLE_USER.', $name));
            self::assertNotContains('ROLE_ADMIN', $routes[$name], sprintf('%s is documented as open to all users.', $name));
            self::assertNotContains('ROLE_FINANCE', $routes[$name], sprintf('%s is documented as open to all users.', $name));
            self::assertNotContains('ROLE_INVENTORY', $routes[$name], sprintf('%s is documented as open to all users.', $name));
            self::assertNotContains('ROLE_DMS_ADMIN', $routes[$name], sprintf('%s is documented as open to all users.', $name));
            self::assertNotContains('ROLE_QUANTITY_SURVEYOR', $routes[$name], sprintf('%s is documented as open to all users.', $name));
        }
    }

    public function test_finance_ledger_routes_other_than_currency_list_need_a_finance_or_admin_role(): void
    {
        foreach ($this->declaredRoutes() as $name => $roles) {
            if (str_starts_with($name, 'api_finance_') && $name !== 'api_finance_currencies') {
                self::assertNotSame([], array_intersect($roles, ['ROLE_FINANCE', 'ROLE_ADMIN']), sprintf('%s exposes ledger data.', $name));
            }
        }
    }

    public function test_configuration_and_period_control_stay_administrator_only(): void
    {
        $routes = $this->declaredRoutes();
        foreach (['api_finance_account_mappings_update', 'api_finance_periods_close', 'api_finance_periods_reopen', 'api_finance_journal_reverse', 'api_finance_opening_balance', 'api_operations_user_cost_rate'] as $name) {
            self::assertContains('ROLE_ADMIN', $routes[$name], $name);
        }
    }

    public function test_role_hierarchy_lets_administrators_act_as_finance_and_inventory_but_not_the_reverse(): void
    {
        $configured = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/security.yaml')['security']['role_hierarchy'];
        $hierarchy = new RoleHierarchy(array_map(static fn (string|array $roles): array => (array) $roles, $configured));

        self::assertContains('ROLE_FINANCE', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertContains('ROLE_INVENTORY', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertNotContains('ROLE_ADMIN', $hierarchy->getReachableRoleNames(['ROLE_FINANCE']));
        self::assertNotContains('ROLE_ADMIN', $hierarchy->getReachableRoleNames(['ROLE_INVENTORY']));
        self::assertContains('ROLE_USER', $hierarchy->getReachableRoleNames(['ROLE_FINANCE']));
        self::assertContains('ROLE_USER', $hierarchy->getReachableRoleNames(['ROLE_INVENTORY']));
        // Segregation of duties: whoever approves purchase orders does not also receive the goods by default.
        self::assertNotContains('ROLE_INVENTORY', $hierarchy->getReachableRoleNames(['ROLE_FINANCE']));
        self::assertNotContains('ROLE_FINANCE', $hierarchy->getReachableRoleNames(['ROLE_INVENTORY']));
        // Registry clerks get document rights only; administrators are clerks too.
        self::assertContains('ROLE_DMS_ADMIN', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        // Construction roles: administrators inherit both; neither reaches finance, inventory or the other one.
        self::assertContains('ROLE_QUANTITY_SURVEYOR', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertContains('ROLE_SITE_MANAGER', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertSame(['ROLE_QUANTITY_SURVEYOR', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_QUANTITY_SURVEYOR']));
        self::assertSame(['ROLE_SITE_MANAGER', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_SITE_MANAGER']));
        self::assertSame(['ROLE_ESTIMATOR', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_ESTIMATOR']));
        self::assertSame(['ROLE_HSE', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_HSE']));
        self::assertContains('ROLE_HSE', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertContains('ROLE_ESTIMATOR', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertSame(['ROLE_DMS_ADMIN', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_DMS_ADMIN']));
        self::assertSame(['ROLE_CUSTOMER_SERVICE', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_CUSTOMER_SERVICE']));
        $manager = $hierarchy->getReachableRoleNames(['ROLE_ECOMMERCE_MANAGER']);
        sort($manager);
        self::assertSame(['ROLE_CUSTOMER_SERVICE', 'ROLE_ECOMMERCE_MANAGER', 'ROLE_USER'], $manager, 'managers also handle orders');
        self::assertContains('ROLE_ECOMMERCE_MANAGER', $hierarchy->getReachableRoleNames(['ROLE_ADMIN']));
        self::assertNotContains('ROLE_ECOMMERCE_MANAGER', $hierarchy->getReachableRoleNames(['ROLE_CUSTOMER_SERVICE']));
    }

    public function test_every_role_a_route_requires_can_be_assigned_from_the_console(): void
    {
        $required = array_unique(array_merge(...array_values($this->declaredRoutes())));

        self::assertSame([], array_values(array_diff($required, [...SetUserRolesCommand::ASSIGNABLE_ROLES, 'ROLE_USER'])));
    }

    /** @return array<string, list<string>> route name => roles required by class and method attributes */
    private function declaredRoutes(): array
    {
        $routes = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Controller/*Controller.php') ?: [] as $file) {
            $class = new \ReflectionClass('App\\Controller\\'.basename($file, '.php'));
            $classRoute = $class->getAttributes(Route::class)[0] ?? null;
            $prefix = $classRoute?->newInstance()->name ?? '';
            $classRoles = $this->roles($class->getAttributes(IsGranted::class));
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $routeAttribute = $method->getAttributes(Route::class)[0] ?? null;
                if ($routeAttribute === null) {
                    continue;
                }
                $name = $prefix.$routeAttribute->newInstance()->name;
                $routes[$name] = [...$classRoles, ...$this->roles($method->getAttributes(IsGranted::class))];
            }
        }

        return $routes;
    }

    /**
     * @param list<\ReflectionAttribute> $attributes
     * @return list<string>
     */
    private function roles(array $attributes): array
    {
        return array_map(static fn (\ReflectionAttribute $attribute): string => (string) $attribute->newInstance()->attribute, $attributes);
    }
}
