<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { claimStatusLabels, complianceText, documentKindLabels, parseAmount, type Contract, type CostCode, type DocumentKind, type Subcontract, type SubcontractorDocument } from "../lib/construction";
import { isAdminToken } from "../lib/session";

const props = defineProps<{ projectId: number; contract: Contract; costCodes: CostCode[] }>();

type Supplier = { id: number; code: string; name: string };
const subcontracts = ref<Subcontract[]>([]);
const suppliers = ref<Supplier[]>([]);
const selected = ref<Subcontract | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const form = reactive({ supplier_id: "", cost_code_id: "", title: "", scope: "", value: "", retention_percent: "", required_documents: ["insurance"] as DocumentKind[] });
const isAdmin = isAdminToken(localStorage.getItem("crm_token"));
const documents = ref<SubcontractorDocument[]>([]);
const documentForm = reactive({ kind: "insurance" as DocumentKind, reference: "", valid_until: "" });
const kinds = Object.keys(documentKindLabels) as DocumentKind[];
const claim = reactive({ period_end: today, claimed_cumulative: "", supplier_reference: "" });
const revalue = ref("");
const decisions = reactive<Record<number, { amount: string; comment: string; override: string }>>({});

async function load() {
  try {
    const [loaded, loadedSuppliers] = await Promise.all([
      apiRequest<Subcontract[]>(`/subcontracts?project_id=${props.projectId}`),
      apiRequest<Supplier[]>("/inventory/suppliers"),
    ]);
    subcontracts.value = loaded;
    suppliers.value = loadedSuppliers;
    if (selected.value) await open(selected.value.id);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load subcontracts.");
  }
}

async function open(id: number) {
  selected.value = await apiRequest<Subcontract>(`/subcontracts/${id}`);
  revalue.value = selected.value.value;
  for (const item of selected.value.claims ?? []) decisions[item.id] ??= { amount: "", comment: "", override: "" };
  documents.value = await apiRequest<SubcontractorDocument[]>(`/subcontracts/suppliers/${selected.value.supplier_id}/documents`);
}

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

function create() {
  if (parseAmount(form.value) === null) {
    errorMessage.value = "The subcontract value needs at most two decimals.";
    return;
  }
  const body = { project_id: props.projectId, supplier_id: Number(form.supplier_id), cost_code_id: Number(form.cost_code_id), title: form.title, scope: form.scope, value: form.value.trim(), retention_percent: form.retention_percent.trim() || null, required_documents: form.required_documents };
  return run(async () => {
    const created = await apiRequest<Subcontract>("/subcontracts", { method: "POST", body: JSON.stringify(body) });
    Object.assign(form, { supplier_id: "", cost_code_id: "", title: "", scope: "", value: "", retention_percent: "", required_documents: ["insurance"] });
    selected.value = created;
  }, "Subcontract created; its value is now committed cost.");
}

function update(body: Record<string, unknown>, done: string) {
  const current = selected.value;
  if (!current) return;
  return run(() => apiRequest(`/subcontracts/${current.id}`, { method: "PUT", body: JSON.stringify(body) }), done);
}

function recordClaim() {
  const current = selected.value;
  if (!current) return;
  return run(async () => {
    await apiRequest(`/subcontracts/${current.id}/claims`, { method: "POST", body: JSON.stringify({ ...claim, supplier_reference: claim.supplier_reference.trim() || null }) });
    Object.assign(claim, { claimed_cumulative: "", supplier_reference: "" });
  }, "Claim recorded; the site checks it next.");
}

function decide(claimId: number, action: "approve" | "reject") {
  const decision = decisions[claimId] ?? { amount: "", comment: "", override: "" };
  const body = action === "approve" ? { amount: decision.amount.trim() || null, comment: decision.comment.trim() || null, override_reason: decision.override.trim() || null } : { comment: decision.comment.trim() || null };
  return run(() => apiRequest(`/subcontracts/claims/${claimId}/${action}`, { method: "POST", body: JSON.stringify(body) }), action === "approve" ? "Claim approved." : "Claim rejected.");
}

function recordDocument() {
  const current = selected.value;
  if (!current) return;
  return run(async () => {
    await apiRequest(`/subcontracts/suppliers/${current.supplier_id}/documents`, { method: "POST", body: JSON.stringify(documentForm) });
    Object.assign(documentForm, { reference: "", valid_until: "" });
  }, "Compliance document recorded.");
}

function saveRequirements(kinds: DocumentKind[]) {
  return update({ required_documents: kinds }, "Required documents saved.");
}

function toggleRequirement(kind: DocumentKind) {
  const current = selected.value?.required_documents ?? [];
  return saveRequirements(current.includes(kind) ? current.filter((item) => item !== kind) : [...current, kind]);
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section class="construction-section" aria-labelledby="subcontract-list">
      <h3 id="subcontract-list">Subcontracts</h3>
      <p v-if="subcontracts.length === 0" class="muted">No subcontracts on this project.</p>
      <div v-else class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Subcontract</th><th scope="col">Subcontractor</th><th scope="col">Cost code</th><th scope="col">Value</th><th scope="col">Approved</th><th scope="col">Open</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
          <tbody>
            <tr v-for="item in subcontracts" :key="item.id" :class="{ 'is-archived': item.status === 'closed' }">
              <th scope="row">{{ item.reference }} {{ item.title }}</th>
              <td>{{ item.supplier_name }}</td>
              <td>{{ item.cost_code }}</td>
              <td>{{ item.value }}</td>
              <td>{{ item.approved_to_date }}</td>
              <td>{{ item.status === "closed" ? "closed" : item.remaining }}</td>
              <td><button class="edit-button" type="button" @click="open(item.id)">Claims</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="selected" class="construction-section" aria-labelledby="subcontract-detail">
      <h3 id="subcontract-detail">{{ selected.reference }} · {{ selected.supplier_name }} <span class="status-pill">{{ selected.status }}</span></h3>
      <p class="muted dms-prewrap">{{ selected.scope || "No scope recorded." }}</p>
      <p>Value {{ selected.value }} {{ selected.currency }} · retention {{ selected.retention_percent }}% · approved {{ selected.approved_to_date }}</p>
      <div class="construction-compliance">
        <p class="card-kicker">Compliance <span class="status-pill">{{ selected.compliant ? "complete" : "blocking claims" }}</span></p>
        <ul class="detail-list">
          <li v-for="row in selected.compliance ?? []" :key="row.kind" :class="{ 'time-over-text': !row.valid }">{{ documentKindLabels[row.kind] }}: {{ complianceText(row, today) }}<template v-if="row.reference"> · {{ row.reference }}</template></li>
          <li v-if="(selected.compliance ?? []).length === 0" class="muted">No documents required.</li>
        </ul>
        <fieldset v-if="selected.status === 'active'" class="dms-fieldset">
          <legend>Required for claims</legend>
          <label v-for="kind in kinds" :key="kind" class="construction-check"><input type="checkbox" :checked="selected.required_documents.includes(kind)" :disabled="isSaving" @change="toggleRequirement(kind)" /> {{ documentKindLabels[kind] }}</label>
        </fieldset>
        <form class="finance-inline-form construction-form" @submit.prevent="recordDocument">
          <div><label for="doc-kind">Document</label><select id="doc-kind" v-model="documentForm.kind"><option v-for="kind in kinds" :key="kind" :value="kind">{{ documentKindLabels[kind] }}</option></select></div>
          <div><label for="doc-ref">Policy or certificate number</label><input id="doc-ref" v-model="documentForm.reference" required maxlength="120" /></div>
          <div><label for="doc-until">Valid until</label><input id="doc-until" v-model="documentForm.valid_until" type="date" required /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Record document</button>
        </form>
        <details v-if="documents.length"><summary>All documents of {{ selected.supplier_name }} ({{ documents.length }})</summary>
          <ul class="detail-list"><li v-for="document in documents" :key="document.id">{{ documentKindLabels[document.kind] }} {{ document.reference }} · valid until {{ document.valid_until }}<span v-if="!document.valid" class="muted"> (expired)</span> · {{ document.recorded_by }}</li></ul>
        </details>
      </div>
      <div v-if="selected.status === 'active'" class="construction-actions">
        <div><label for="sc-value">New value</label><input id="sc-value" v-model="revalue" inputmode="decimal" /></div>
        <button class="edit-button" type="button" :disabled="isSaving" @click="update({ value: revalue.trim() }, 'Subcontract value changed.')">Change value</button>
        <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="update({ status: 'closed' }, 'Subcontract closed; the unclaimed rest is no longer committed.')">Close subcontract</button>
      </div>

      <form v-if="selected.status === 'active'" class="finance-inline-form construction-form" @submit.prevent="recordClaim">
        <div><label for="claim-period">Period end</label><input id="claim-period" v-model="claim.period_end" type="date" required /></div>
        <div><label for="claim-amount">Claimed to date</label><input id="claim-amount" v-model="claim.claimed_cumulative" required inputmode="decimal" /></div>
        <div><label for="claim-ref">Subcontractor's reference</label><input id="claim-ref" v-model="claim.supplier_reference" maxlength="80" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Record claim</button>
      </form>

      <article v-for="item in [...(selected.claims ?? [])].reverse()" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">Claim {{ item.number }} · to {{ item.period_end }}<template v-if="item.supplier_reference"> · {{ item.supplier_reference }}</template></p>
          <h4>{{ item.claimed_to_date }} claimed to date <span class="status-pill">{{ claimStatusLabels[item.status] }}</span></h4>
          <p>
            This period {{ item.claimed_this_period }}
            <template v-if="item.verified_to_date"> · verified {{ item.verified_to_date }} by {{ item.verified_by }}</template>
            <template v-if="item.approved_to_date"> · approved {{ item.approved_to_date }}, retention {{ item.retention_to_date }}, <strong>payable {{ item.net_payable }}</strong></template>
          </p>
          <p v-if="item.comment" class="muted">{{ item.comment }}</p>
          <p v-if="item.compliance_override" class="muted">Compliance override by {{ item.compliance_override_by }}: {{ item.compliance_override }}</p>
          <p v-if="item.payable_bill_id" class="muted">Billed to payables (bill #{{ item.payable_bill_id }}).</p>
          <p v-else-if="item.can_bill" class="muted">Waiting for finance to record the vendor bill.</p>
          <div v-if="item.status === 'verified' || item.status === 'submitted'" class="construction-decision">
            <template v-if="item.status === 'verified'"><label :for="`approve-${item.id}`">Approve to date (default: verified)</label><input :id="`approve-${item.id}`" v-model="decisions[item.id].amount" inputmode="decimal" :placeholder="item.verified_to_date ?? ''" /></template>
            <label :for="`claim-comment-${item.id}`">Note (required to reject)</label><input :id="`claim-comment-${item.id}`" v-model="decisions[item.id].comment" maxlength="500" />
            <template v-if="item.status === 'verified' && isAdmin && !selected.compliant"><label :for="`override-${item.id}`">Compliance override reason (administrators)</label><input :id="`override-${item.id}`" v-model="decisions[item.id].override" maxlength="500" /></template>
          </div>
        </div>
        <div class="construction-actions">
          <button v-if="item.status === 'verified'" class="edit-button" type="button" :disabled="isSaving" @click="decide(item.id, 'approve')">Approve</button>
          <button v-if="item.status === 'verified' || item.status === 'submitted'" class="edit-button danger-button" type="button" :disabled="isSaving" @click="decide(item.id, 'reject')">Reject</button>
        </div>
      </article>
      <p class="muted">Claims are checked on site by a site manager or the project manager before approval, and the verifier cannot approve. Missing or expired required documents block approval and billing. Finance bills approved claims under Finance → Receivables &amp; payables.</p>
    </section>

    <section class="construction-section" aria-labelledby="subcontract-form">
      <h3 id="subcontract-form">New subcontract</h3>
      <p v-if="suppliers.length === 0" class="muted">Add the subcontractor as a supplier under Inventory first.</p>
      <form class="finance-inline-form construction-form" @submit.prevent="create">
        <div><label for="sc-supplier">Subcontractor</label><select id="sc-supplier" v-model="form.supplier_id" required><option value="" disabled>Choose</option><option v-for="supplier in suppliers" :key="supplier.id" :value="String(supplier.id)">{{ supplier.code }} {{ supplier.name }}</option></select></div>
        <div><label for="sc-code">Cost code</label><select id="sc-code" v-model="form.cost_code_id" required><option value="" disabled>Choose</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select></div>
        <div><label for="sc-title">Title</label><input id="sc-title" v-model="form.title" required maxlength="255" /></div>
        <div><label for="sc-new-value">Value ({{ contract.currency }})</label><input id="sc-new-value" v-model="form.value" required inputmode="decimal" /></div>
        <div><label for="sc-retention">Retention (%)</label><input id="sc-retention" v-model="form.retention_percent" inputmode="decimal" placeholder="Module default" /></div>
        <div class="construction-wide"><label for="sc-scope">Scope</label><textarea id="sc-scope" v-model="form.scope" rows="2" maxlength="10000" /></div>
        <fieldset class="dms-fieldset construction-wide">
          <legend>Documents required before claims are approved</legend>
          <label v-for="kind in kinds" :key="kind" class="construction-check"><input v-model="form.required_documents" type="checkbox" :value="kind" /> {{ documentKindLabels[kind] }}</label>
        </fieldset>
        <button class="edit-button" type="submit" :disabled="isSaving || costCodes.length === 0">Create subcontract</button>
      </form>
    </section>
  </div>
</template>
