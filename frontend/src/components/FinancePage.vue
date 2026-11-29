<script setup lang="ts">
import { hasModule, whenModule } from "../lib/modules";
import SubcontractPayablesPanel from "./SubcontractPayablesPanel.vue";
import ConstructionFinancePanel from "./ConstructionFinancePanel.vue";
import { computed, onMounted, ref } from "vue";
import { getOrganizationDefaultCurrency } from "../lib/organizationSettings";

type Currency = { code: string; name: string; minor_unit: number };
type Account = { id: number; code: string; name: string; type: string; active: boolean };
type Period = { id: number; name: string; starts_on: string; ends_on: string; closed: boolean };
type MappingRole = "accounts_receivable" | "revenue" | "cash" | "accounts_payable" | "project_expense" | "expense_payable" | "inventory" | "cost_of_sales" | "goods_received_not_invoiced" | "inventory_adjustment" | "purchase_price_variance" | "tax_payable" | "retention_receivable" | "retention_payable" | "advance_received" | "contract_wip" | "payment_clearing" | "payment_fees" | "gift_card_liability";
type MappingResponse = { mappings: Record<MappingRole, number | null>; accounts: Account[] };
type FinancialStatements = {
  currency: string;
  profit_and_loss: { revenue: string; expenses: string; net_income: string; accounts: { account_id: number; code: string; name: string; balance: string }[] };
  balance_sheet: { assets: string; liabilities_and_equity: string; retained_earnings_and_current_results: string; balanced: boolean };
  cash_flow: { cash_inflows: string; cash_outflows: string; net_cash_change: string; basis: string };
  basis: string;
};
type Reconciliation = { reconciled: boolean; missing_count: number; missing_postings: { source_type: string; reference: string; currency: string; amount: string }[]; basis: string };
type TaxCode = { id: number; code: string; name: string; rate_percent: string; active: boolean };
type PurchaseOrderOption = { id: number; order_number: string; supplier_name: string; currency: string; status: string; total: string };
type Bill = {
  match_status?: string;
  match_note?: string | null;
  purchase_order_number?: string | null;
  price_variance?: string;
  id: number;
  vendor_name: string;
  vendor_reference: string;
  currency: string;
  total: string;
  paid_total: string;
  balance_due: string;
  bill_date: string;
  due_date: string | null;
  status: string;
};
type TrialBalance = {
  from: string | null;
  to: string | null;
  currency: string;
  accounts: { account_id: number; code: string; name: string; type: string; debit: string; credit: string; balance: string }[];
  total_debits: string;
  total_credits: string;
  balanced: boolean;
  basis: string;
};
type JournalEntrySummary = { id: number; entry_number: string | null; entry_date: string; currency: string; description: string; source_type: string; debit_total: string; credit_total: string };
type ArApReport = {
  currency: string;
  receivables_total: string;
  receivables: { invoice_id: number; invoice_number: string; client_name: string; due_date: string | null; overdue: boolean; balance_due: string }[];
  payables_total: string;
  payables: { bill_id: number; vendor_name: string; vendor_reference: string; due_date: string | null; overdue: boolean; balance_due: string }[];
  basis: string;
};
type JournalLineInput = { account_id: number | null; debit: string; credit: string; memo: string };

const tabs = ["Ledger", "Receivables & payables", "Tax & currencies", "Reporting & mappings"] as const;
type Tab = (typeof tabs)[number];
const mappingRoles: { key: MappingRole; label: string }[] = [
  { key: "accounts_receivable", label: "Accounts receivable" },
  { key: "revenue", label: "Revenue" },
  { key: "cash", label: "Cash" },
  { key: "accounts_payable", label: "Accounts payable" },
  { key: "project_expense", label: "Project expenses" },
  { key: "expense_payable", label: "Expense payable" },
  { key: "inventory", label: "Inventory (asset)" },
  { key: "cost_of_sales", label: "Cost of sales (expense)" },
  { key: "goods_received_not_invoiced", label: "Goods received not invoiced (liability)" },
  { key: "inventory_adjustment", label: "Inventory adjustments (expense)" },
  { key: "purchase_price_variance", label: "Purchase price variance (expense)" },
  { key: "tax_payable", label: "Tax payable (liability)" },
  { key: "retention_receivable", label: "Construction: retention receivable (asset)" },
  { key: "retention_payable", label: "Construction: retention payable (liability)" },
  { key: "advance_received", label: "Construction: advance received (liability)" },
  { key: "contract_wip", label: "Construction: contract work in progress (asset)" },
  { key: "payment_clearing", label: "E-commerce: payment provider clearing (asset)" },
  { key: "payment_fees", label: "E-commerce: payment provider fees (expense)" },
  { key: "gift_card_liability", label: "E-commerce: gift cards owed to their holders (liability)" },
];
const tab = ref<Tab>("Ledger");
const currencies = ref<Currency[]>([]);
const accounts = ref<Account[]>([]);
const mappings = ref<Record<MappingRole, number | null>>({ accounts_receivable: null, revenue: null, cash: null, accounts_payable: null, project_expense: null, expense_payable: null, inventory: null, cost_of_sales: null, goods_received_not_invoiced: null, inventory_adjustment: null, purchase_price_variance: null, tax_payable: null, retention_receivable: null, retention_payable: null, advance_received: null, contract_wip: null, payment_clearing: null, payment_fees: null, gift_card_liability: null });
const financialStatements = ref<FinancialStatements | null>(null);
const reconciliation = ref<Reconciliation | null>(null);
const periods = ref<Period[]>([]);
const taxCodes = ref<TaxCode[]>([]);
const bills = ref<Bill[]>([]);
const trialBalance = ref<TrialBalance | null>(null);
const journalEntries = ref<JournalEntrySummary[]>([]);
const arApReport = ref<ArApReport | null>(null);
const isLoading = ref(true);
const isSaving = ref(false);
const errorMessage = ref("");
const noticeMessage = ref("");

const accountCode = ref("");
const accountName = ref("");
const accountType = ref("asset");
const accountTypes = ["asset", "liability", "equity", "revenue", "expense"];
const periodName = ref("");
const periodStart = ref("");
const periodEnd = ref("");
const journalDate = ref("");
const journalDescription = ref("");
const journalCurrency = ref(getOrganizationDefaultCurrency());
const journalLines = ref<JournalLineInput[]>([
  { account_id: null, debit: "", credit: "", memo: "" },
  { account_id: null, debit: "", credit: "", memo: "" },
]);
const isOpeningBalance = ref(false);
const reportCurrency = ref(getOrganizationDefaultCurrency());
const reportFrom = ref("");
const reportTo = ref("");
const taxCode = ref("");
const taxName = ref("");
const taxRate = ref("");
const vendorName = ref("");
const vendorReference = ref("");
const billCurrency = ref(getOrganizationDefaultCurrency());
const billTotal = ref("");
const purchaseOrders = ref<PurchaseOrderOption[]>([]);
const billPurchaseOrderId = ref<number | null>(null);
const billOverrideReason = ref("");
const billDate = ref("");
const billDueDate = ref("");
const paymentAmounts = ref<Record<number, string>>({});
const paymentDates = ref<Record<number, string>>({});
const paymentReferences = ref<Record<number, string>>({});

function parseMinor(value: string): bigint | null {
  const match = /^(0|[1-9]\d*)(?:\.(\d{1,2}))?$/.exec(value);
  if (!match) return null;
  return BigInt(match[1]) * 100n + BigInt((match[2] ?? "").padEnd(2, "0"));
}

function formatMinor(value: bigint): string {
  return `${value / 100n}.${String(value % 100n).padStart(2, "0")}`;
}

const journalDebitTotal = computed(() => journalLines.value.reduce((sum, line) => sum + (parseMinor(line.debit) ?? 0n), 0n));
const journalCreditTotal = computed(() => journalLines.value.reduce((sum, line) => sum + (parseMinor(line.credit) ?? 0n), 0n));
const journalBalanced = computed(() => journalDebitTotal.value > 0n && journalDebitTotal.value === journalCreditTotal.value);

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const token = localStorage.getItem("crm_token");
  const response = await fetch(`/api${path}`, {
    ...options,
    headers: {
      "Content-Type": "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...options.headers,
    },
  });
  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as { error?: string } | null;
    throw new Error(payload?.error ?? "Unable to complete the finance request.");
  }
  return response.status === 204 ? (undefined as T) : ((await response.json()) as T);
}

async function loadFinance() {
  isLoading.value = true;
  errorMessage.value = "";
  try {
    const [loadedCurrencies, loadedAccounts, loadedPeriods, loadedTaxCodes, loadedBills, mappingResponse, loadedEntries] = await Promise.all([
      request<Currency[]>("/finance/currencies"),
      request<Account[]>("/finance/accounts"),
      request<Period[]>("/finance/periods"),
      request<TaxCode[]>("/finance/tax-codes"),
      request<Bill[]>("/finance/payables"),
      request<MappingResponse>("/finance/account-mappings"),
      request<JournalEntrySummary[]>("/finance/journal-entries"),
    ]);
    currencies.value = loadedCurrencies;
    accounts.value = loadedAccounts;
    periods.value = loadedPeriods;
    taxCodes.value = loadedTaxCodes;
    bills.value = loadedBills;
    mappings.value = mappingResponse.mappings;
    journalEntries.value = loadedEntries;
    await Promise.all([loadTrialBalance(), loadArAp(), loadStatements(), loadReconciliation(), loadPurchaseOrders()]);
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load finance records.";
  } finally {
    isLoading.value = false;
  }
}

onMounted(loadFinance);

async function submit<T>(path: string, body: unknown, successMessage: string, method = "POST"): Promise<T | null> {
  isSaving.value = true;
  errorMessage.value = "";
  noticeMessage.value = "";
  try {
    const result = await request<T>(path, { method, body: JSON.stringify(body) });
    noticeMessage.value = successMessage;
    return result;
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to save the finance record.";
    return null;
  } finally {
    isSaving.value = false;
  }
}

async function createAccount() {
  if (!accountCode.value.trim() || !accountName.value.trim()) {
    errorMessage.value = "Enter an account code and name.";
    return;
  }
  const account = await submit<Account>("/finance/accounts", { code: accountCode.value, name: accountName.value, type: accountType.value }, "Ledger account created.");
  if (account) {
    accounts.value.push(account);
    accounts.value.sort((left, right) => left.code.localeCompare(right.code));
    accountCode.value = "";
    accountName.value = "";
  }
}

async function createPeriod() {
  const period = await submit<Period>("/finance/periods", { name: periodName.value, starts_on: periodStart.value, ends_on: periodEnd.value }, "Fiscal period created.");
  if (period) {
    periods.value.push(period);
    periods.value.sort((left, right) => left.starts_on.localeCompare(right.starts_on));
    periodName.value = "";
    periodStart.value = "";
    periodEnd.value = "";
  }
}

async function closePeriod(period: Period) {
  const reason = window.prompt(`Why are you closing ${period.name}?`);
  if (!reason?.trim()) return;
  const updated = await submit<Period>(`/finance/periods/${period.id}/close`, { reason: reason.trim() }, `${period.name} closed.`);
  if (updated) periods.value = periods.value.map((item) => item.id === updated.id ? updated : item);
}

async function reopenPeriod(period: Period) {
  const reason = window.prompt(`Why are you reopening ${period.name}?`);
  if (!reason?.trim()) return;
  const updated = await submit<Period>(`/finance/periods/${period.id}/reopen`, { reason: reason.trim() }, `${period.name} reopened.`);
  if (updated) periods.value = periods.value.map((item) => item.id === updated.id ? updated : item);
}

async function saveMappings() {
  const response = await submit<{ mappings: Record<MappingRole, number | null> }>("/finance/account-mappings", mappings.value, "Finance account mappings saved.", "PUT");
  if (response) mappings.value = response.mappings;
}

function addJournalLine() {
  journalLines.value.push({ account_id: null, debit: "", credit: "", memo: "" });
}

function removeJournalLine(index: number) {
  if (journalLines.value.length > 2) journalLines.value.splice(index, 1);
}

async function postJournalEntry() {
  if (!journalDate.value || !journalDescription.value.trim() || !journalBalanced.value) {
    errorMessage.value = "Provide an entry date and description, then balance the debit and credit totals.";
    return;
  }
  const payloadLines = [];
  for (const line of journalLines.value) {
    const debit = parseMinor(line.debit);
    const credit = parseMinor(line.credit);
    if (line.account_id === null || debit === null || credit === null || ((debit > 0n) === (credit > 0n))) {
      errorMessage.value = "Each line needs an account and exactly one positive debit or credit amount.";
      return;
    }
    if (debit > BigInt(Number.MAX_SAFE_INTEGER) || credit > BigInt(Number.MAX_SAFE_INTEGER)) {
      errorMessage.value = "Journal line amount is too large.";
      return;
    }
    payloadLines.push({ account_id: line.account_id, debit_minor: Number(debit), credit_minor: Number(credit), memo: line.memo.trim() || journalDescription.value.trim() });
  }
  const entry = await submit<{ entry_number: string }>(isOpeningBalance.value ? "/finance/opening-balances" : "/finance/journal-entries", {
    entry_date: journalDate.value,
    description: journalDescription.value,
    currency: journalCurrency.value,
    lines: payloadLines,
  }, "Journal entry posted.");
  if (entry) {
    journalDescription.value = "";
    isOpeningBalance.value = false;
    journalLines.value = [
      { account_id: null, debit: "", credit: "", memo: "" },
      { account_id: null, debit: null as unknown as string, credit: "", memo: "" },
    ];
    await loadTrialBalance();
    journalEntries.value = await request<JournalEntrySummary[]>("/finance/journal-entries");
  }
}

async function reverseJournalEntry(entry: JournalEntrySummary) {
  const reason = window.prompt(`Why are you reversing ${entry.entry_number ?? `entry ${entry.id}`}?`);
  if (!reason?.trim()) return;
  const reversed = await submit<JournalEntrySummary>(`/finance/journal-entries/${entry.id}/reverse`, {
    entry_date: new Date().toISOString().slice(0, 10),
    reason: reason.trim(),
  }, `Reversal created for ${entry.entry_number ?? `entry ${entry.id}`}.`);
  if (reversed) {
    journalEntries.value = await request<JournalEntrySummary[]>("/finance/journal-entries");
    await loadTrialBalance();
  }
}

async function loadTrialBalance() {
  const params = new URLSearchParams({ currency: reportCurrency.value });
  if (reportFrom.value) params.set("from", reportFrom.value);
  if (reportTo.value) params.set("to", reportTo.value);
  try {
    trialBalance.value = await request<TrialBalance>(`/finance/reports/trial-balance?${params.toString()}`);
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load trial balance.";
  }
}

type ControlBalance = { subledger: string; ledger: string | null; difference: string | null };
type SubledgerReconciliation = {
  currency: string;
  reconciled: boolean;
  receivables: ControlBalance;
  payables: ControlBalance;
  inventory: ControlBalance;
  goods_received_not_invoiced: ControlBalance;
  tax_payable: ControlBalance;
  missing_postings: { source_type: string; source_id: number; reference: string; expected: string }[];
  amount_mismatches: { source_type: string; source_id: number; reference: string; expected: string; posted: string }[];
  orphaned_postings: { source_type: string; source_id: number; entry_number: string | null; posted: string }[];
  basis: string;
};
const subledger = ref<SubledgerReconciliation | null>(null);

async function loadSubledger() {
  try {
    subledger.value = await request<SubledgerReconciliation>(`/finance/reports/subledger-reconciliation?currency=${reportCurrency.value}`);
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load the sub-ledger reconciliation.";
  }
}

async function loadArAp() {
  void loadSubledger();
  try {
    arApReport.value = await request<ArApReport>(`/finance/reports/receivables-payables?currency=${reportCurrency.value}`);
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load receivables and payables.";
  }
}

async function loadStatements() {
  const params = new URLSearchParams({ currency: reportCurrency.value });
  if (reportFrom.value) params.set("from", reportFrom.value);
  if (reportTo.value) params.set("to", reportTo.value);
  try {
    financialStatements.value = await request<FinancialStatements>(`/finance/reports/financial-statements?${params.toString()}`);
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load financial summaries.";
  }
}

async function loadReconciliation() {
  try {
    reconciliation.value = await request<Reconciliation>("/finance/reports/reconciliation");
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : "Unable to load posting reconciliation.";
  }
}

async function createTaxCode() {
  const tax = await submit<TaxCode>("/finance/tax-codes", { code: taxCode.value, name: taxName.value, rate_percent: taxRate.value }, "Tax code configured.");
  if (tax) {
    taxCodes.value.push(tax);
    taxCodes.value.sort((left, right) => left.code.localeCompare(right.code));
    taxCode.value = "";
    taxName.value = "";
    taxRate.value = "";
  }
}

function pickPurchaseOrder() {
  const order = purchaseOrders.value.find((item) => item.id === billPurchaseOrderId.value);
  if (order) {
    vendorName.value = order.supplier_name;
    billCurrency.value = order.currency;
  }
}

async function loadPurchaseOrders() {
  try {
    purchaseOrders.value = (await whenModule("inventory", () => request<PurchaseOrderOption[]>("/inventory/purchase-orders"), [])).filter((order) => ["open", "partially_received", "received"].includes(order.status));
  } catch {
    purchaseOrders.value = [];
  }
}

async function createBill() {
  if (billTotal.value === "" || parseMinor(billTotal.value) === null) {
    errorMessage.value = "Enter a valid bill total with at most two decimals.";
    return;
  }
  const bill = await submit<Bill>("/finance/payables", {
    vendor_name: vendorName.value,
    vendor_reference: vendorReference.value,
    currency: billCurrency.value,
    total: billTotal.value,
    bill_date: billDate.value,
    due_date: billDueDate.value || null,
    ...(billPurchaseOrderId.value !== null ? { purchase_order_id: billPurchaseOrderId.value, override_reason: billOverrideReason.value.trim() || null } : {}),
  }, "Vendor bill recorded.");
  if (bill) {
    bills.value.unshift(bill);
    vendorName.value = "";
    vendorReference.value = "";
    billTotal.value = "";
    billDueDate.value = "";
    billPurchaseOrderId.value = null;
    billOverrideReason.value = "";
    await loadArAp();
  }
}

async function recordBillPayment(bill: Bill) {
  const amount = paymentAmounts.value[bill.id] ?? "";
  if (parseMinor(amount) === null || parseMinor(amount)! < 1n) {
    errorMessage.value = "Enter a positive payment amount.";
    return;
  }
  const payment = await submit(`/finance/payables/${bill.id}/payments`, {
    amount,
    paid_at: paymentDates.value[bill.id] || new Date().toISOString().slice(0, 10),
    reference: paymentReferences.value[bill.id] || null,
  }, `Payment recorded for ${bill.vendor_name}.`);
  if (payment) {
    await loadFinance();
    await loadArAp();
  }
}
</script>

<template>
  <div class="page-content finance-page">
    <div class="page-heading">
      <div><p class="eyebrow">Finance operations</p><h1>Keep every entry accounted for.</h1></div>
    </div>

    <nav class="sales-tabs finance-tabs" aria-label="Finance sections">
      <button v-for="item in tabs" :key="item" type="button" :class="{ active: tab === item }" :aria-pressed="tab === item" @click="tab = item; errorMessage = ''; noticeMessage = ''">{{ item }}</button>
    </nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="noticeMessage" class="sales-notice" role="status">{{ noticeMessage }}</p>
    <div v-if="isLoading" class="empty-page"><h2>Loading finance records...</h2></div>

    <template v-else-if="tab === 'Ledger'">
      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Chart of accounts</p><h2>Account structure</h2></div></div>
        <form class="finance-inline-form" @submit.prevent="createAccount">
          <div><label for="account-code">Code</label><input id="account-code" v-model="accountCode" maxlength="32" required /></div>
          <div><label for="account-name">Name</label><input id="account-name" v-model="accountName" maxlength="160" required /></div>
          <div><label for="account-type">Type</label><select id="account-type" v-model="accountType"><option v-for="type in accountTypes" :key="type">{{ type }}</option></select></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Add account</button>
        </form>
        <div v-if="accounts.length" class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Code</th><th>Account</th><th>Type</th><th>State</th></tr></thead><tbody><tr v-for="account in accounts" :key="account.id"><td>{{ account.code }}</td><td>{{ account.name }}</td><td>{{ account.type }}</td><td>{{ account.active ? "Active" : "Inactive" }}</td></tr></tbody></table></div>
        <p v-else class="muted">No ledger accounts configured.</p>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Fiscal periods</p><h2>Open posting windows</h2></div></div>
        <form class="finance-inline-form" @submit.prevent="createPeriod">
          <div><label for="period-name">Name</label><input id="period-name" v-model="periodName" maxlength="80" placeholder="FY2026" required /></div>
          <div><label for="period-start">Starts</label><input id="period-start" v-model="periodStart" type="date" required /></div>
          <div><label for="period-end">Ends</label><input id="period-end" v-model="periodEnd" type="date" required /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Add period</button>
        </form>
        <div v-if="periods.length" class="finance-period-list"><article v-for="period in periods" :key="period.id"><div><strong>{{ period.name }}</strong><span>{{ period.starts_on }} to {{ period.ends_on }}</span></div><button v-if="!period.closed" class="edit-button danger-button" type="button" :disabled="isSaving" @click="closePeriod(period)">Close period</button><button v-else class="edit-button" type="button" :disabled="isSaving" @click="reopenPeriod(period)">Reopen period</button></article></div>
        <p v-else class="muted">No fiscal periods configured.</p>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">General ledger</p><h2>Post a balanced journal entry</h2></div></div>
        <form class="finance-journal-form" @submit.prevent="postJournalEntry">
          <div class="finance-inline-form">
            <div><label for="journal-date">Entry date</label><input id="journal-date" v-model="journalDate" type="date" required /></div>
            <div><label for="journal-description">Description</label><input id="journal-description" v-model="journalDescription" maxlength="255" required /></div>
            <div><label for="journal-currency">Currency</label><select id="journal-currency" v-model="journalCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }}</option></select></div>
            <label class="operations-checkbox"><input v-model="isOpeningBalance" type="checkbox" /> Opening balance (administrator)</label>
          </div>
          <div class="finance-journal-lines"><div class="finance-journal-header"><span>Account and memo</span><span>Debit</span><span>Credit</span><span></span></div>
            <div v-for="(line, index) in journalLines" :key="index" class="finance-journal-line">
              <div class="finance-journal-account"><select v-model.number="line.account_id" :aria-label="`Account for journal line ${index + 1}`"><option :value="null" disabled>Select account</option><option v-for="account in accounts.filter((item) => item.active)" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option></select><input v-model="line.memo" :aria-label="`Memo for journal line ${index + 1}`" placeholder="Line memo" /></div>
              <input v-model="line.debit" inputmode="decimal" :aria-label="`Debit for journal line ${index + 1}`" placeholder="0.00" />
              <input v-model="line.credit" inputmode="decimal" :aria-label="`Credit for journal line ${index + 1}`" placeholder="0.00" />
              <button class="close-button" type="button" :disabled="journalLines.length <= 2" :aria-label="`Remove journal line ${index + 1}`" @click="removeJournalLine(index)">&#10005;</button>
            </div>
          </div>
          <div class="finance-journal-summary"><button class="edit-button" type="button" @click="addJournalLine">Add line</button><span>Debits <strong>{{ formatMinor(journalDebitTotal) }} {{ journalCurrency }}</strong></span><span>Credits <strong>{{ formatMinor(journalCreditTotal) }} {{ journalCurrency }}</strong></span><span :class="journalBalanced ? 'finance-balanced' : 'finance-unbalanced'">{{ journalBalanced ? "Balanced" : "Not balanced" }}</span></div>
          <div class="task-form-actions"><button class="button article-submit" type="submit" :disabled="isSaving || !journalBalanced || accounts.filter((item) => item.active).length < 2">{{ isSaving ? "Posting..." : "Post journal entry" }}</button></div>
        </form>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Financial report</p><h2>Trial balance</h2></div></div>
        <form class="finance-report-filters" @submit.prevent="loadTrialBalance"><div><label for="trial-currency">Currency</label><select id="trial-currency" v-model="reportCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }}</option></select></div><div><label for="trial-from">From</label><input id="trial-from" v-model="reportFrom" type="date" /></div><div><label for="trial-to">To</label><input id="trial-to" v-model="reportTo" type="date" /></div><button class="edit-button" type="submit">Run report</button></form>
        <div v-if="trialBalance" class="finance-report-result"><p class="finance-report-basis">{{ trialBalance.basis }} <strong :class="trialBalance.balanced ? 'finance-balanced' : 'finance-unbalanced'">{{ trialBalance.balanced ? "Balanced" : "Out of balance" }}</strong></p><div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Account</th><th>Debit</th><th>Credit</th><th>Net debit</th></tr></thead><tbody><tr v-for="account in trialBalance.accounts" :key="account.account_id"><td>{{ account.code }} · {{ account.name }}</td><td>{{ account.debit }} {{ reportCurrency }}</td><td>{{ account.credit }} {{ reportCurrency }}</td><td>{{ account.balance }} {{ reportCurrency }}</td></tr><tr class="finance-table-total"><th>Total</th><th>{{ trialBalance.total_debits }} {{ reportCurrency }}</th><th>{{ trialBalance.total_credits }} {{ reportCurrency }}</th><th></th></tr></tbody></table></div></div>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Audit trail</p><h2>Posted journal entries</h2></div></div>
        <div v-if="journalEntries.length" class="finance-bill-list"><article v-for="entry in journalEntries" :key="entry.id"><div><p class="card-kicker">{{ entry.entry_number }} · {{ entry.entry_date }} · {{ entry.source_type }}</p><h3>{{ entry.description }}</h3><span>{{ entry.debit_total }} debits · {{ entry.credit_total }} credits · {{ entry.currency }}</span></div><button class="edit-button danger-button" type="button" :disabled="isSaving" @click="reverseJournalEntry(entry)">Reverse</button></article></div><p v-else class="muted">No journal entries posted.</p>
      </section>
    </template>

    <template v-else-if="tab === 'Receivables & payables'">
      <SubcontractPayablesPanel v-if="hasModule('subcontracting')" @billed="loadFinance" />
      <ConstructionFinancePanel v-if="hasModule('construction')" />
      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Accounts payable</p><h2>Record a vendor bill</h2></div></div>
        <form class="finance-inline-form finance-bill-form" @submit.prevent="createBill">
          <div><label for="bill-po">Purchase order (three-way match)</label><select id="bill-po" v-model.number="billPurchaseOrderId" @change="pickPurchaseOrder"><option :value="null">None (not matched)</option><option v-for="order in purchaseOrders" :key="order.id" :value="order.id">{{ order.order_number }} · {{ order.supplier_name }} · {{ order.total }} {{ order.currency }}</option></select></div><div v-if="billPurchaseOrderId !== null"><label for="bill-override">Override reason (only if the bill exceeds goods received)</label><input id="bill-override" v-model="billOverrideReason" maxlength="500" /></div>
          <div><label for="vendor-name">Vendor</label><input id="vendor-name" v-model="vendorName" maxlength="255" required /></div><div><label for="vendor-reference">Reference</label><input id="vendor-reference" v-model="vendorReference" maxlength="80" required /></div><div><label for="bill-currency">Currency</label><select id="bill-currency" v-model="billCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }}</option></select></div><div><label for="bill-total">Total</label><input id="bill-total" v-model="billTotal" inputmode="decimal" placeholder="0.00" required /></div><div><label for="bill-date">Bill date</label><input id="bill-date" v-model="billDate" type="date" required /></div><div><label for="bill-due">Due date</label><input id="bill-due" v-model="billDueDate" type="date" /></div><button class="edit-button" type="submit" :disabled="isSaving">Record bill</button>
        </form>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Operational balances</p><h2>Receivables and payables</h2></div></div>
        <form class="finance-report-filters" @submit.prevent="loadArAp"><div><label for="arap-currency">Currency</label><select id="arap-currency" v-model="reportCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }}</option></select></div><button class="edit-button" type="submit">Refresh balances</button></form>
        <p class="finance-report-basis">{{ arApReport?.basis ?? "Balances are derived from issued invoices, invoice receipts, vendor bills, and bill payments. This is not a GL reconciliation." }}</p>
        <div class="finance-arap-grid">
          <section><div class="finance-section-heading"><div><p class="card-kicker">Accounts receivable</p><h2>{{ arApReport?.receivables_total ?? "0.00" }} {{ reportCurrency }}</h2></div></div><div v-if="arApReport?.receivables.length" class="finance-balance-list"><article v-for="item in arApReport.receivables" :key="item.invoice_id"><div><strong>{{ item.client_name }}</strong><span>{{ item.invoice_number }} · {{ item.due_date ?? "No due date" }}<em v-if="item.overdue">Overdue</em></span></div><strong>{{ item.balance_due }} {{ reportCurrency }}</strong></article></div><p v-else class="muted">No outstanding receivables.</p></section>
          <section><div class="finance-section-heading"><div><p class="card-kicker">Accounts payable</p><h2>{{ arApReport?.payables_total ?? "0.00" }} {{ reportCurrency }}</h2></div></div><div v-if="arApReport?.payables.length" class="finance-balance-list"><article v-for="item in arApReport.payables" :key="item.bill_id"><div><strong>{{ item.vendor_name }}</strong><span>{{ item.vendor_reference }} · {{ item.due_date ?? "No due date" }}<em v-if="item.overdue">Overdue</em></span></div><strong>{{ item.balance_due }} {{ reportCurrency }}</strong></article></div><p v-else class="muted">No outstanding payables.</p></section>
        </div>
        <div class="finance-report-result" aria-label="Sub-ledger reconciliation">
          <div class="finance-section-heading"><div><p class="card-kicker">Reconciliation</p><h2>Sub-ledgers vs general ledger <strong v-if="subledger" :class="subledger.reconciled ? 'finance-balanced' : 'finance-unbalanced'">{{ subledger.reconciled ? "Reconciled" : "Differences found" }}</strong></h2></div></div>
          <div v-if="subledger" class="finance-table-wrap">
            <table class="finance-table">
              <thead><tr><th>Control account</th><th>Sub-ledger</th><th>Ledger</th><th>Difference</th></tr></thead>
              <tbody>
                <tr><td>Receivables</td><td>{{ subledger.receivables.subledger }} {{ reportCurrency }}</td><td>{{ subledger.receivables.ledger ?? "No mapping" }}</td><td>{{ subledger.receivables.difference ?? "n/a" }}</td></tr>
                <tr><td>Payables</td><td>{{ subledger.payables.subledger }} {{ reportCurrency }}</td><td>{{ subledger.payables.ledger ?? "No mapping" }}</td><td>{{ subledger.payables.difference ?? "n/a" }}</td></tr>
                <tr><td>Inventory</td><td>{{ subledger.inventory.subledger }} {{ reportCurrency }}</td><td>{{ subledger.inventory.ledger ?? "No mapping" }}</td><td>{{ subledger.inventory.difference ?? "n/a" }}</td></tr>
                <tr><td>Tax payable (output tax)</td><td>{{ subledger.tax_payable.subledger }} {{ reportCurrency }}</td><td>{{ subledger.tax_payable.ledger ?? "No mapping" }}</td><td>{{ subledger.tax_payable.difference ?? "n/a" }}</td></tr>
                <tr><td>Goods received not invoiced</td><td>{{ subledger.goods_received_not_invoiced.subledger }} {{ reportCurrency }}</td><td>{{ subledger.goods_received_not_invoiced.ledger ?? "No mapping" }}</td><td>{{ subledger.goods_received_not_invoiced.difference ?? "n/a" }}</td></tr>
              </tbody>
            </table>
            <p v-if="subledger.missing_postings.length" class="error">{{ subledger.missing_postings.length }} source record(s) have no journal posting:
              <span v-for="item in subledger.missing_postings" :key="`${item.source_type}-${item.source_id}`"> {{ item.source_type.replace("_", " ") }} {{ item.reference }} ({{ item.expected }});</span></p>
            <p v-if="subledger.amount_mismatches.length" class="error">Posted amount differs from the source:
              <span v-for="item in subledger.amount_mismatches" :key="`${item.source_type}-${item.source_id}`"> {{ item.source_type.replace("_", " ") }} {{ item.reference }} expected {{ item.expected }}, posted {{ item.posted }};</span></p>
            <p v-if="subledger.orphaned_postings.length" class="error">Postings whose source record no longer exists:
              <span v-for="item in subledger.orphaned_postings" :key="`${item.source_type}-${item.source_id}`"> {{ item.entry_number ?? item.source_type }} ({{ item.posted }});</span></p>
            <p class="finance-report-basis">{{ subledger.basis }}</p>
          </div>
        </div>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Vendor bills</p><h2>Payment tracking</h2></div></div>
        <div v-if="bills.length" class="finance-bill-list"><article v-for="bill in bills" :key="bill.id"><div class="finance-bill-heading"><div><p class="card-kicker">{{ bill.vendor_reference }} · {{ bill.status }} · {{ bill.bill_date }}</p><h3>{{ bill.vendor_name }}</h3><span>{{ bill.paid_total }} paid · {{ bill.balance_due }} due · {{ bill.currency }}</span><span v-if="bill.purchase_order_number"> · {{ bill.purchase_order_number }} <em :class="bill.match_status === 'exception' ? 'finance-unbalanced' : 'finance-balanced'">{{ bill.match_status }}</em><template v-if="bill.match_note"> ({{ bill.match_note }})</template></span></div><strong>{{ bill.total }} {{ bill.currency }}</strong></div><form v-if="bill.balance_due !== '0.00'" class="finance-inline-form finance-payment-form" @submit.prevent="recordBillPayment(bill)"><div><label :for="`bill-payment-${bill.id}`">Payment amount</label><input :id="`bill-payment-${bill.id}`" v-model="paymentAmounts[bill.id]" inputmode="decimal" placeholder="0.00" required /></div><div><label :for="`bill-payment-date-${bill.id}`">Payment date</label><input :id="`bill-payment-date-${bill.id}`" v-model="paymentDates[bill.id]" type="date" required /></div><div><label :for="`bill-payment-ref-${bill.id}`">Reference</label><input :id="`bill-payment-ref-${bill.id}`" v-model="paymentReferences[bill.id]" maxlength="120" /></div><button class="edit-button" type="submit" :disabled="isSaving">Record payment</button></form></article></div><p v-else class="muted">No vendor bills recorded.</p>
      </section>
    </template>

    <template v-else-if="tab === 'Tax & currencies'">
      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Tax configuration</p><h2>Reference rates</h2></div></div>
        <p class="finance-report-basis">Rates are stored as configuration only. They are not automatically applied to products, quotes, invoices, or filings.</p>
        <form class="finance-inline-form" @submit.prevent="createTaxCode"><div><label for="tax-code">Code</label><input id="tax-code" v-model="taxCode" maxlength="32" required /></div><div><label for="tax-name">Name</label><input id="tax-name" v-model="taxName" maxlength="160" required /></div><div><label for="tax-rate">Rate (%)</label><input id="tax-rate" v-model="taxRate" inputmode="decimal" placeholder="21.00" required /></div><button class="edit-button" type="submit" :disabled="isSaving">Add tax code</button></form>
        <div v-if="taxCodes.length" class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Code</th><th>Name</th><th>Rate</th><th>State</th></tr></thead><tbody><tr v-for="tax in taxCodes" :key="tax.id"><td>{{ tax.code }}</td><td>{{ tax.name }}</td><td>{{ tax.rate_percent }}%</td><td>{{ tax.active ? "Active" : "Inactive" }}</td></tr></tbody></table></div><p v-else class="muted">No tax codes configured.</p>
      </section>
      <section class="finance-section"><div class="finance-section-heading"><div><p class="card-kicker">Currencies</p><h2>Supported transaction currencies</h2></div></div><div class="finance-currency-list"><article v-for="currency in currencies" :key="currency.code"><strong>{{ currency.code }}</strong><span>{{ currency.name }}</span><span>{{ currency.minor_unit }} minor digits</span></article></div><p class="finance-report-basis">Transactions and reports remain in their original currency. Exchange rates, revaluation, and cross-currency consolidation are not implemented.</p></section>
    </template>

    <template v-else>
      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Automatic posting</p><h2>Map finance roles to ledger accounts</h2></div></div>
        <p class="finance-report-basis">Mappings control automatic postings for invoices, receipts, vendor bills, approved expenses, and payments. Configure active accounts of the required types before recording these transactions.</p>
        <form class="finance-inline-form" @submit.prevent="saveMappings">
          <div v-for="role in mappingRoles" :key="role.key"><label :for="`mapping-${role.key}`">{{ role.label }}</label><select :id="`mapping-${role.key}`" v-model.number="mappings[role.key]"><option :value="null">Not configured</option><option v-for="account in accounts.filter((item) => item.active)" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }} ({{ account.type }})</option></select></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Save mappings</button>
        </form>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Operational reporting</p><h2>Financial summaries</h2></div></div>
        <form class="finance-report-filters" @submit.prevent="loadStatements"><div><label for="statements-currency">Currency</label><select id="statements-currency" v-model="reportCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }}</option></select></div><div><label for="statements-from">From</label><input id="statements-from" v-model="reportFrom" type="date" /></div><div><label for="statements-to">To</label><input id="statements-to" v-model="reportTo" type="date" /></div><button class="edit-button" type="submit">Run summaries</button></form>
        <p class="finance-report-basis">{{ financialStatements?.basis ?? "These reports summarize posted entries only." }}</p>
        <div v-if="financialStatements" class="finance-arap-grid">
          <section><p class="card-kicker">Profit and loss · {{ financialStatements.currency }}</p><p>Revenue <strong>{{ financialStatements.profit_and_loss.revenue }}</strong></p><p>Expenses <strong>{{ financialStatements.profit_and_loss.expenses }}</strong></p><h3>Net income {{ financialStatements.profit_and_loss.net_income }}</h3></section>
          <section><p class="card-kicker">Balance sheet · {{ financialStatements.currency }}</p><p>Assets <strong>{{ financialStatements.balance_sheet.assets }}</strong></p><p>Liabilities and equity <strong>{{ financialStatements.balance_sheet.liabilities_and_equity }}</strong></p><strong :class="financialStatements.balance_sheet.balanced ? 'finance-balanced' : 'finance-unbalanced'">{{ financialStatements.balance_sheet.balanced ? "Balanced" : "Out of balance" }}</strong></section>
          <section><p class="card-kicker">Cash movement · {{ financialStatements.currency }}</p><p>Inflows {{ financialStatements.cash_flow.cash_inflows }}</p><p>Outflows {{ financialStatements.cash_flow.cash_outflows }}</p><h3>Net {{ financialStatements.cash_flow.net_cash_change }}</h3><p class="finance-report-basis">{{ financialStatements.cash_flow.basis }}</p></section>
        </div>
      </section>

      <section class="finance-section">
        <div class="finance-section-heading"><div><p class="card-kicker">Posting reconciliation</p><h2>{{ reconciliation?.reconciled ? "All source records have journal entries" : `${reconciliation?.missing_count ?? 0} records missing postings` }}</h2></div><button class="edit-button" type="button" @click="loadReconciliation">Refresh</button></div>
        <p class="finance-report-basis">{{ reconciliation?.basis }}</p>
        <div v-if="reconciliation?.missing_postings.length" class="finance-balance-list"><article v-for="item in reconciliation.missing_postings" :key="`${item.source_type}-${item.reference}`"><div><strong>{{ item.source_type }}</strong><span>{{ item.reference }}</span></div><strong>{{ item.amount }} {{ item.currency }}</strong></article></div>
      </section>
    </template>
  </div>
</template>