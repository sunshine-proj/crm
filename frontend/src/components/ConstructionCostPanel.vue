<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { amountTone, parseAmount, templateLines, transferStatusLabels, type Allocations, type CostCodeTemplate, type BudgetTransfer, type Contract, type CostCode, type CostReport, type CostSources, type CostRow, type ForecastEntry } from "../lib/construction";
import { hasModule } from "../lib/modules";

type Importable = { estimate_id: number; deal_title: string; title: string; version: number; currency: string; price: string };

const props = defineProps<{ projectId: number; contract: Contract | null; costCodes: CostCode[] }>();
const emit = defineEmits<{ changed: [] }>();

const report = ref<CostReport | null>(null);
const allocations = ref<Allocations | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const terms = reactive({ currency: "EUR", retention_percent: "", tax_code: "", client_reference: "", practical_completion_date: "", defects_liability_end_date: "", advance_amount: "", advance_recovery_percent: "" });
const transfers = ref<BudgetTransfer[]>([]);
const transfer = reactive({ from: "", to: "", amount: "", reason: "" });
const transferComments = reactive<Record<number, string>>({});
const history = ref<{ code: CostCode; entries: ForecastEntry[] } | null>(null);
const sources = ref<{ row: CostRow; data: CostSources } | null>(null);
const importable = ref<Importable[]>([]);
const newItem = reactive({ code: "", description: "", amount: "", cost_code_id: "" });
const newCode = reactive({ code: "", name: "", budget: "" });
const templates = ref<CostCodeTemplate[]>([]);
const templateId = ref("");
const templateName = ref("");
const forecasts = reactive<Record<number, string>>({});
const budgets = reactive<Record<number, string>>({});
const locked = computed(() => props.contract?.billing_started ?? false);
const codeLabel = (id: number | null) => props.costCodes.find((code) => code.id === id)?.code ?? "—";
const base = computed(() => `/construction/projects/${props.projectId}`);

function syncTerms() {
  const contract = props.contract;
  Object.assign(terms, {
    currency: contract?.currency ?? "EUR",
    retention_percent: contract?.retention_percent ?? "",
    tax_code: contract?.tax_code ?? "",
    client_reference: contract?.client_reference ?? "",
    practical_completion_date: contract?.practical_completion_date ?? "",
    defects_liability_end_date: contract?.defects_liability_end_date ?? "",
    advance_amount: contract && contract.advance_amount !== "0.00" ? contract.advance_amount : "",
    advance_recovery_percent: contract && contract.advance_recovery_percent !== "0.00" ? contract.advance_recovery_percent : "",
  });
  for (const code of props.costCodes) {
    forecasts[code.id] = code.forecast_to_complete ?? "";
    budgets[code.id] = code.budget;
  }
}

async function loadReport() {
  if (!props.contract) return;
  try {
    const [loadedReport, loadedAllocations, loadedTransfers] = await Promise.all([
      apiRequest<CostReport>(`${base.value}/cost-report`),
      apiRequest<Allocations>(`${base.value}/allocations`),
      apiRequest<BudgetTransfer[]>(`${base.value}/budget-transfers`),
    ]);
    report.value = loadedReport;
    allocations.value = loadedAllocations;
    importable.value = hasModule("estimating") && props.contract.items.length === 0 ? await apiRequest<Importable[]>(`${base.value}/importable-estimates`).catch(() => []) : [];
    transfers.value = loadedTransfers;
    templates.value = await apiRequest<CostCodeTemplate[]>("/construction/cost-code-templates").catch(() => []);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the cost report.");
  }
}

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    emit("changed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

function saveTerms() {
  const body = { ...terms, advance_amount: terms.advance_amount.trim() || "0", advance_recovery_percent: terms.advance_recovery_percent.trim() || "0", retention_percent: terms.retention_percent.trim() || null, tax_code: terms.tax_code.trim() || null, client_reference: terms.client_reference.trim() || null, practical_completion_date: terms.practical_completion_date || null, defects_liability_end_date: terms.defects_liability_end_date || null };
  return run(() => apiRequest(`${base.value}/contract`, { method: "PUT", body: JSON.stringify(body) }), "Contract saved.");
}

function addItem() {
  if (parseAmount(newItem.amount) === null) {
    errorMessage.value = "Item amounts are non-negative with at most two decimals.";
    return;
  }
  const body = { code: newItem.code, description: newItem.description, amount: newItem.amount.trim(), cost_code_id: newItem.cost_code_id ? Number(newItem.cost_code_id) : null };
  return run(async () => {
    await apiRequest(`${base.value}/contract/items`, { method: "POST", body: JSON.stringify(body) });
    Object.assign(newItem, { code: "", description: "", amount: "", cost_code_id: "" });
  }, "Contract item added.");
}

function removeItem(id: number) {
  return run(() => apiRequest(`/construction/contract-items/${id}`, { method: "DELETE" }), "Contract item removed.");
}

function addCostCode() {
  return run(async () => {
    await apiRequest(`${base.value}/cost-codes`, { method: "POST", body: JSON.stringify({ code: newCode.code, name: newCode.name, budget: newCode.budget.trim() || "0" }) });
    Object.assign(newCode, { code: "", name: "", budget: "" });
  }, "Cost code added.");
}

async function applyTemplate() {
  const template = templates.value.find((item) => String(item.id) === templateId.value);
  if (!template) return;
  let message = "";
  await run(async () => {
    const result = await apiRequest<{ created: number; skipped: number }>(`${base.value}/cost-codes/from-template`, { method: "POST", body: JSON.stringify({ template_id: template.id }) });
    templateId.value = "";
    message = `${result.created} cost code${result.created === 1 ? "" : "s"} added from ${template.name}${result.skipped ? `; ${result.skipped} already existed` : ""}.`;
  }, "");
  if (message) notice.value = message;
}

function saveAsTemplate() {
  const name = templateName.value.trim();
  const existing = templates.value.find((item) => item.name.toLowerCase() === name.toLowerCase());
  const body = JSON.stringify({ name, lines: templateLines(props.costCodes) });
  return run(async () => {
    await apiRequest(existing ? `/construction/cost-code-templates/${existing.id}` : "/construction/cost-code-templates", { method: existing ? "PUT" : "POST", body });
    templateName.value = "";
    templates.value = await apiRequest<CostCodeTemplate[]>("/construction/cost-code-templates");
  }, existing ? `Template ${name} replaced with this project's cost codes.` : `Template ${name} saved.`);
}

function saveBudget(code: CostCode) {
  return run(() => apiRequest(`/construction/cost-codes/${code.id}`, { method: "PUT", body: JSON.stringify({ budget: budgets[code.id].trim() }) }), `Budget of ${code.code} saved.`);
}

function saveForecast(code: CostCode) {
  const value = forecasts[code.id].trim();
  return run(() => apiRequest(`/construction/cost-codes/${code.id}/forecast`, { method: "PUT", body: JSON.stringify({ forecast_to_complete: value === "" ? null : value }) }), `Forecast of ${code.code} saved.`);
}

function removeCostCode(code: CostCode) {
  return run(() => apiRequest(`/construction/cost-codes/${code.id}`, { method: "DELETE" }), `Cost code ${code.code} removed.`);
}

function importEstimate(option: Importable) {
  return run(() => apiRequest(`${base.value}/import-estimate`, { method: "POST", body: JSON.stringify({ estimate_id: option.estimate_id }) }), `Imported v${option.version} of "${option.title}" as contract items and cost-code budgets.`);
}

async function showSources(row: CostRow) {
  if (sources.value && sources.value.row.cost_code_id === row.cost_code_id) {
    sources.value = null;
    return;
  }
  try {
    const query = row.cost_code_id === null ? "" : `?cost_code_id=${row.cost_code_id}`;
    sources.value = { row, data: await apiRequest<CostSources>(`${base.value}/cost-report/sources${query}`) };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the cost sources.");
  }
}

async function showHistory(code: CostCode) {
  if (history.value?.code.id === code.id) {
    history.value = null;
    return;
  }
  try {
    history.value = { code, entries: await apiRequest<ForecastEntry[]>(`/construction/cost-codes/${code.id}/forecast-history`) };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the forecast history.");
  }
}

function requestTransfer() {
  const body = { from_cost_code_id: Number(transfer.from), to_cost_code_id: Number(transfer.to), amount: transfer.amount.trim(), reason: transfer.reason };
  return run(async () => {
    await apiRequest(`${base.value}/budget-transfers`, { method: "POST", body: JSON.stringify(body) });
    Object.assign(transfer, { from: "", to: "", amount: "", reason: "" });
  }, "Budget transfer requested; another quantity surveyor decides it.");
}

function decideTransfer(item: BudgetTransfer, decision: "approved" | "rejected") {
  return run(() => apiRequest(`/construction/budget-transfers/${item.id}/decision`, { method: "POST", body: JSON.stringify({ decision, comment: transferComments[item.id]?.trim() || null }) }), `Transfer ${decision}.`);
}

function allocate(kind: "tasks" | "expenses", id: number, value: string) {
  return run(() => apiRequest(`/construction/${kind}/${id}/cost-code`, { method: "PUT", body: JSON.stringify({ cost_code_id: value ? Number(value) : null }) }), "Allocation saved.");
}

onMounted(() => {
  syncTerms();
  void loadReport();
});
watch(() => [props.contract, props.costCodes], () => {
  syncTerms();
  void loadReport();
});
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section class="construction-section" aria-labelledby="contract-terms">
      <h3 id="contract-terms">Contract terms</h3>
      <p v-if="!contract" class="muted">No contract yet. Choose the currency and retention to start; the project must be linked to a client.</p>
      <form class="finance-inline-form construction-form" @submit.prevent="saveTerms">
        <div><label for="contract-currency">Currency</label><select id="contract-currency" v-model="terms.currency" :disabled="!!contract && (contract.items.length > 0 || costCodes.length > 0)"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
        <div><label for="contract-retention">Retention (%)</label><input id="contract-retention" v-model="terms.retention_percent" inputmode="decimal" placeholder="Module default" :disabled="locked" /></div>
        <div><label for="contract-tax">Certificate tax code</label><input id="contract-tax" v-model="terms.tax_code" maxlength="16" placeholder="Default code" /></div>
        <div><label for="contract-reference">Client reference</label><input id="contract-reference" v-model="terms.client_reference" maxlength="120" /></div>
        <div><label for="contract-completion">Practical completion</label><input id="contract-completion" v-model="terms.practical_completion_date" type="date" /></div>
        <div><label for="contract-defects">Defects period ends</label><input id="contract-defects" v-model="terms.defects_liability_end_date" type="date" /></div>
        <div><label for="contract-advance">Advance payment</label><input id="contract-advance" v-model="terms.advance_amount" inputmode="decimal" placeholder="None" :disabled="!!contract?.advance_invoice_id" /></div>
        <div><label for="contract-recovery">Advance recovery (% of certified)</label><input id="contract-recovery" v-model="terms.advance_recovery_percent" inputmode="decimal" :disabled="!!contract?.advance_invoice_id" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">{{ contract ? "Save terms" : "Create contract" }}</button>
      </form>
      <p class="muted">A reverse-charge tax code puts no tax on certificate invoices; it must exist under Settings → Jurisdiction. Retention and the baseline lock once the first payment application is submitted.</p>
    </section>

    <template v-if="contract">
      <section class="construction-section" aria-labelledby="cost-codes-heading">
        <h3 id="cost-codes-heading">Cost codes</h3>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Original budget</th><th scope="col">Forecast to complete</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="code in costCodes" :key="code.id">
                <th scope="row">{{ code.code }}</th>
                <td>{{ code.name }}</td>
                <td>
                  <span v-if="locked">{{ code.budget }}</span>
                  <span v-else class="construction-cell-form"><label class="sr-only" :for="`budget-${code.id}`">Budget of {{ code.code }}</label><input :id="`budget-${code.id}`" v-model="budgets[code.id]" inputmode="decimal" /><button class="edit-button" type="button" :disabled="isSaving" @click="saveBudget(code)">Save</button></span>
                </td>
                <td>
                  <span class="construction-cell-form"><label class="sr-only" :for="`forecast-${code.id}`">Forecast to complete for {{ code.code }}</label><input :id="`forecast-${code.id}`" v-model="forecasts[code.id]" inputmode="decimal" placeholder="Rest of budget" /><button class="edit-button" type="button" :disabled="isSaving" @click="saveForecast(code)">Save</button></span>
                  <button class="edit-button" type="button" :aria-expanded="history?.code.id === code.id" @click="showHistory(code)">History</button>
                </td>
                <td><button v-if="!locked" class="edit-button danger-button" type="button" :disabled="isSaving" @click="removeCostCode(code)">Remove</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="history" class="construction-record" aria-live="polite">
          <div>
            <p class="card-kicker">Forecast history · {{ history.code.code }} {{ history.code.name }}</p>
            <p v-if="history.entries.length === 0" class="muted">No forecast entered yet; the rest of the budget is used.</p>
            <ul v-else class="detail-list">
              <li v-for="entry in history.entries" :key="entry.id">{{ entry.recorded_at.slice(0, 16).replace("T", " ") }} · {{ entry.recorded_by }}: {{ entry.previous ?? "default" }} → <strong>{{ entry.forecast_to_complete ?? "default" }}</strong></li>
            </ul>
          </div>
          <button class="edit-button" type="button" @click="history = null">Close</button>
        </div>
        <form class="finance-inline-form construction-form" @submit.prevent="addCostCode">
          <div><label for="new-code">Code</label><input id="new-code" v-model="newCode.code" required maxlength="32" /></div>
          <div><label for="new-code-name">Name</label><input id="new-code-name" v-model="newCode.name" required maxlength="255" /></div>
          <div><label for="new-code-budget">Budget</label><input id="new-code-budget" v-model="newCode.budget" inputmode="decimal" :placeholder="locked ? '0 — fund through a change order' : '0.00'" :disabled="locked" /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Add cost code</button>
        </form>
        <form v-if="templates.length" class="finance-inline-form construction-form" @submit.prevent="applyTemplate">
          <div><label for="apply-template">Company template</label><select id="apply-template" v-model="templateId" required><option value="" disabled>Choose a template</option><option v-for="item in templates" :key="item.id" :value="String(item.id)">{{ item.name }} ({{ item.lines.length }} codes)</option></select></div>
          <button class="edit-button" type="submit" :disabled="isSaving || !templateId">Add its cost codes</button>
        </form>
        <form v-if="costCodes.length" class="finance-inline-form construction-form" @submit.prevent="saveAsTemplate">
          <div><label for="template-name">Save these codes as template</label><input id="template-name" v-model="templateName" required maxlength="120" placeholder="Template name" /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Save template</button>
        </form>
        <p class="muted">Template codes are added with a zero budget; codes the project already has are skipped. Saving under an existing name replaces that template.</p>
      </section>

      <section v-if="costCodes.length > 1" class="construction-section" aria-labelledby="transfers-heading">
        <h3 id="transfers-heading">Budget transfers</h3>
        <p class="muted">Moves budget between cost codes without changing the contract value. Another quantity surveyor approves it.</p>
        <form class="finance-inline-form construction-form" @submit.prevent="requestTransfer">
          <div><label for="transfer-from">From</label><select id="transfer-from" v-model="transfer.from" required><option value="" disabled>Cost code</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select></div>
          <div><label for="transfer-to">To</label><select id="transfer-to" v-model="transfer.to" required><option value="" disabled>Cost code</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)" :disabled="String(code.id) === transfer.from">{{ code.code }} {{ code.name }}</option></select></div>
          <div><label for="transfer-amount">Amount</label><input id="transfer-amount" v-model="transfer.amount" required inputmode="decimal" /></div>
          <div><label for="transfer-reason">Reason</label><input id="transfer-reason" v-model="transfer.reason" required maxlength="255" /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Request transfer</button>
        </form>
        <article v-for="item in transfers" :key="item.id" class="construction-record">
          <div>
            <p class="card-kicker">{{ item.requested_by }} · {{ item.created_at.slice(0, 10) }}</p>
            <h4>{{ item.amount }} from {{ item.from_cost_code }} to {{ item.to_cost_code }} <span class="status-pill">{{ transferStatusLabels[item.status] }}</span></h4>
            <p class="muted">{{ item.reason }}<template v-if="item.decided_by"> · {{ item.decided_by }}<template v-if="item.decision_comment">: {{ item.decision_comment }}</template></template></p>
            <div v-if="item.status === 'submitted'" class="construction-decision"><label :for="`transfer-note-${item.id}`">Decision note (required to reject)</label><input :id="`transfer-note-${item.id}`" v-model="transferComments[item.id]" maxlength="500" /></div>
          </div>
          <div v-if="item.status === 'submitted'" class="construction-actions">
            <button class="edit-button" type="button" :disabled="isSaving" @click="decideTransfer(item, 'approved')">Approve</button>
            <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="decideTransfer(item, 'rejected')">Reject</button>
          </div>
        </article>
      </section>

      <section class="construction-section" aria-labelledby="items-heading">
        <h3 id="items-heading">Contract items <span class="muted">· {{ contract.contract_value }} {{ contract.currency }}</span></h3>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Code</th><th scope="col">Description</th><th scope="col">Cost code</th><th scope="col">Amount</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="item in contract.items" :key="item.id">
                <th scope="row">{{ item.code }}</th>
                <td>{{ item.description }} <span v-if="item.is_variation" class="status-pill">variation</span></td>
                <td>{{ codeLabel(item.cost_code_id) }}</td>
                <td :class="{ 'time-over-text': amountTone(item.amount) === 'bad' }">{{ item.amount }}</td>
                <td><button v-if="!locked && !item.is_variation" class="edit-button danger-button" type="button" :disabled="isSaving" @click="removeItem(item.id)">Remove</button></td>
              </tr>
              <tr v-if="contract.items.length === 0"><td colspan="5" class="muted">No items yet.</td></tr>
            </tbody>
          </table>
        </div>
        <div v-if="importable.length" class="sales-notice">
          <p>Won tenders of this client can become the contract:</p>
          <p v-for="option in importable" :key="option.estimate_id">{{ option.deal_title }} · v{{ option.version }} {{ option.title }} · {{ option.price }} {{ option.currency }} <button class="edit-button" type="button" :disabled="isSaving" @click="importEstimate(option)">Import as contract</button></p>
        </div>
        <form v-if="!locked" class="finance-inline-form construction-form" @submit.prevent="addItem">
          <div><label for="item-code">Code</label><input id="item-code" v-model="newItem.code" required maxlength="32" /></div>
          <div><label for="item-description">Description</label><input id="item-description" v-model="newItem.description" required maxlength="255" /></div>
          <div><label for="item-amount">Amount</label><input id="item-amount" v-model="newItem.amount" required inputmode="decimal" /></div>
          <div><label for="item-code-link">Cost code</label><select id="item-code-link" v-model="newItem.cost_code_id"><option value="">None</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Add item</button>
        </form>
        <p v-else class="muted">Billing has started: the contract changes through approved change orders.</p>
      </section>

      <section v-if="report" class="construction-section" aria-labelledby="cost-report-heading">
        <h3 id="cost-report-heading">Cost report · {{ report.currency }}</h3>
        <div class="metric-list construction-metrics">
          <div><span>Contract value</span><strong>{{ report.revenue.contract_value }}</strong></div>
          <div><span>Forecast cost</span><strong>{{ report.totals.forecast_at_completion }}</strong></div>
          <div><span>Forecast margin</span><strong :class="{ 'time-over-text': report.revenue.margin_warning }">{{ report.revenue.forecast_margin }}</strong></div>
          <div><span>Complete (cost-to-cost)</span><strong>{{ report.revenue.percent_complete ?? "—" }}%</strong></div>
          <div><span>Earned revenue</span><strong>{{ report.revenue.earned_revenue }}</strong></div>
          <div><span>Certified to date</span><strong>{{ report.revenue.certified_to_date }}</strong></div>
          <div><span>{{ amountTone(report.revenue.over_under_billing) === "bad" ? "Under-billed" : "Over-billed" }}</span><strong>{{ report.revenue.over_under_billing.replace("-", "") }}</strong></div>
          <div><span>Pending change orders</span><strong>{{ report.revenue.pending_variations }}</strong></div>
        </div>
        <p v-if="report.revenue.margin_warning" class="error" role="alert">The forecast margin is below {{ report.revenue.margin_warning_percent }}% of the contract value.</p>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Cost code</th><th scope="col">Budget</th><th scope="col">Committed</th><th scope="col">Actual</th><th scope="col">To complete</th><th scope="col">At completion</th><th scope="col">Variance</th></tr></thead>
            <tbody>
              <tr v-for="row in report.rows" :key="row.cost_code_id ?? 'none'">
                <th scope="row"><button class="construction-link" type="button" :aria-expanded="sources?.row.cost_code_id === row.cost_code_id" @click="showSources(row)">{{ row.code }} {{ row.name }}</button></th>
                <td>{{ row.budget }}<span v-if="row.budget_changes !== '0.00'" class="muted"> ({{ row.budget_changes }} CO)</span></td>
                <td>{{ row.committed }}<span v-if="row.committed_remaining !== '0.00'" class="muted"> · {{ row.committed_remaining }} open</span></td>
                <td :title="`Labor ${row.actual_labor} · expenses ${row.actual_expenses} · subcontract ${row.actual_subcontract} · equipment ${row.actual_equipment}`">{{ row.actual }}</td>
                <td>{{ row.forecast_to_complete }}<span v-if="row.forecast_is_default" class="muted"> (default)</span></td>
                <td>{{ row.forecast_at_completion }}</td>
                <td :class="{ 'time-over-text': row.over_budget }">{{ row.variance }}</td>
              </tr>
              <tr class="finance-table-total"><th scope="row">Total</th><td>{{ report.totals.budget }}</td><td>{{ report.totals.committed }}</td><td>{{ report.totals.actual }}</td><td>{{ report.totals.forecast_to_complete }}</td><td>{{ report.totals.forecast_at_completion }}</td><td :class="{ 'time-over-text': report.totals.over_budget }">{{ report.totals.variance }}</td></tr>
            </tbody>
          </table>
        </div>
        <div v-if="sources" class="construction-record" aria-live="polite">
          <div>
            <p class="card-kicker">Sources · {{ sources.row.code }} {{ sources.row.name }} · {{ sources.data.currency }}</p>
            <h4>Approved time by task</h4>
            <p v-if="sources.data.time_by_task.length === 0" class="muted">None.</p>
            <ul v-else class="detail-list"><li v-for="item in sources.data.time_by_task" :key="item.task_id ?? 'none'">{{ item.task_title }} · {{ (item.minutes / 60).toFixed(1) }} h · {{ item.cost ?? "no cost rate" }}</li></ul>
            <h4>Approved expenses</h4>
            <p v-if="sources.data.expenses.length === 0" class="muted">None.</p>
            <ul v-else class="detail-list"><li v-for="item in sources.data.expenses" :key="item.id">{{ item.expense_date }} · {{ item.description }} · {{ item.submitter_email }} · {{ item.amount }}</li></ul>
            <template v-if="sources.row.cost_code_id !== null">
              <h4>Subcontracts</h4>
              <p v-if="sources.data.subcontracts.length === 0" class="muted">None.</p>
              <ul v-else class="detail-list"><li v-for="item in sources.data.subcontracts" :key="item.id">{{ item.reference }} {{ item.title }} · {{ item.supplier_name }} · value {{ item.value }}, approved {{ item.approved_to_date }} <span class="status-pill">{{ item.status }}</span></li></ul>
            </template>
          </div>
          <button class="edit-button" type="button" @click="sources = null">Close</button>
        </div>
        <p v-if="report.excluded.time_entries_other_currency + report.excluded.time_entries_without_cost_rate + report.excluded.expenses_other_currency > 0" class="muted">
          Left out: {{ report.excluded.time_entries_without_cost_rate }} approved time entries without a cost rate, {{ report.excluded.time_entries_other_currency }} in another currency, {{ report.excluded.expenses_other_currency }} expenses in another currency.
        </p>
        <p class="finance-report-basis">{{ report.basis }}</p>
      </section>

      <section v-if="allocations" class="construction-section" aria-labelledby="allocation-heading">
        <h3 id="allocation-heading">Cost allocation</h3>
        <p class="muted">Time is charged to the cost code of its task; expenses to their own code. Unallocated cost shows as its own row in the report.</p>
        <div class="construction-allocation-grid">
          <div>
            <h4>Tasks</h4>
            <p v-if="allocations.tasks.length === 0" class="muted">No tasks on this project.</p>
            <div v-for="task in allocations.tasks" :key="task.id" class="construction-allocation-row">
              <label :for="`task-code-${task.id}`">{{ task.title }}</label>
              <select :id="`task-code-${task.id}`" :value="task.cost_code_id ?? ''" :disabled="isSaving" @change="allocate('tasks', task.id, ($event.target as HTMLSelectElement).value)"><option value="">Not allocated</option><option v-for="code in costCodes" :key="code.id" :value="code.id">{{ code.code }} {{ code.name }}</option></select>
            </div>
          </div>
          <div v-if="hasModule('project_operations')">
            <h4>Expenses</h4>
            <p v-if="allocations.expenses.length === 0" class="muted">No expenses on this project.</p>
            <div v-for="expense in allocations.expenses" :key="expense.id" class="construction-allocation-row">
              <label :for="`expense-code-${expense.id}`">{{ expense.expense_date }} · {{ expense.description }} · {{ expense.amount }} {{ expense.currency }} <span class="muted">({{ expense.status.replace("_", " ") }})</span></label>
              <select :id="`expense-code-${expense.id}`" :value="expense.cost_code_id ?? ''" :disabled="isSaving" @change="allocate('expenses', expense.id, ($event.target as HTMLSelectElement).value)"><option value="">Not allocated</option><option v-for="code in costCodes" :key="code.id" :value="code.id">{{ code.code }} {{ code.name }}</option></select>
            </div>
          </div>
        </div>
      </section>
    </template>
  </div>
</template>
