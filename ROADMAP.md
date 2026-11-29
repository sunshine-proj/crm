# Roadmap

Task checklists for planned phases. Product direction and earlier phases are in [PRD.md](PRD.md).

## Phase 8: Time Tracking And Workload Reporting

Goal: management can see how much time each employee spent on each task and project. Builds on the Phase 5 time entries (`TimeEntry`), which before this phase could only be listed flat per project and summed in the browser.

Status: implemented on 2026-11-15. Verified with PHPUnit (SQLite suite; the time-tracking, operations, CRM and invoice flow tests also against PostgreSQL 17), `scripts/verify-migrations.sh`, Vitest and `npm run build`.

### Access and privacy

- [x] Decide and document who may see other employees' time: administrators and finance users (`ROLE_FINANCE`, inherited by `ROLE_ADMIN`) see everyone; the project manager (`Project.manager`) sees everyone's time on their own projects; every employee sees their own entries. The rule lives in one place, `TimeVisibility` / `TimeScope`. Finance keeps full access because invoicing and profitability need it.
- [x] Restrict `GET /api/operations/time-entries` to that rule. Entries outside the caller's scope are left out (not refused), so project pages still show one's own time; `GET /time-entries/{id}/history` answers `404` for entries the caller cannot see.
- [x] Keep cost amounts visible only to `ROLE_FINANCE`, in entries, the report and the CSV export.
- [x] Add backend tests for each role: admin, finance, project manager, unrelated user, entry author (`TimeTrackingFlowTest`).

### Time report API

- [x] Add `GET /api/operations/time-report` with filters: `from`, `to`, `project_id`, `task_id`, `user_id`, `status`, `billable`.
- [x] Support grouping with `group_by` (one to three of `employee`, `project`, `task`, in order; default `employee,project`), for example `project,task,employee`.
- [x] Aggregate in the database (Doctrine `SUM`/`GROUP BY` split by approval status and billable flag), not by loading all entries.
- [x] Return minutes split into total, approved, pending, rejected and billable; entries without a task form a "No task" group (`task_id: null`), and task groups carry the task estimate.
- [x] Add the same filters, including a date range, to the existing time-entry list; `user_id` or `mine=1` lists time across projects.
- [x] Add a CSV export, `GET /api/operations/time-report/export`, with the same filters and access rules. Cells that a spreadsheet would read as a formula are prefixed with a quote, and each export is written to the audit log.
- [x] Backend tests for aggregation, filters, grouping, ordering, empty ranges, invalid input and authorization.

### Time report page (frontend)

- [x] Add a "Time Report" section with period presets (this week, last week, this month, last month, custom) and project, employee, approval and billable filters.
- [x] Show an employee × project table with row and column totals.
- [x] Drill down from a cell to the task breakdown, and from a task to the individual entries.
- [x] Add a CSV export button that downloads the backend export.
- [x] Limit scope for users without management access: the API returns only what the viewer may see, and the page states the scope ("only your own time", "projects you manage").
- [x] Unit tests for formatting, duration parsing, date presets, query building and the matrix helper (`src/lib/timeTracking.test.ts`).

### Task estimates and actual time

- [x] Add optional `estimated_minutes` to `Task` (migration `Version20261115100000` with a range check), DTO validation and the API field; an explicit `null` clears it.
- [x] Add the estimate input to the task editor (accepts `4h`, `2:30`, `1.5`, `90m`).
- [x] Return `logged_minutes` (pending and approved), `approved_minutes` and `over_estimate` per task. These are task totals visible to everyone; per-employee figures stay behind the visibility rule.
- [x] Show logged vs. estimated time on the task board cards and the Tasks page, with a progress bar.
- [x] Highlight tasks whose logged time exceeds the estimate.
- [x] Tests for the estimate validation, clearing, and the overrun calculation; the migration passes `scripts/verify-migrations.sh`.

### Project detail page

- [x] Replace the 8-entry time preview with a "Time by employee" section.
- [x] Add a "Time by task" section with estimate and progress per task.
- [x] Add project-level estimated effort vs. time logged on tasks.
- [x] Link to the Time Report pre-filtered by the project (`#/time-report/projects/<id>`).

### Optional extensions

- [x] Start/stop timer on a task that creates a pending time entry when stopped. The running timer is kept in this browser's storage only, so it does not follow the person to another device.
- [x] Weekly timesheet ("Timesheet" section): project/task rows × days, showing saved time and accepting new durations; `POST /api/operations/time-entries/batch` saves up to 100 entries atomically.
- [x] Reminders to employees who logged time in the previous four weeks but none on the previous working day (`MissingTimeReminder`, run by `app:reminders:run`, one per person and day, respects the reminder on/off preference). Leave and public holidays are not modelled.
- [x] Budget consumption on the project financial report: `budget_consumed_percent` and a warning once approved cost reaches 80% of the budget.
- [x] Weekly workload view (`GET /api/operations/time-report/workload`, Time Report → Weekly workload): logged time plus the remaining estimate of open assigned tasks in their due week, flagged when above a 40-hour week.

### Known limits

- The 40-hour weekly capacity and 80% budget warning are fixed constants (`WorkloadService::WEEKLY_CAPACITY_MINUTES`, `OperationsController::BUDGET_WARNING_PERCENT`), not per-person or per-project settings.
- Planned work in the workload view is placed entirely in the due week; it is not spread across the task's schedule.
- Missing-time reminders do not know about leave, part-time schedules or holidays.

## Phase 9: Configurable Modules Per Organization

Goal: each customer organization that runs the CRM can switch functional modules on or off and adjust module settings, so a deployment shows and allows only what that organization uses (for example project management and invoices without inventory or document management).

Decisions (2026-11-16): one organization per installation; administrators switch modules in Settings → Modules; data of a disabled module stays in the database (hidden and blocked while off, back when switched on); module visibility can additionally be limited to roles. No vendor or licence lock is planned: administrators of the installation decide. Clients is a switchable module too (2026-11-16).

Status: first implementation on 2026-11-16. Verified with PHPUnit (full SQLite suite; module and time-tracking flows also on PostgreSQL 17), `scripts/verify-migrations.sh`, Vitest and `npm run build`. Not yet clicked through in a running browser session.

### Module catalog and dependencies

- [x] Module catalog in one backend class (`App\Service\Module\ModuleCatalog`) with key, label, description, owned route prefixes and dependencies:
  - Core, always on: sign-in, users and roles, organization settings and modules, notes (hidden with their record's module), notifications, record history and recovery, dashboard, the shared user picker (`/api/projects/managers`) and currency list.
  - `clients`: clients, contacts and the client activity timeline. Needed by deals, projects, sales and invoices, so in practice it can be turned off only in setups without them, such as document management only; documents keep their optional client link, hidden while the module is off.
  - `news`; `sales_pipeline` (deals; needs `clients`); `projects` (projects, milestones, tasks, timetable, board; needs `clients`); `time_tracking` (needs `projects`); `project_operations` (expenses, reimbursements, project documents, profitability; needs `projects`); `sales` (products, quotes, orders, shipments; needs `clients`); `inventory` (needs `sales`); `invoices` (invoices, credit notes, payments; needs `clients`); `accounting` (ledger, periods, journals, payables, tax, jurisdiction, reports); `bank` (needs `invoices` and `accounting`, because bank accounts are linked to ledger accounts); `organization_structure` (units, positions, employments, delegations); `document_management` (needs `organization_structure`).
- [x] Cross-module links: invoice from approved time also needs `time_tracking`, from a milestone and manual invoices need `projects` (manual invoices are project-linked), invoicing a sales order needs `invoices` (`ROUTE_REQUIREMENTS`); automatic ledger postings are skipped while `accounting` is off; stock dispatch is an `inventory` route, so it is blocked with the module.
- [x] Unit test (`ModuleCatalogTest`): no dependency cycles, every dependency exists, every API route belongs to core or a module, every prefix matches a route, presets contain their dependencies, setting defaults are in range.

### Storage and administration API

- [x] `organization_module` (enabled, allowed roles, settings, updated by/at) and append-only `organization_module_change`, migration `Version20261116100000`. No rows are seeded: a module without a row is on for everyone with defaults, so existing installations keep their behavior.
- [x] `GET /api/settings/modules` (all users): catalog, enabled, `available` for the caller, allowed roles, settings and their schema, presets.
- [x] `PUT /api/settings/modules/{key}` (`ROLE_ADMIN`): enable/disable, allowed roles, settings. Enabling needs the dependencies on; disabling is refused with `409` while an enabled module needs it, naming the blocking modules.
- [x] History (`GET /api/settings/modules/history`) and restore of the state before a change (`POST /api/settings/modules/history/{id}/restore`); every change is also written to the audit log.
- [x] New routes classified in `ApiAccessPolicyTest`.

### Enforcement in the API

- [x] `ModuleAccessSubscriber` runs after the firewall and before controllers: `404` for routes of a disabled module, `403` for a module hidden from the caller's roles. Core routes are never blocked.
- [x] Route-to-module mapping pinned by `ModuleCatalogTest`: a new route fails until it is assigned.
- [x] Cross-module side effects: no ledger posting while `accounting` is off (source records are saved; the existing posting checks list them as unposted once accounting is on).
- [ ] Remaining cross-module checks inside endpoints that stay open: for example "dispatch on sales shipment" lists in the Sales page when `inventory` is off, and project document vs. DMS document links.
- [x] Scheduled work follows modules and roles: task/project reminders (`projects`), DMS approval/acknowledgement/review reminders, joiners and `app:dms:lifecycle` (`document_management`), missing-time reminders (`time_tracking` and its setting). Nobody is notified about a module their role cannot open.
- [x] Hidden from cross-cutting reads: `/api/history/{type}/{id}` for record types of unavailable modules, notes on clients, projects and tasks, notifications (list and unread count) about tasks/projects, documents and timesheets.
- [ ] Global search and dashboard summary counts filtered on the server (the dashboard hides the tiles in the UI).
- [x] Data of a disabled module is kept and inaccessible until it is switched back on (documented in Settings → Modules and the PRD).
- [x] Functional tests (`ModuleFlowTest`): routes `404` when off and back when on, dependency rules both ways, role restrictions, settings validation and effect, history and restore, presets, issuing and paying an invoice with accounting off, hidden history and notifications; integration tests for reminders and the console command.

### Per-module settings

- [x] Settings with today's values as defaults and server-side validation: `time_tracking.weekly_capacity_hours` (40), `time_tracking.missing_time_reminders` (on), `project_operations.budget_warning_percent` (80). The former constants now read `ModuleGate::setting()`.
- [ ] Further settings: time must be linked to a task, timer on/off, invoice sources and default payment terms, purchase approval threshold and document retention moved from `OrganizationSettings`, ClamAV required or optional.

### Frontend

- [x] Module configuration loaded after sign-in (`src/lib/modules.ts`, Vitest-covered); if it cannot be loaded nothing is hidden and the API still enforces it.
- [x] Sidebar built from available modules combined with the existing role checks.
- [x] Panels and calls of unavailable modules are skipped (`whenModule`) or hidden: client page projects/deals/invoices, project page time/expenses/invoices/financial report, dashboard tiles, task timer and logged time, milestone invoicing, invoice from time, Operations tabs, invoice/sales/finance/document page lookups.
- [x] "Not available" page for sections and detail links of unavailable modules.
- [x] Settings → Modules for administrators: switches with dependency explanations, role restriction, settings forms, presets with a preview, change history with restore.

### Packaging and onboarding

- [x] Presets: Everything, Projects and invoicing, Sales and inventory, Document management only (`POST /api/settings/modules/presets/{key}`).
- [x] Console command `app:modules:set --preset=… --enable=… --disable=…` with the same rules and history.
- [ ] Seed a new installation from an environment variable during setup.
- [x] README, PRD, `src/src/AGENTS.md` and `frontend/AGENTS.md` updated.

### Verification

- [x] Backend tests (SQLite) and module flows on PostgreSQL; `scripts/verify-migrations.sh`.
- [ ] `scripts/verify-*-e2e.sh` with document management on and off against a running API.
- [ ] Manual browser pass with a minimal preset (Document management only) and Everything.

### Resolved decisions

- No vendor or licence lock: the installation's administrators switch every module.
- Clients is a switchable module; the "Document management only" preset turns it off.

### Follow-up phase: several organizations in one installation

Out of scope here and a prerequisite for hosting many customers on shared infrastructure: an organization (tenant) entity, a tenant key on every business table, tenant-scoped queries and uniqueness rules, per-tenant numbering sequences, file storage and backups, tenant-aware users and JWTs, cross-tenant isolation tests, and per-tenant module configuration built on this phase.

## Phase 10: Lending

Goal: a company that issues loans can run the full loan lifecycle in the system: product setup, application and credit decision, contract and disbursement, daily servicing, repayments, collections, accounting and regulatory reporting. Builds on clients, approvals (`ApprovalRoute`), document management, bank statement imports, accounting and the Phase 9 module catalog.

Status: planned, not started.

### Decisions to make before implementation

- [ ] Borrower types: consumer loans, business loans, or both. Consumer lending adds APRC disclosure, withdrawal rights, affordability rules and fee caps.
- [ ] Jurisdiction(s): interest and total-cost caps, regulatory reports, credit register or bureau, e-signature and identity-verification providers.
- [ ] Accounting standard: IFRS 9 (expected credit loss, effective interest) or local GAAP provisioning rules.
- [ ] Expected portfolio size and payment volume, which decide how the daily accrual and delinquency jobs are run and indexed.
- [ ] Whether an existing core lending system or credit bureau is integrated instead of replaced.
- [ ] Loan products in the first release (for example annuity consumer loan and business term loan) and which methods wait for later.
- [ ] Payment allocation order and rounding rules, confirmed by the company's finance and legal staff.

### Module and roles

- [ ] Add `lending` (products, applications, loans, servicing; needs `clients`, `bank` and `accounting`) and `lending_collections` (needs `lending`) to `ModuleCatalog`, with route prefixes, dependencies, presets and `ModuleCatalogTest` coverage.
- [ ] New roles in `security.yaml`: `ROLE_LOAN_OFFICER` (applications, borrower data), `ROLE_UNDERWRITER` (credit decisions within a limit), `ROLE_DISBURSEMENT_APPROVER` (releases payments), `ROLE_COLLECTOR` (delinquent loans). Decide which ones `ROLE_ADMIN` inherits; underwriting and disbursement must stay with separate people.
- [ ] Classify every new route in `ApiAccessPolicyTest` and add functional tests per role.
- [ ] Module settings: default grace days before a payment counts as late, reminder schedule, penalty rate, approval limits per role.

### Loan products and calculation engine

- [ ] `LoanProduct`: currency, amount and term range, rate type (fixed, or variable as index plus margin), day-count convention (ACT/365, ACT/360, 30/360), repayment frequency, repayment method, grace period, fee definitions (origination, servicing, late payment, early repayment), and active/inactive state with history.
- [ ] Repayment methods: annuity, equal principal, bullet, interest-only followed by amortization, and balloon payment.
- [ ] Schedule calculator working in integer minor units with explicit rounding and the last-instalment correction; no binary floats.
- [ ] APRC and effective interest rate calculation (iterative solver on the cash-flow schedule, with a documented precision).
- [ ] Schedule regeneration after partial prepayment (shorter term or lower instalment), rate change, payment holiday and restructuring.
- [ ] Interest rate indexes with dated values for variable-rate loans.
- [ ] Unit tests against reference schedules and APRC examples that finance has signed off, including leap years, month-end dates and short first periods.

### Origination

- [ ] `LoanApplication` linked to `Client`: requested product, amount and term, purpose, status (draft, submitted, in review, approved, rejected, withdrawn, expired), assigned loan officer.
- [ ] Borrower data for individuals (identity document, income, expenses, existing debts) and companies (registration, financial statements, beneficial owners, directors).
- [ ] KYC/AML checks: identity verification, PEP and sanctions screening with results stored, customer risk rating, periodic re-screening.
- [ ] Creditworthiness assessment: affordability (debt-to-income, disposable income), credit bureau query and stored response, internal scorecard with a versioned score and reasons.
- [ ] Collateral and guarantors: collateral types, valuation and date, loan-to-value, guarantor as a linked client with their own checks.
- [ ] Underwriting through `ApprovalRoute` with approval limits by amount and role, four-eyes above a threshold, recorded decision reasons and conditions, and a rejection reason given to the applicant.
- [ ] Application documents stored in document management with the required-document checklist per product.
- [ ] Offer with an expiry date, generated from the approved terms.

### Contract and disbursement

- [ ] Pre-contract information (SECCI-style for consumer loans) and the loan contract generated by the backend PDF service and stored in document management.
- [ ] E-signature integration, or upload of the signed contract with a signature date.
- [ ] Withdrawal period for consumer loans, with the cancellation flow and the interest due.
- [ ] Disbursement order with maker-checker: one user prepares, a `ROLE_DISBURSEMENT_APPROVER` releases; payment file export (for example SEPA credit transfer) and confirmation from the bank statement import.
- [ ] Partial and tranche disbursements.
- [ ] Loan activation creates the repayment schedule and the opening ledger postings.

### Loan servicing

- [ ] `Loan` with current status (active, overdue, restructured, defaulted, terminated, written off, repaid) and an append-only `LoanTransaction` log: disbursement, interest accrual, fee, penalty, payment, allocation, reversal, write-off. Balances come from the log; no in-place edits.
- [ ] Daily accrual console command (`app:lending:accrue`), idempotent per loan and date, with catch-up for missed days.
- [ ] Payment allocation waterfall (configurable per product, default fees, penalty, interest, principal) and overpayment handling.
- [ ] Incoming payment matching: extend `BankStatementImport` to match by loan reference, with a queue for unmatched lines.
- [ ] SEPA Direct Debit mandates and collection files (if chosen).
- [ ] Backdated payments and reversals trigger recalculation of accruals, penalties and allocations from the value date.
- [ ] Early and partial repayment: payoff quote valid until a date, early repayment fee with statutory caps.
- [ ] Rate changes on variable loans, with borrower notice and a new schedule.
- [ ] Restructuring: payment holiday, term extension, capitalization of arrears, with approval and a new contract annex.
- [ ] Borrower statements, balance confirmations and the loan account history in the record history view.
- [ ] Integration tests for accrual, allocation, backdating, prepayment and restructuring on PostgreSQL.

### Collections

- [ ] Days-past-due calculation and buckets (1-30, 31-60, 61-90, 90+), updated by a daily job.
- [ ] Reminder sequence per bucket (email, SMS, letter) through notifications and the PDF service, with contact-frequency and contact-hour limits.
- [ ] Collector work queues, assignment, promise-to-pay tracking and a contact log on the `Activity` timeline.
- [ ] Penalty interest with statutory caps.
- [ ] Default and termination of the contract, demand letter, write-off with approval, transfer or sale to a debt collector.
- [ ] Collection tests for bucket changes, reminder limits and penalty caps.

### Accounting and risk

- [ ] Ledger accounts and automatic postings for disbursement, accrued interest, fees, repayments, penalties, provisions and write-offs, skipped while `accounting` is off like the existing postings.
- [ ] Interest income recognition using the effective interest rate (if IFRS 9 is chosen) and suspended interest on non-performing loans.
- [ ] Credit loss provisioning: stage 1/2/3 classification rules, provision calculation, monthly run with postings and history.
- [ ] Portfolio reports: outstanding portfolio, portfolio at risk (PAR30, PAR90), non-performing loan ratio, vintage and roll-rate analysis, concentration by client and sector, interest income forecast; CSV export with the same formula-injection protection and audit logging as the time report.

### Compliance and reporting

- [ ] Interest-rate and total-cost-of-credit caps per jurisdiction, validated on product setup and on every offer.
- [ ] Credit register or bureau reporting export.
- [ ] Regulatory reports required by the supervisor in the chosen jurisdiction.
- [ ] AML transaction monitoring rules and a suspicious-activity case log.
- [ ] Complaints register with deadlines.
- [ ] GDPR: retention periods for applications and loans (reuse document disposal), data subject access export, recorded lawful basis for bureau checks.

### Security

- [ ] Multi-factor authentication, at least for underwriting, disbursement and administration roles.
- [ ] Field-level encryption for national identity numbers and bank account details; masked display by default.
- [ ] Audit log entries when borrower personal or financial data is viewed, not only when it changes.
- [ ] Segregation-of-duties checks: the same user cannot create and approve an application, or prepare and release a disbursement.

### Frontend

- [ ] Lending section: products, applications (list, editor, review screen), loans (list with status and days-past-due filters, loan detail with schedule, transactions, collateral, documents and timeline).
- [ ] Payoff quote, prepayment, restructuring and disbursement approval dialogs; amounts handled as decimal strings, totals always from the API.
- [ ] Collections workspace with queues and the contact log.
- [ ] Portfolio dashboard tiles and reports, hidden when the modules are off.
- [ ] Vitest coverage for formatting, query building and form validation helpers.

### Verification

- [ ] Backend tests (SQLite) and lending flows on PostgreSQL; `scripts/verify-migrations.sh` for every new migration.
- [ ] Reference calculation tests reviewed by finance.
- [ ] `npm run build` and `npm test`.
- [ ] Manual browser pass through the whole lifecycle: product, application, approval, contract, disbursement, payments, overdue, collection, payoff.

### Later

- Borrower self-service portal: schedule, balance, payments, documents, online application.
- Automated decisioning for small loans within approved scorecard limits.
- Loan syndication, credit lines and revolving credit.

## Phase 11: Construction

Goal: a building company can run its projects in the system from tender to handover: estimating and bills of quantities, cost control by cost code, change orders, progress billing with retention, subcontractors, site operations, equipment, health and safety, quality, drawings and planning. Builds on clients and deals, projects, milestones, tasks and task dependencies, time tracking, project operations (expenses, profitability), sales and inventory (suppliers, purchase orders, goods receipts), invoices, accounting, document management and the Phase 9 module catalog.

Status: core slice implemented on 2026-11-28: construction and subcontracting modules and roles, contract and cost codes, cost control with forecast and cost-to-cost revenue, change orders, progress billing with retention and certificate invoices, subcontract agreements and claims, and the site diary. Verified with PHPUnit (full SQLite suite) and `scripts/verify-migrations.sh` on PostgreSQL 17, plus Vitest and `npm run build`. The other groups below remain open.

Second slice on 2026-11-28: forecast history, budget transfers, the contract advance payment and its recovery, subcontractor compliance documents (block approval and billing, administrator override, expiry reminders), vendor bills from approved claims, and PDFs of payment applications, certificates and change orders. The construction, module and invoice flow tests also pass on a throwaway PostgreSQL 17 (`TEST_DATABASE_URL` mode of `ApiTestCase`, schema from the mappings). Nobody has clicked through it in a running browser yet.

Third slice on 2026-11-28: crew time sheets, RFIs with reminders, the punch list (defects, inspection, defects-period items), drill-down from the cost report to its sources, and the company contract portfolio (Construction section for quantity surveyors). The construction flows pass on SQLite and on a throwaway PostgreSQL 17.

Fourth slice on 2026-11-28: estimating and tendering (`estimating` module, `ROLE_ESTIMATOR`), equipment and plant (`equipment`), health, safety and quality with warranty claims (`site_safety_quality`, `ROLE_HSE`), drawings, transmittals, permits, submittals, site photos and the handover package (`drawings`), planning with Gantt, critical path, baselines, look-ahead, resources and delays (`planning`), subcontract variations, back-charges, ratings, terms, cost split and document files, measured items and materials on site, purchase orders charged to cost codes, site stores and stock transfers, construction ledger postings, revenue recognition runs, company cash flow, subcontractor commitments and the payroll export. Completed the same day with contract bonds and guarantees (expiry reminders), company cost code templates, priced change order lines and the client's signed copy, and the migration that was still missing for this slice (`Version20261128220000`).

The PostgreSQL run of this slice also caught values that SQLite had accepted: three construction journal source types and two existing inventory return source types were longer than `journal_entry.source_type` (now 40 characters), two reminder subject types were longer than `notification.subject_type` (shortened to `authority` and `safety_action`), and the `site_file` check did not allow the `signoff` purpose. `Notification` and `JournalEntry` now refuse over-long values on every database, so the SQLite suite catches the next one. Reminder queries are ordered by id.

Decisions (2026-11-28): general contractor first; EU-generic rules (configurable retention, reverse charge as an optional tax code on certificate invoices, no country-specific contract form); revenue recognised by cost-to-cost percentage of completion. Both modules are off by default (`default_enabled: false` in the catalog), so existing installations do not change until an administrator switches them on.

### Decisions to make before implementation

- [x] Company type: general contractor (decided 2026-11-28). Specialist-subcontractor billing and developer needs (property units and sales) stay open.
- [x] Country and contract forms: EU generic for now (decided 2026-11-28). Retention is a contract percentage, the certifier is recorded by name, and reverse charge is the contract's certificate tax code. A national contract form (FIDIC or a national standard) is still open.
- [ ] Number of concurrent projects and the split between own crews and subcontracted work.
- [ ] Whether site staff need offline mobile use, which shapes the frontend architecture before site features are built.
- [ ] Existing tools to import from or integrate with: Excel bills of quantities, MS Project or Primavera schedules, payroll system.
- [x] Revenue recognition method: over time by cost-to-cost percentage of completion (decided 2026-11-28).
- [ ] Cost code structure: one company-wide standard or per-project codes, and how many levels. Codes are per project and single-level; company templates (added on 2026-11-28) copy a standard list into a project. Multi-level codes are still open.

### Module and roles

- [x] `construction` (contract, cost codes, cost report, change orders, progress billing, site diary; needs `projects` and `invoices`; route prefix `api_construction_`) and `subcontracting` (needs `construction`, plus `inventory` for suppliers; prefix `api_subcontracts_`) in `ModuleCatalog`, both off by default; the expense allocation route also needs `project_operations`. "Construction contractor" preset, and `ModuleCatalogTest` coverage including the default-off rule.
- [x] `estimating` (needs `construction` and `sales_pipeline`), `equipment` (needs `projects` and `inventory`), `site_safety_quality`, `drawings` and `planning` (each needs `construction`), all off by default.
- [x] `ROLE_QUANTITY_SURVEYOR` (contract, cost codes and allocation, cost report including aggregated labor cost, change orders, payment applications and retention, subcontracts and claim approval) and `ROLE_SITE_MANAGER` (site diary and claim verification on every project), both inherited by `ROLE_ADMIN`, assignable with `app:user:roles`, and restrictable per module. Project managers also run the site of their own projects (`SiteAccess`); a per-project site-manager assignment is still open.
- [x] `ROLE_ESTIMATOR` (cost database, bills of quantities, tenders) and `ROLE_HSE` (safety and quality records).
- [x] Every new route classified in `ApiAccessPolicyTest` (new `QUANTITY_SURVEYOR_ROUTES` group; site routes are user routes with inline `SiteAccess` checks), with functional tests per role in `ConstructionFlowTest`.
- [x] Module settings: `construction.default_retention_percent` (5), `construction.margin_warning_percent` (5) and `subcontracting.compliance_warning_days` (30).
- [x] Cost code template: company templates (code and name, up to 300 codes) are records that quantity surveyors save from a project and apply to another (`/api/construction/cost-code-templates`, `…/cost-codes/from-template`), not a module setting, because module settings hold only numbers and switches. Applied codes start with a zero budget, and codes the project already has are skipped. Module setting `construction.bond_warning_days` (30).

### Estimating and tendering

- [x] Cost database: materials, labour rates, equipment rates and subcontract rates with unit, unit price, wastage factor, price date and history; prices from `Product` and supplier records where they exist.
- [x] Bill of quantities: hierarchy of sections and items with quantity, unit, rate and amount, in integer minor units with explicit rounding.
- [x] Resource build-up per item (materials, labour hours, equipment time, subcontract) and rate calculation from it.
- [x] Markups: overheads, profit, contingency and risk allowances, per section or for the whole estimate.
- [x] Estimate versions and comparison between versions.
- [x] Import and export of bills of quantities from Excel/CSV, with formula-injection protection on export.
- [x] Tender tracking on `Deal`: submission deadline, bid bond, submitted price, result and reason for loss.
- [x] Converting a won tender into the project contract value and budget per cost code without retyping.
- [x] Unit tests for build-up, markup and rounding calculations.

### Cost codes and project cost control

- [x] Cost codes per project (code, name, original budget), created by hand; the contract must exist first and fixes their currency.
- [x] Creating cost codes from a template or from the bill of quantities.
- [x] Cost codes on tasks (time is charged through its task; moving a task to another project clears the code), expenses, contract items and subcontract agreements, always validated to belong to the project (migration `Version20261128100000`).
- [x] Purchase orders charged to a project and one cost code (`PUT /api/construction/purchase-orders/{id}/allocation`), counted as committed cost. Cost codes per purchase order line, on goods receipts and on supplier invoices are still open.
- [x] Budget (original plus approved change orders), committed (active subcontract value, or what was approved once it is closed), actual (approved time cost, approved expenses and approved subcontractor claims, in the contract currency) and forecast at completion per cost code. An unallocated row catches cost without a code. Time and expenses are summed in the database (`GET /api/construction/projects/{id}/cost-report`).
- [x] Forecast to complete per cost code (uncommitted cost still to come, default the rest of the budget), with a margin warning against the module setting. Every change is kept in an append-only history (`GET /api/construction/cost-codes/{id}/forecast-history`).
- [x] Budget transfers between cost codes: requested, then approved by a quantity surveyor other than the requester. They cannot overdraw the source code, and decisions are serialized on the contract row. Approved transfers count in the budget, and the list is the history. Change orders and transfers share one budget rule (`BudgetAdjustments`).
- [x] Cash flow forecast by month: planned billing against planned payments (`GET /api/construction/portfolio/cash-flow`), per project and in total.
- [x] The project profitability report (finance only, as before) splits approved labor and expenses by cost code when construction is on, with an unallocated row (`cost_codes` in `GET /api/operations/projects/{id}/profitability`, table under Operations).
- [x] Backend tests for commitment, actual and forecast aggregation, on SQLite and PostgreSQL (`ConstructionFlowTest`).

### Change orders

- [x] Change order register per project (CO-001…): title, description, origin, price change (may be negative), budget adjustment per cost code, time impact in days, client reference, status draft → submitted → approved/rejected, or withdrawn.
- [x] Priced lines like bill items on a change order (description, unit, quantity, rate; a negative rate prices an omission). Each line is quantity × rate rounded half up, their total is the price change, and the PDF lists them.
- [x] Four-eyes approval: the author cannot decide, and a rejection needs a reason.
- [x] The client's signed copy stored on an approved change order (`POST`/`GET /api/construction/change-orders/{id}/signed-copy`), through the site file storage with type detection, virus scanning and its SHA-256 in the audit log.
- [ ] Approval through `ApprovalRoute` and filing in document management: `ChangeOrder` has a document link, but nothing creates the document yet. This needs a decision on the document type and on which positions approve.
- [x] Approved change orders add a contract item (`CO-…`) and adjust the cost-code budgets, refusing approval when a budget would go negative. Submitted ones appear as pending variations in the cost report.
- [x] Variations on subcontracts (proposed by one quantity surveyor and decided by another), which change the subcontract value.
- [x] Change order PDF (`GET /api/construction/change-orders/{id}/pdf`) with price and time change, internal budget lines, decision and a client signature line.

### Progress billing and retention

- [x] Payment applications per period (PA-001…): cumulative claims per contract item and approved variation (the UI converts a percent complete into an amount), starting from the last certified position. Only one application is open at a time, and submitting the first one locks the original items, budgets and retention.
- [x] Measured quantities per bill line, and materials on site.
- [x] Certification: the certified amount per item (may differ from the claim), certificate reference, certifier and date. The certificate is invoiced as a draft invoice for its net amount: (certified − retention) − (previously certified − previous retention). That draft cannot be edited, and deleting it frees the certificate to be invoiced again.
- [x] Retention withheld at the contract percent on the cumulative certified value; the amount held is tracked; releases after practical completion, in parts, are each invoiced as a draft. Deleting that draft puts the amount back on hold.
- [x] Retention as its own ledger receivable (see Accounting and reporting).
- [x] Advance payment on the contract (amount and recovery percentage, fixed once invoiced), invoiced once as a draft. Certificates recover the percentage of the cumulative certified value, capped at the advance and never decreasing, and the net due deducts it. The advance invoice cannot be edited, and cannot be deleted once certificates recover it.
- [x] Bid and performance bonds, advance payment guarantees and retention bonds per project (issuer, reference, amount in the contract currency, issue and expiry dates), returned or called. Held bonds remind whoever recorded them before expiry and again once expired (`bond:` dedupe keys). Shown under Billing.
- [x] Construction VAT through tax codes: the contract's certificate tax code (for example a 0% reverse-charge code under Settings → Jurisdiction) goes on certificate and retention invoices.
- [x] Payment application and certificate PDF (`GET /api/construction/payment-applications/{id}/pdf`): lines, cumulative position, retention, advance recovery and amount due, all from the server.
- [x] Tests for cumulative billing, certification differences, net due, invoice link and release, retention and advance recovery (`ConstructionFlowTest`, `ConstructionEntitiesTest`).

### Subcontractor management

- [x] Subcontract agreements (SC-001…) with a supplier: title, scope, one cost code, value (cannot drop below what was approved), retention percent, and status active or closed.
- [x] Payment terms, start and end dates, and several cost codes per subcontract.
- [x] Subcontractor claims, cumulative: recorded by a quantity surveyor, verified on site (site manager or project manager, verification queue), approved by a quantity surveyor who did not verify, with retention withheld and the net payable calculated. Only one claim is open at a time.
- [x] Finance bills an approved claim as a vendor bill for its net payable (queue under Finance → Receivables & payables; `vendor_bill` posting to project expense and accounts payable; once per claim; needs `accounting`). Payment uses the existing payables payment.
- [x] Compliance documents per subcontractor (insurance, licence, safety certificate, tax clearance; reference and valid-until date; append-only). Each subcontract names the kinds it requires (insurance by default). A missing or expired one blocks approving and billing claims unless an administrator records an override reason on the claim. Expiry reminders go to the subcontract's creator (`app:reminders:run`, `compliance:` dedupe keys).
- [x] Compliance document files (stored with type detection and virus scanning, not in document management) and their review: accepted, pending review or rejected; only accepted documents count.
- [x] Subcontractor performance rating per project (quality, schedule, safety).
- [x] Back-charges to subcontractors for defects or damage, deducted from their payments.

### Site operations

- [x] Daily site diary per project (one entry per day, not in advance): weather, workforce by trade and company, equipment, deliveries, work done, delays and visitors, locked once signed off. Everyone can read it; site managers and the project manager write it.
- [x] Photos on diary entries.
- [x] Crew time: a site manager or the project manager records one day's hours for up to 50 workers, with a default task and a task per row. Each row becomes a pending time entry in the worker's name through `TimeEntryRecorder` (their cost rate and approval), all or nothing. The crew sheet keeps who recorded it, and only those who run the site and finance can read sheets. Workers must be app users.
- [x] Sites as stock locations: an administrator marks a warehouse as a project's site store, and stock handlers transfer stock between warehouses and sites.
- [x] A site store receives only purchase orders charged to its own project, so site deliveries stay on that project's cost code. Bills matched to the order are its actual cost.
- [x] RFIs (RFI-001…): subject, question, addressee, due date, recorded answer (who and when), and status open → answered → closed. Reopening keeps the previous answer in the question, and overdue open RFIs remind the raiser and escalate to the project manager.
- [x] Linking RFIs to drawings (with the drawing register).
- [x] Submittals: shop drawings and material samples for approval with revision and status.
- [x] Photo uploads from phones with location and date, stored through the existing file storage and virus scanning.

### Equipment and plant

- [x] Equipment register: owned and hired equipment, current project or location, hours meter, maintenance schedule and inspection certificates with expiry reminders.
- [x] Equipment usage logging and charge-out to project cost codes at internal rates.
- [x] Hired equipment with supplier, hire rate, on-hire and off-hire dates and reminders before the hire continues unnoticed.
- [x] Fuel and repair costs per machine.

### Health, safety and quality

- [x] Worker inductions per site, toolbox talks with attendance, permits to work.
- [x] Incident and near-miss reports with investigation, corrective actions and deadlines.
- [x] Safety and quality inspection checklists from templates (pass, fail or not applicable per question), signed on completion; failed quality checks can raise punch items. Photos on inspections are still open.
- [x] Punch list (D-001…): defect, location, responsible subcontractor or own team, fix-by date, status open → ready for inspection → closed with evidence, reopening, and reminders for the fix-by date.
- [x] Drawing pins and photos on punch items.
- [x] Defects liability period: end date on the contract, and punch items raised after practical completion are marked as defects-period items.
- [x] Warranty claims after handover.
- [x] Open RFIs and punch items per project in the portfolio, and overdue counts on the RFI and punch list tabs.
- [x] Reports: open incidents, overdue safety actions, open defects per subcontractor.

### Documents and drawings

- [x] Drawing register: drawing number, discipline, revision, status (preliminary, for construction, as-built), with only the current revision shown by default on site. Drawings are site files (type detection and virus scanning), not document management records.
- [x] Transmittals: which revision went to whom and when, with the recipient's acknowledgement recorded on the transmittal. These are not acknowledgement requests, because the recipients are usually outside the company.
- [x] Building permits and authority inspections with deadlines and reminders.
- [x] Handover package: as-built drawings, approved submittals, the warranty claims and a manifest, exported as one ZIP. Operation manuals and certificates go in as approved submittals.

### Planning

- [x] Schedule with a baseline: planned against actual dates on tasks and milestones, building on task dependencies and the timetable.
- [x] Gantt view with dependencies and the critical path.
- [x] Resource planning for crews, trades and equipment across projects, extending the weekly workload view.
- [x] Look-ahead plan (2-6 weeks) for site meetings.
- [x] Delay register with causes and evidence for extension-of-time claims, linked to change orders.

### Accounting and reporting

- [x] Ledger postings for retention receivable and payable, advance payments, and work-in-progress, skipped while `accounting` is off like the existing postings.
- [x] Revenue recognition by cost-to-cost percentage of completion with over- or under-billing per project (in the cost report).
- [x] Revenue recognition runs per project, posted to contract work in progress and reconciled with the ledger. A company-wide revenue recognition report is still open (the portfolio shows over- and under-billing per project).
- [x] Company portfolio (`GET /api/construction/portfolio`, Construction section): per project contract value, certified, backlog, forecast cost and margin, percent complete, over/under billing, client retention held and subcontractor retention withheld, open RFIs and defects, with totals per currency.
- [x] Cash flow forecast across projects and a subcontractor commitment report.
- [x] Payroll export of approved site time (CSV): regular hours, overtime above `construction.overtime_after_hours`, projects worked on, and the site allowance (per diem) days. Allowance and travel amounts stay with the payroll system.

### Frontend

- [x] Estimating screens: cost database, bill of quantities editor with build-up, tender view.
- [x] Construction panel on the project page (`ConstructionPanel.vue`): contract terms, cost codes and forecasts, contract items, cost report with revenue figures, and cost allocation of tasks and expenses.
- [x] Drill-down from a cost-report row (including the unallocated row) to approved time per task (never per person), approved expenses and subcontracts (`GET /api/construction/projects/{id}/cost-report/sources`).
- [x] Change order, payment application, certification, certificate invoice and retention screens; amounts are decimal strings, and totals always come from the API.
- [x] Subcontract and claim screens (quantity surveyors) with compliance status, required documents and the override; claim verification on the Site tab; the claims-to-bill queue for finance.
- [x] Site diary screen (responsive layout).
- [x] Crew time, photos and punch list on the site tabs, and bonds, cost code templates, priced change order lines and the signed copy on the commercial tabs.
- [ ] Site screens checked on a phone; offline support if decided.
- [x] Equipment, safety and quality, drawing register and Gantt screens, hidden when their modules are off.
- [x] Vitest coverage for amount parsing and formatting, percent-complete conversion, claim payloads, workforce rows and role helpers (`src/lib/construction.test.ts`, `session.test.ts`).

### Verification

- [x] Backend tests (SQLite) and `scripts/verify-migrations.sh` for the new migrations (with CHECK constraints for states and amounts).
- [x] Construction flows on PostgreSQL 17: set `TEST_DATABASE_URL` to a disposable database and run `php bin/phpunit tests/Functional/ConstructionFlowTest.php`. The first run caught an ordering assumption in a test.
- [ ] Calculation tests for estimates, progress billing and retention reviewed by a quantity surveyor or finance.
- [x] `npm run build` and `npm test`.
- [x] Fourth slice: full SQLite suite, `scripts/verify-migrations.sh` (45 migrations), and every functional test on a throwaway PostgreSQL 17 (`TEST_DATABASE_URL`).
- [ ] Manual browser pass through the lifecycle: tender, estimate, won deal, project budget, purchase and subcontract, site diary and crew time, change order, payment application and certificate, retention release, handover; site screens also checked on a phone.

### Known limits

- Amounts in other currencies than the contract's are counted in the cost report, not converted.
- Purchase orders are charged to one cost code each; supplier invoices and goods receipts are not, so actual cost of materials comes from expenses.
- Retention and advance postings need their four account mappings under the accounting settings. Without them the construction postings are skipped like the other postings while `accounting` is off.
- A certificate below the previous one leaves a negative net due that is not invoiced; it has to be corrected with a credit note.

### Later

- Client and subcontractor portals: payment applications, RFIs, drawings and punch lists shared outside the company.
- BIM model viewing and quantity take-off from models.
- Property development: units, reservations, sales contracts and buyer payment plans.

## Phase 12: E-commerce And Business Profiles

Goal: an online retailer can run its business in the system: a sellable catalog with variants, sales channels (its own webshop and connected shops or marketplaces), consumer customers, orders with payment, stock reservation, fulfilment and shipping, returns and refunds, and the accounting behind them. Business-specific configuration is grouped into business profiles that an administrator switches on and off under Settings, like modules, so one installation can serve a construction company, an online shop, or a company that is both. Builds on products, sales orders and shipments, inventory (warehouses, stock, returns, valuation), invoices and credit notes, tax codes and jurisdiction rules, accounting, bank statement matching and the Phase 9 module catalog.

Status: business profiles implemented on 2026-11-29: catalog, switching with preview, settings applied only where nobody changed them, module handover between profiles, presets built from profiles, navigation, wording and dashboard per profile, the Settings panel and `hasProfile()`. Verified with PHPUnit (full SQLite suite, and the profile and module flows on PostgreSQL 17), `scripts/verify-migrations.sh`, Vitest and `npm run build`. E-commerce first slice on 2026-11-29: the `ecommerce` module and the E-commerce profile, `ROLE_ECOMMERCE_MANAGER` and `ROLE_CUSTOMER_SERVICE`, sales channels with net prices, online order import (once per channel order id), stock reservation that no other dispatch can take, payment marking, allocation of arrived stock, cancellation, the order timeline and the E-commerce screens. It was chosen to need none of the open decisions below. Verified with the full SQLite suite, the commerce flows on PostgreSQL 17, `scripts/verify-migrations.sh`, Vitest and `npm run build`. Second slice on 2026-11-29, again needing no open decision: adjustments, transfers and supplier returns can no longer take reserved stock (and the dispatch re-check now counts the movement it guards), safety stock per listing, refusal of orders a channel without backorders cannot cover, reservation on payment and expiry of unpaid reservations (module settings), and delivery confirmation.

### Decisions to make before implementation

- [ ] Customer types: consumers (B2C), businesses (B2B), or both. Consumer selling adds the 14-day right of withdrawal, tax-inclusive prices, consumer privacy rules and guest checkout.
- [ ] Storefront: does the system serve a webshop through a public storefront API (catalog, cart, checkout) for a separate frontend, or only receive orders from an existing shop platform (Shopify, WooCommerce, Magento) or marketplaces (Amazon, eBay, Allegro, Etsy)? This sets the security and scaling work.
- [ ] Which shop platforms, marketplaces and carriers to connect first. Each connector is its own task.
- [ ] Payment providers (for example Stripe, Adyen, Mollie, PayPal) and methods (card, wallets, bank transfer, buy now pay later, cash on delivery). Card data never touches the system, which keeps it in PCI DSS SAQ A scope.
- [ ] Countries sold to and VAT treatment: EU distance sales under OSS (destination VAT), IOSS for imports, and non-EU countries.
- [ ] Fulfilment model: own warehouses, a third-party logistics provider (3PL), dropshipping by suppliers, or a mix.
- [ ] Expected volume (orders per day, SKUs, peak days). Above a few hundred orders a day, connector sync and webhooks need a background queue and the outbox, not request-time work.
- [ ] Product complexity: variants (size, colour), bundles and kits, digital goods, made-to-order items, serial or batch numbers, expiry dates.
- [ ] Email to customers: order confirmations and shipping notices need outgoing mail, and `symfony/mailer` is blocked by Composer's security advisories on `symfony/mime`. Options: an HTTP email API, the shop platform sending its own emails, or waiting for a fixed release.

### Business profiles (admin settings)

- [x] Business profile catalog in code (`BusinessProfileCatalog`, next to `ModuleCatalog`): key, label, description, the modules it needs (dependencies added automatically) and module settings that suit it.
- [x] Navigation sections, dashboard figures and headline, and wording per profile (Wholesale says "Customers" instead of "Clients"). The catalog lists the allowed sections, words (`TERMS`) and figures (`METRICS`). Combined profiles: sections in profile order, figures added together, a word only when every profile that sets it agrees, and the profile headline only while a single profile is on (`BusinessProfileCatalog::experience()`).
- [x] Profiles are switched on and off independently under Settings → Business profiles by administrators, so several can be on at once (for example construction and e-commerce). Switching one on turns on its modules, with dependencies, and applies its defaults only to settings that were never changed. Switching one off turns off only the modules it turned on, unless another active profile needs them (they are handed over to that profile) or a module that stays on depends on them. Modules an administrator turned on are kept, settings are not reverted, and data is never deleted (`BusinessProfileSwitch`, table `business_profile`, `/api/settings/business-profiles`).
- [x] Profiles for what exists today: "Services and projects", "Wholesale and inventory", "Construction contractor" (which also switches off missing-time reminders, since crew sheets record site hours) and "Document management".
- [x] "E-commerce" profile (clients, sales, inventory, invoices, accounting, bank and `ecommerce`; E-commerce section first; figures: online orders awaiting payment and paid orders to ship) and the "Online shop" preset.
- [ ] "Lending" profile with Phase 10.
- [x] The presets are shortcuts that switch a set of profiles (`BusinessProfileCatalog::PRESETS`): applying one turns exactly their modules on, switches those profiles on and every other profile off, and credits each module to one profile. The module sets of the presets are unchanged. Installations without a profile keep exactly their current modules.
- [x] Each change is audit-logged and shown in the module history (the actor names the profile), with a preview of which modules turn on or off, which stay on and why, and which settings change or are kept.
- [x] Settings → Business profiles: switch on or off after a preview of the changes; `active_profiles` in `GET /api/settings/modules` and `hasProfile()` next to `hasModule()`.
- [x] Navigation (profile sections first, `orderSections()`), labels (`term()`, `sectionLabel()`), the Clients page and the dashboard follow the active profiles. Dashboard figures count only modules the viewer can use (`metrics` in `GET /api/dashboard/summary`). Screens are hidden through their modules, which switching a profile off turns off; a module an administrator keeps on stays visible.
- [x] Tests: profile catalog consistency (modules exist, dependencies included, settings valid), switching on and off with shared modules, untouched settings receive defaults while changed ones keep their values, and data stays when a profile is switched off (`BusinessProfileCatalogTest`, `BusinessProfileFlowTest`, `profiles.test.ts`).

### Module and roles

- [x] `ecommerce` module (channels, channel prices, online orders and reservations; needs `sales`, `inventory` and `invoices`; off by default; route prefix `api_ecommerce_`).
- [ ] Modules, all off by default: `payments` (payment providers, captures, refunds, payouts; needs `ecommerce`), `fulfilment` (pick, pack, ship, carriers; needs `inventory`), `promotions` (needs `ecommerce`).
- [x] `ROLE_ECOMMERCE_MANAGER` (channels and prices; inherits customer service), `ROLE_CUSTOMER_SERVICE` (online orders: import, payment, allocation, cancellation), with warehouse work under `ROLE_INVENTORY` and money under `ROLE_FINANCE`, all inherited by `ROLE_ADMIN` and assignable with `app:user:roles`.
- [x] Every new route classified in `ApiAccessPolicyTest` (`CUSTOMER_SERVICE_ROUTES`, `ECOMMERCE_MANAGER_ROUTES`), with the role hierarchy pinned.
- [ ] Public storefront and webhook routes in their own group with no user session.
- [x] Module settings: reserve stock on payment instead of import (`reserve_on_payment`) and release unpaid orders' reservations after a number of hours (`unpaid_reservation_hours`, 0 keeps them).
- [ ] Module settings still to come with their features: default channel, order number prefix, refund limit without finance approval, and the return window in days.

### Catalog for online selling

- [ ] Products with variants: variant attributes (size, colour), one SKU, barcode (GTIN/EAN) and stock item per variant, and prices on the variant.
- [ ] Sellable product data: categories, images (through the existing file storage and virus scanning), rich description, weight and dimensions for shipping, HS code and country of origin for customs.
- [x] One net price per product and channel, in the channel currency (`channel_listing`, integer minor units).
- [ ] Price lists per currency, tax-inclusive prices, sale prices and validity dates.
- [x] Availability per channel: published or hidden, and sellable stock (on hand minus active reservations) in the channel's warehouse (`GET /api/ecommerce/channels/{id}/availability`, what a connector would push).
- [x] Safety stock per listing, kept back from what the channel is offered (`safety_stock`; placed orders may still use it), and refusing an import that a channel without backorders cannot cover from free stock (409, nothing stored).
- [ ] Bundles and kits that consume their component stock, and digital goods without shipping.
- [ ] Catalog import and export (CSV), with formula-injection protection on export.

### Customers

- [ ] Consumer customers as persons (name, email, phone, addresses), separate from business clients but able to be linked to one for B2B accounts.
- [ ] Several shipping addresses and a billing address, guest customers matched by email, and marketing consent recorded with its date and source.
- [ ] Privacy: export of a customer's data, and erasure that anonymizes personal data while keeping the orders and invoices the law requires.

### Channels and orders

- [x] Channel register: own webshop, shop platform or marketplace, with code, currency (fixed once it has orders), the client account its orders bill to, one warehouse it sells from, backorder setting and active flag.
- [ ] Several warehouses per channel, tax behaviour and connector credentials (stored encrypted).
- [x] Online orders: channel and external order id (imported once; a repeated import returns the stored order), customer name and email, shipping address, lines with their price as charged (or the channel price), and the payment state. Each runs as an ordinary sales order billed to the channel's client account (`OnlineOrderService`).
- [ ] Billing address, tax snapshots, shipping charges and discounts on online orders.
- [x] Order lifecycle: payment pending or paid, fulfilment from the sales order (not shipped, partly shipped, shipped, invoiced), cancellation until something has shipped, and an append-only timeline (imported, reserved, stock short, paid, dispatched, cancelled).
- [x] Delivery confirmation once the whole order has shipped (`POST /api/ecommerce/orders/{id}/delivered`, `delivered_at`, timeline event).
- [x] Stock reservation when an order is imported, as far as stock allows; arrived stock is reserved with "allocate"; cancellation releases it. Reserving and dispatching take the same warehouse row lock, and every dispatch may use only stock not reserved for other orders, checked again under the lock (`StockReservations`). Dispatching an online order's shipment uses up its reservation.
- [x] Reservation on payment instead of import (by setting); payment reserves whatever the order still needs. Unpaid orders' reservations expire in `app:reminders:run` (status `expired`, timeline event), rechecked under the order and warehouse locks.
- [ ] Allocation across several warehouses by priority.
- [ ] Invoices created automatically when an order is paid or shipped (by setting), from the order's snapshots and never recalculated in the browser.
- [ ] Connectors import orders and push stock levels, prices and shipment tracking, with retries and a sync log per channel.

### Storefront and integration API (if decided)

- [ ] Public read API for the catalog (published products, prices, availability) with caching.
- [ ] Cart and checkout API: price and tax calculated on the server, stock checked at checkout, order created with a pending payment.
- [ ] API keys per channel (stored hashed), CORS per channel origin, rate limits, and no user data in public responses.
- [ ] Outgoing webhooks for order and shipment events through the event outbox, signed and retried.

### Payments

- [ ] Payment provider integration: payment intents created on the server, capture on shipment or immediately (by setting), cancellation and refunds.
- [ ] Incoming provider webhooks with signature verification, idempotent processing by event id, and safe replay.
- [ ] Payment records per order (method, provider reference, amount, fees, status) feeding the existing `Payment` and invoice settlement.
- [ ] Payout reconciliation: provider payouts split into sales, fees, refunds and chargebacks, matched to the bank statement line through the existing bank matching.
- [ ] Cash on delivery and bank transfer as manual methods, and chargebacks with a dispute status.

### Pricing, promotions and tax

- [ ] Discount codes (percentage or fixed, minimum order, validity, usage limits per code and per customer) and automatic promotions (for example buy 2 get 1, free shipping over an amount).
- [ ] Discounts spread over lines with explicit rounding, so line totals, tax and the order total always agree.
- [ ] Destination VAT for EU distance sales under OSS, IOSS for low-value imports, tax-inclusive price rounding, and the OSS return report, using the jurisdiction rules and tax codes.
- [ ] Gift cards as a liability, redeemed like a payment (if decided).

### Fulfilment and shipping

- [ ] Shipping methods and rates by zone, weight and order value, shown at checkout.
- [ ] Pick lists per warehouse (batch picking), packing with item scan checks, and package weight and dimensions.
- [ ] Carrier integration for labels and tracking numbers (first carriers to be decided), and a manual carrier for anything else.
- [ ] Partial shipments, split shipments from several warehouses, and backorders shipped when stock arrives.
- [ ] 3PL and dropship: orders sent to the logistics provider or supplier, and their shipment confirmations imported back.

### Returns and refunds

- [ ] Return requests from customer service or the channel, with reason, inside the return window or the legal withdrawal period.
- [ ] Receiving a return through the existing inventory returns: inspection, restock to sellable stock or write-off, with valuation.
- [ ] Refunds through the payment provider (goods, shipping, partial), linked to a credit note. Refunds above the module limit need finance approval.
- [ ] Exchanges handled as a return plus a new order.

### Accounting and reporting

- [ ] Postings for online sales per channel, the payment provider clearing account, provider fees, refunds, chargebacks and gift card liability, skipped while `accounting` is off like the existing postings.
- [ ] Reconciliation of orders, invoices, payments and payouts in the ledger reconciliation report.
- [ ] Reports: sales by channel, product and country, average order value, gross margin per order (with valuation cost), return rate by product and reason, stock cover and slow movers, and OSS VAT by country.

### Frontend

- [x] E-commerce section: order queue with filters and the next step per order, order detail with reserved and waiting stock, payment, allocation, cancellation and the timeline, manual order entry, and channels with their prices (managers).
- [ ] Catalog with variants, channel sync status and customers.
- [ ] Fulfilment screens for the warehouse (pick, pack, ship), usable on a handheld scanner or phone.
- [ ] Returns and refunds screens for customer service, and promotions for e-commerce managers.
- [x] Settings → Business profiles with the change preview.
- [ ] All screens hidden when their profile or module is off; amounts are decimal strings and totals always come from the API.
- [ ] Vitest coverage for price, discount and tax display helpers, variant matrix building and profile helpers.

### Security

- [ ] Public endpoints (storefront, webhooks) isolated from the JWT API: their own firewall, no session, strict input validation, rate limits and body size limits.
- [ ] Connector and provider secrets encrypted at rest and never returned by the API; webhook signatures verified with constant-time comparison.
- [ ] Customer personal data minimized in logs and audit entries.

### Verification

- [x] Backend tests on SQLite and PostgreSQL 17 for import idempotency, reservation, short orders and allocation, dispatch refusing reserved stock, cancellation releasing it, roles and the module switch (`EcommerceFlowTest`).
- [ ] Backend tests for reservation under real concurrency, order totals with discounts and tax-inclusive rounding, webhook idempotency and replay, refunds and credit notes, payout reconciliation, and profile switching.
- [ ] `scripts/verify-migrations.sh` for the new migrations, with CHECK constraints for states and amounts.
- [ ] Contract tests for each connector against recorded provider responses; no live provider calls in the test suite.
- [ ] `npm run build` and `npm test`.
- [ ] Manual pass: profile switched on, product with variants, order from a channel, payment, pick, pack and ship, invoice, return, refund and payout reconciliation; fulfilment screens checked on a phone.

### Known limits of the first slice

- Reservations hold stock in the channel's one warehouse only.
- A refused import (channel without backorders) leaves nothing in the system; the connector or person entering it has to cancel it on the channel.
- Online orders carry product lines only: no shipping charge, discount or tax-inclusive price yet. Invoicing uses the existing sales order invoice, which requires the order to be fully shipped.
- Payment is recorded by hand with a reference; nothing reaches a payment provider or the ledger until the invoice is paid.
- Orders come in through the authenticated API or the manual entry form; no connector imports them yet.

### Later

- Subscriptions and recurring orders.
- Loyalty points and customer groups with their own prices.
- Point of sale (shop till) on the same stock and catalog.
- Product reviews and recommendations.
- Several organizations or shops in one installation (see Phase 9 follow-up).
