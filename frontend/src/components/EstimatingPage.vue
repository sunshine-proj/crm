<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, downloadFile, errorText } from "../lib/api";
import { buildUpPayload, estimateStatusLabels, isPercent, isQuantity, kindLabels, markupLabels, type Comparison, type CostResource, type Estimate, type EstimateItem, type EstimateSection, type EstimateSummary, type Markups, type ResourceKind, type Tender } from "../lib/estimating";

/** Estimating and tendering for estimators: tenders per deal, bills of quantities in versions, and the cost database. */
type Deal = { id: number; title: string; client_title?: string; stage: string; currency: string | null };
const tab = ref<"Tenders" | "Cost database">("Tenders");
const deals = ref<Deal[]>([]);
const tenders = ref<Tender[]>([]);
const resources = ref<CostResource[]>([]);
const dealId = ref<number | null>(null);
const tender = ref<Tender | null>(null);
const versions = ref<EstimateSummary[]>([]);
const estimate = ref<Estimate | null>(null);
const comparison = ref<Comparison | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);

const tenderForm = reactive({ currency: "EUR", submission_deadline: today, bid_bond: "", bid_bond_expiry: "" });
const resultForm = reactive({ result: "won", reason: "", winning_price: "" });
const newEstimate = reactive({ title: "", currency: "EUR" });
const markups = reactive<Markups>({ overhead: "0", contingency: "0", risk: "0", profit: "0" });
const sectionForm = reactive({ code: "", title: "" });
const emptyItem = () => ({ section_id: "", id: null as number | null, code: "", description: "", unit: "", quantity: "", cost_code: "", mode: "manual" as "manual" | "build_up", rate: "", build_up: [{ resource_id: "", quantity_per_unit: "" }] });
const itemForm = reactive(emptyItem());
const csvText = ref("");
const compareWith = ref("");
const resourceForm = reactive({ id: null as number | null, code: "", name: "", kind: "material" as ResourceKind, unit: "", unit_price: "", currency: "EUR", wastage_percent: "0", price_date: today });
const editable = computed(() => estimate.value?.status === "draft");
const currentDeal = computed(() => deals.value.find((deal) => deal.id === dealId.value) ?? null);
const usableResources = computed(() => resources.value.filter((resource) => resource.currency === estimate.value?.currency));

async function run<T>(action: () => Promise<T>, done: string): Promise<T | undefined> {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const result = await action();
    notice.value = done;
    return result;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
    return undefined;
  } finally {
    isSaving.value = false;
  }
}

async function loadLists() {
  try {
    const [loadedDeals, loadedTenders, loadedResources] = await Promise.all([apiRequest<Deal[]>("/deals"), apiRequest<Tender[]>("/estimating/tenders"), apiRequest<CostResource[]>("/estimating/resources")]);
    deals.value = loadedDeals;
    tenders.value = loadedTenders;
    resources.value = loadedResources;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load estimating data.");
  }
}

async function openDeal(id: number) {
  dealId.value = id;
  estimate.value = null;
  comparison.value = null;
  tender.value = tenders.value.find((item) => item.deal_id === id) ?? null;
  if (tender.value) Object.assign(tenderForm, { currency: tender.value.currency, submission_deadline: tender.value.submission_deadline, bid_bond: tender.value.bid_bond === "0.00" ? "" : tender.value.bid_bond, bid_bond_expiry: tender.value.bid_bond_expiry ?? "" });
  else Object.assign(tenderForm, { currency: currentDeal.value?.currency ?? "EUR", submission_deadline: today, bid_bond: "", bid_bond_expiry: "" });
  newEstimate.currency = tenderForm.currency;
  newEstimate.title = currentDeal.value?.title ?? "";
  versions.value = await apiRequest<EstimateSummary[]>(`/estimating/deals/${id}/estimates`).catch(() => []);
}

async function openEstimate(id: number) {
  estimate.value = await apiRequest<Estimate>(`/estimating/estimates/${id}`);
  Object.assign(markups, estimate.value.markups);
  comparison.value = null;
  Object.assign(itemForm, emptyItem());
}

function setEstimate(value: Estimate | undefined) {
  if (!value) return;
  estimate.value = value;
  Object.assign(markups, value.markups);
}

async function refreshDeal() {
  if (dealId.value === null) return;
  tenders.value = await apiRequest<Tender[]>("/estimating/tenders");
  tender.value = tenders.value.find((item) => item.deal_id === dealId.value) ?? null;
  versions.value = await apiRequest<EstimateSummary[]>(`/estimating/deals/${dealId.value}/estimates`);
}

async function saveTender() {
  const body = { ...tenderForm, bid_bond: tenderForm.bid_bond.trim() || null, bid_bond_expiry: tenderForm.bid_bond_expiry || null };
  await run(() => apiRequest(`/estimating/deals/${dealId.value}/tender`, { method: "PUT", body: JSON.stringify(body) }), "Tender saved.");
  await refreshDeal();
}

async function submitTender() {
  if (!estimate.value) return;
  await run(() => apiRequest(`/estimating/deals/${dealId.value}/tender/submit`, { method: "POST", body: JSON.stringify({ estimate_id: estimate.value?.id }) }), `Version ${estimate.value.version} submitted at ${estimate.value.totals.price} ${estimate.value.currency}.`);
  await refreshDeal();
}

async function recordResult() {
  const body = { result: resultForm.result, reason: resultForm.reason.trim() || null, winning_price: resultForm.winning_price.trim() || null };
  await run(() => apiRequest(`/estimating/deals/${dealId.value}/tender/result`, { method: "POST", body: JSON.stringify(body) }), "Tender result recorded.");
  await refreshDeal();
}

async function createEstimate(basedOn: number | null) {
  const body = basedOn ? { based_on_id: basedOn } : { title: newEstimate.title, currency: newEstimate.currency };
  const created = await run(() => apiRequest<Estimate>(`/estimating/deals/${dealId.value}/estimates`, { method: "POST", body: JSON.stringify(body) }), basedOn ? "New version created." : "Estimate created.");
  if (created) {
    setEstimate(created);
    await refreshDeal();
  }
}

async function saveMarkups() {
  if (Object.values(markups).some((value) => !isPercent(value))) {
    errorMessage.value = "Markups are percentages from 0 to 100 with at most two decimals.";
    return;
  }
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/estimates/${estimate.value?.id}`, { method: "PUT", body: JSON.stringify({ markups }) }), "Markups saved."));
}

async function transition(action: "finalize" | "reopen") {
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/estimates/${estimate.value?.id}/${action}`, { method: "POST", body: "{}" }), action === "finalize" ? "Estimate is final." : "Estimate reopened."));
  await refreshDeal();
}

async function addSection() {
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/estimates/${estimate.value?.id}/sections`, { method: "POST", body: JSON.stringify(sectionForm) }), "Section added."));
  Object.assign(sectionForm, { code: "", title: "" });
}

async function toggleSectionMarkups(section: EstimateSection) {
  const body = section.own_markups ? { inherit_markups: true } : { markups: { ...section.markups } };
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/sections/${section.id}`, { method: "PUT", body: JSON.stringify(body) }), section.own_markups ? "Section uses the estimate markups." : "Section now has its own markups."));
}

async function saveSectionMarkups(section: EstimateSection) {
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/sections/${section.id}`, { method: "PUT", body: JSON.stringify({ markups: section.markups }) }), "Section markups saved."));
}

async function removeSection(section: EstimateSection) {
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/sections/${section.id}`, { method: "DELETE" }), "Section removed."));
}

function editItem(section: EstimateSection, item: EstimateItem) {
  Object.assign(itemForm, {
    section_id: String(section.id), id: item.id, code: item.code, description: item.description, unit: item.unit, quantity: item.quantity, cost_code: item.cost_code, mode: item.rate_mode,
    rate: item.rate_mode === "manual" ? item.unit_rate : "",
    build_up: item.build_up.length ? item.build_up.map((line) => ({ resource_id: line.resource_id ? String(line.resource_id) : "", quantity_per_unit: line.quantity_per_unit })) : [{ resource_id: "", quantity_per_unit: "" }],
  });
}

async function saveItem() {
  if (!isQuantity(itemForm.quantity)) {
    errorMessage.value = "Quantity is a number up to 100000 with at most three decimals.";
    return;
  }
  const body: Record<string, unknown> = { code: itemForm.code, description: itemForm.description, unit: itemForm.unit, quantity: itemForm.quantity.trim(), cost_code: itemForm.cost_code };
  if (itemForm.mode === "manual") body.rate = itemForm.rate.trim();
  else {
    const lines = buildUpPayload(itemForm.build_up);
    if (typeof lines === "string") {
      errorMessage.value = lines;
      return;
    }
    body.build_up = lines;
  }
  const path = itemForm.id ? `/estimating/items/${itemForm.id}` : `/estimating/sections/${itemForm.section_id}/items`;
  const saved = await run(() => apiRequest<Estimate>(path, { method: itemForm.id ? "PUT" : "POST", body: JSON.stringify(body) }), itemForm.id ? "Item updated." : "Item added.");
  if (saved) {
    setEstimate(saved);
    Object.assign(itemForm, emptyItem());
  }
}

async function removeItem(item: EstimateItem) {
  setEstimate(await run(() => apiRequest<Estimate>(`/estimating/items/${item.id}`, { method: "DELETE" }), "Item removed."));
}

async function importCsv() {
  const result = await run(() => apiRequest<Estimate & { imported: number }>(`/estimating/estimates/${estimate.value?.id}/import`, { method: "POST", body: JSON.stringify({ csv: csvText.value }) }), "CSV imported.");
  if (result) {
    setEstimate(result);
    notice.value = `${result.imported} items imported.`;
    csvText.value = "";
  }
}

async function readCsvFile(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0];
  if (file) csvText.value = await file.text();
}

async function exportCsv() {
  if (!estimate.value) return;
  await downloadFile(`/estimating/estimates/${estimate.value.id}/export`, `estimate-v${estimate.value.version}.csv`, "Unable to export the estimate.").catch((error: unknown) => {
    errorMessage.value = errorText(error, "Unable to export the estimate.");
  });
}

async function compare() {
  if (!estimate.value || !compareWith.value) return;
  comparison.value = (await run(() => apiRequest<Comparison>(`/estimating/estimates/${compareWith.value}/compare/${estimate.value?.id}`), "Comparison ready.")) ?? null;
}

async function saveResource() {
  const body = { ...resourceForm };
  const id = resourceForm.id;
  await run(() => apiRequest(id ? `/estimating/resources/${id}` : "/estimating/resources", { method: id ? "PUT" : "POST", body: JSON.stringify(body) }), id ? "Resource updated; the previous price stays in its history." : "Resource added.");
  Object.assign(resourceForm, { id: null, code: "", name: "", kind: "material", unit: "", unit_price: "", wastage_percent: "0", price_date: today });
  resources.value = await apiRequest<CostResource[]>("/estimating/resources");
}

function editResource(resource: CostResource) {
  Object.assign(resourceForm, { id: resource.id, code: resource.code, name: resource.name, kind: resource.kind, unit: resource.unit, unit_price: resource.unit_price, currency: resource.currency, wastage_percent: resource.wastage_percent, price_date: resource.price_date });
}

async function deactivate(resource: CostResource) {
  await run(() => apiRequest(`/estimating/resources/${resource.id}`, { method: "PUT", body: JSON.stringify({ active: false }) }), `${resource.code} is no longer offered for new build-ups.`);
  resources.value = await apiRequest<CostResource[]>("/estimating/resources");
}

onMounted(loadLists);
</script>

<template>
  <div class="page-content">
    <div class="page-heading"><div><p class="eyebrow">Construction</p><h1>Estimating and tendering</h1></div></div>
    <nav class="sales-tabs" aria-label="Estimating sections"><button v-for="item in ['Tenders', 'Cost database'] as const" :key="item" type="button" :class="{ active: tab === item }" :aria-pressed="tab === item" @click="tab = item">{{ item }}</button></nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <template v-if="tab === 'Tenders'">
      <section class="construction-section" aria-labelledby="deal-picker">
        <h2 id="deal-picker">Deals and tenders</h2>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Deal</th><th scope="col">Stage</th><th scope="col">Tender deadline</th><th scope="col">Submitted price</th><th scope="col">Result</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
            <tbody>
              <tr v-for="deal in deals" :key="deal.id" :class="{ 'is-archived': deal.id !== dealId && dealId !== null }">
                <th scope="row">{{ deal.title }}</th>
                <td>{{ deal.stage }}</td>
                <td>{{ tenders.find((item) => item.deal_id === deal.id)?.submission_deadline ?? "—" }}</td>
                <td>{{ tenders.find((item) => item.deal_id === deal.id)?.submitted_price ?? "—" }}</td>
                <td>{{ tenders.find((item) => item.deal_id === deal.id)?.result ?? "no tender" }}</td>
                <td><button class="edit-button" type="button" @click="openDeal(deal.id)">Open</button></td>
              </tr>
              <tr v-if="deals.length === 0"><td colspan="6" class="muted">No deals yet. Tenders are prepared for deals in the sales pipeline.</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <template v-if="currentDeal">
        <section class="construction-section" aria-labelledby="tender-heading">
          <h2 id="tender-heading">Tender · {{ currentDeal.title }} <span v-if="tender" class="status-pill">{{ tender.result }}</span></h2>
          <form v-if="!tender || tender.result === 'pending'" class="finance-inline-form construction-form" @submit.prevent="saveTender">
            <div><label for="t-currency">Currency</label><select id="t-currency" v-model="tenderForm.currency" :disabled="!!tender"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
            <div><label for="t-deadline">Submission deadline</label><input id="t-deadline" v-model="tenderForm.submission_deadline" type="date" required /></div>
            <div><label for="t-bond">Bid bond</label><input id="t-bond" v-model="tenderForm.bid_bond" inputmode="decimal" placeholder="None" /></div>
            <div><label for="t-expiry">Bid bond expiry</label><input id="t-expiry" v-model="tenderForm.bid_bond_expiry" type="date" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">{{ tender ? "Save tender" : "Start tender" }}</button>
          </form>
          <p v-if="tender?.submitted_at">Submitted version {{ versions.find((item) => item.id === tender?.submitted_estimate_id)?.version ?? "?" }} at {{ tender.submitted_price }} {{ tender.currency }} on {{ tender.submitted_at.slice(0, 10) }}.</p>
          <p v-if="tender && tender.result !== 'pending'" class="muted">Result: {{ tender.result }}<template v-if="tender.result_reason"> · {{ tender.result_reason }}</template><template v-if="tender.winning_price"> · winning price {{ tender.winning_price }}</template><template v-if="tender.result === 'won'"> · a quantity surveyor imports it from the project's Construction panel.</template></p>
          <form v-if="tender && tender.result === 'pending'" class="finance-inline-form construction-form" @submit.prevent="recordResult">
            <div><label for="r-result">Result</label><select id="r-result" v-model="resultForm.result"><option value="won">Won</option><option value="lost">Lost</option><option value="withdrawn">Withdrawn</option></select></div>
            <div><label for="r-reason">Reason (required when lost)</label><input id="r-reason" v-model="resultForm.reason" maxlength="500" /></div>
            <div v-if="resultForm.result === 'lost'"><label for="r-price">Winning price</label><input id="r-price" v-model="resultForm.winning_price" inputmode="decimal" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Record result</button>
          </form>
        </section>

        <section class="construction-section" aria-labelledby="versions-heading">
          <h2 id="versions-heading">Estimate versions</h2>
          <ul class="detail-list">
            <li v-for="version in versions" :key="version.id">
              <button class="construction-link" type="button" @click="openEstimate(version.id)">v{{ version.version }} {{ version.title }}</button>
              <span class="status-pill">{{ estimateStatusLabels[version.status] }}</span>
              <span v-if="tender?.submitted_estimate_id === version.id" class="muted"> · submitted</span>
            </li>
          </ul>
          <form v-if="versions.length === 0" class="finance-inline-form construction-form" @submit.prevent="createEstimate(null)">
            <div class="construction-wide"><label for="e-title">Title</label><input id="e-title" v-model="newEstimate.title" required maxlength="255" /></div>
            <div><label for="e-currency">Currency</label><select id="e-currency" v-model="newEstimate.currency"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Create estimate</button>
          </form>
        </section>
      </template>

      <section v-if="estimate" class="construction-section" aria-labelledby="estimate-heading">
        <div class="construction-actions">
          <h2 id="estimate-heading">v{{ estimate.version }} {{ estimate.title }} <span class="status-pill">{{ estimateStatusLabels[estimate.status] }}</span></h2>
          <button v-if="editable" class="edit-button" type="button" :disabled="isSaving" @click="transition('finalize')">Finalize</button>
          <button v-if="estimate.status === 'final' && tender?.submitted_estimate_id !== estimate.id" class="edit-button" type="button" :disabled="isSaving" @click="transition('reopen')">Reopen</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="createEstimate(estimate.id)">New version from this</button>
          <button v-if="estimate.status === 'final' && tender && tender.result === 'pending' && !tender.submitted_at" class="edit-button" type="button" :disabled="isSaving" @click="submitTender">Submit with tender</button>
          <button class="edit-button" type="button" @click="exportCsv">Export CSV</button>
        </div>
        <div class="metric-list construction-metrics">
          <div><span>Cost</span><strong>{{ estimate.totals.cost }}</strong></div>
          <div><span>Overhead</span><strong>{{ estimate.totals.overhead }}</strong></div>
          <div><span>Contingency</span><strong>{{ estimate.totals.contingency }}</strong></div>
          <div><span>Risk</span><strong>{{ estimate.totals.risk }}</strong></div>
          <div><span>Profit</span><strong>{{ estimate.totals.profit }}</strong></div>
          <div><span>Tender price</span><strong>{{ estimate.totals.price }} {{ estimate.currency }}</strong></div>
        </div>
        <form class="finance-inline-form construction-form" @submit.prevent="saveMarkups">
          <div v-for="(label, key) in markupLabels" :key="key"><label :for="`m-${key}`">{{ label }} (%)</label><input :id="`m-${key}`" v-model="markups[key]" inputmode="decimal" :disabled="!editable" /></div>
          <button v-if="editable" class="edit-button" type="submit" :disabled="isSaving">Save markups</button>
        </form>
        <p class="muted">Overhead, contingency and risk apply to cost; profit applies to cost plus those three. Item prices carry their share of the section markup.</p>

        <article v-for="section in estimate.sections" :key="section.id" class="construction-record construction-estimate-section">
          <div>
            <p class="card-kicker">{{ section.code }} · cost {{ section.cost }} · price {{ section.price }}<template v-if="section.own_markups"> · own markups</template></p>
            <h3>{{ section.title }}</h3>
            <div class="finance-table-wrap">
              <table class="finance-table">
                <thead><tr><th scope="col">Item</th><th scope="col">Description</th><th scope="col">Qty</th><th scope="col">Rate</th><th scope="col">Cost</th><th scope="col">Price</th><th scope="col">Cost code</th><th v-if="editable" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                  <tr v-for="item in section.items" :key="item.id">
                    <th scope="row">{{ item.code }}</th>
                    <td>{{ item.description }}<span v-if="item.rate_mode === 'build_up'" class="muted" :title="item.build_up.map((line) => `${line.code} ${line.quantity_per_unit} ${line.unit} @ ${line.unit_price} +${line.wastage_percent}%`).join('\n')"> · build-up ({{ item.build_up.length }})</span></td>
                    <td>{{ item.quantity }} {{ item.unit }}</td>
                    <td>{{ item.unit_rate }}</td>
                    <td>{{ item.cost }}</td>
                    <td>{{ item.price }}</td>
                    <td>{{ item.cost_code }}</td>
                    <td v-if="editable"><button class="edit-button" type="button" @click="editItem(section, item)">Edit</button><button class="edit-button danger-button" type="button" :disabled="isSaving" @click="removeItem(item)">Remove</button></td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-if="editable && section.own_markups" class="finance-inline-form construction-form">
              <div v-for="(label, key) in markupLabels" :key="key"><label :for="`sm-${section.id}-${key}`">{{ label }} (%)</label><input :id="`sm-${section.id}-${key}`" v-model="section.markups[key]" inputmode="decimal" /></div>
              <button class="edit-button" type="button" :disabled="isSaving" @click="saveSectionMarkups(section)">Save section markups</button>
            </div>
          </div>
          <div v-if="editable" class="construction-actions">
            <button class="edit-button" type="button" :disabled="isSaving" @click="toggleSectionMarkups(section)">{{ section.own_markups ? "Use estimate markups" : "Own markups" }}</button>
            <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="removeSection(section)">Remove section</button>
          </div>
        </article>

        <template v-if="editable">
          <form class="finance-inline-form construction-form" @submit.prevent="addSection">
            <div><label for="s-code">Section code</label><input id="s-code" v-model="sectionForm.code" required maxlength="32" /></div>
            <div class="construction-wide"><label for="s-title">Section title</label><input id="s-title" v-model="sectionForm.title" required maxlength="255" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Add section</button>
          </form>

          <form v-if="estimate.sections.length" class="construction-stack" @submit.prevent="saveItem">
            <h3>{{ itemForm.id ? "Edit item" : "Add item" }}</h3>
            <div class="finance-inline-form construction-form">
              <div><label for="i-section">Section</label><select id="i-section" v-model="itemForm.section_id" required :disabled="itemForm.id !== null"><option value="" disabled>Section</option><option v-for="section in estimate.sections" :key="section.id" :value="String(section.id)">{{ section.code }} {{ section.title }}</option></select></div>
              <div><label for="i-code">Item code</label><input id="i-code" v-model="itemForm.code" required maxlength="32" /></div>
              <div class="construction-wide"><label for="i-description">Description</label><input id="i-description" v-model="itemForm.description" required maxlength="255" /></div>
              <div><label for="i-quantity">Quantity</label><input id="i-quantity" v-model="itemForm.quantity" required inputmode="decimal" /></div>
              <div><label for="i-unit">Unit</label><input id="i-unit" v-model="itemForm.unit" required maxlength="16" /></div>
              <div><label for="i-costcode">Cost code</label><input id="i-costcode" v-model="itemForm.cost_code" required maxlength="32" placeholder="01" /></div>
              <div><label for="i-mode">Rate</label><select id="i-mode" v-model="itemForm.mode"><option value="manual">Unit rate</option><option value="build_up">Build-up from resources</option></select></div>
              <div v-if="itemForm.mode === 'manual'"><label for="i-rate">Unit rate ({{ estimate.currency }})</label><input id="i-rate" v-model="itemForm.rate" required inputmode="decimal" /></div>
            </div>
            <fieldset v-if="itemForm.mode === 'build_up'" class="dms-fieldset">
              <legend>Build-up per {{ itemForm.unit || "unit" }}</legend>
              <div v-for="(line, index) in itemForm.build_up" :key="index" class="construction-line">
                <label class="sr-only" :for="`b-res-${index}`">Resource</label>
                <select :id="`b-res-${index}`" v-model="line.resource_id"><option value="">Resource</option><option v-for="resource in usableResources" :key="resource.id" :value="String(resource.id)">{{ resource.code }} {{ resource.name }} · {{ resource.unit_price }}/{{ resource.unit }}</option></select>
                <label class="sr-only" :for="`b-qty-${index}`">Quantity per unit</label>
                <input :id="`b-qty-${index}`" v-model="line.quantity_per_unit" inputmode="decimal" placeholder="Qty per unit" />
                <span></span>
                <button class="edit-button danger-button" type="button" @click="itemForm.build_up.splice(index, 1)">Remove</button>
              </div>
              <button class="edit-button" type="button" @click="itemForm.build_up.push({ resource_id: '', quantity_per_unit: '' })">Add resource</button>
            </fieldset>
            <div class="construction-actions">
              <button class="edit-button" type="submit" :disabled="isSaving">{{ itemForm.id ? "Save item" : "Add item" }}</button>
              <button v-if="itemForm.id" class="edit-button" type="button" @click="Object.assign(itemForm, emptyItem())">Cancel</button>
            </div>
          </form>

          <form class="construction-stack" @submit.prevent="importCsv">
            <h3>Import items from CSV</h3>
            <p class="muted">Columns: section_code, section_title, item_code, description, unit, quantity, rate, cost_code. All rows are added or none.</p>
            <input type="file" accept=".csv,text/csv" aria-label="CSV file" @change="readCsvFile" />
            <label for="csv-text" class="sr-only">CSV text</label><textarea id="csv-text" v-model="csvText" rows="4" placeholder="Or paste the CSV here" />
            <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving || csvText.trim() === ''">Import</button></div>
          </form>
        </template>

        <div v-if="versions.length > 1" class="construction-actions">
          <div><label for="compare-with">Compare with</label><select id="compare-with" v-model="compareWith"><option value="">Version</option><option v-for="version in versions.filter((item) => item.id !== estimate?.id)" :key="version.id" :value="String(version.id)">v{{ version.version }}</option></select></div>
          <button class="edit-button" type="button" :disabled="!compareWith" @click="compare">Compare</button>
        </div>
        <div v-if="comparison" class="finance-table-wrap">
          <p>From v{{ comparison.base_version }} to v{{ comparison.other_version }}: cost {{ comparison.cost_difference }}, price {{ comparison.price_difference }}</p>
          <table class="finance-table">
            <thead><tr><th scope="col">Item</th><th scope="col">Change</th><th scope="col">Quantity</th><th scope="col">Price</th><th scope="col">Difference</th></tr></thead>
            <tbody>
              <tr v-for="row in comparison.rows" :key="row.key"><th scope="row">{{ row.key }} {{ row.description }}</th><td>{{ row.change }}</td><td>{{ row.quantity_before ?? "—" }} → {{ row.quantity_after ?? "—" }}</td><td>{{ row.price_before ?? "—" }} → {{ row.price_after ?? "—" }}</td><td>{{ row.price_difference }}</td></tr>
              <tr v-if="comparison.rows.length === 0"><td colspan="5" class="muted">No differences.</td></tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <template v-else>
      <section class="construction-section" aria-labelledby="resource-form">
        <h2 id="resource-form">{{ resourceForm.id ? "Edit resource" : "Add a resource" }}</h2>
        <form class="finance-inline-form construction-form" @submit.prevent="saveResource">
          <div><label for="r-code">Code</label><input id="r-code" v-model="resourceForm.code" required maxlength="32" /></div>
          <div class="construction-wide"><label for="r-name">Name</label><input id="r-name" v-model="resourceForm.name" required maxlength="255" /></div>
          <div><label for="r-kind">Kind</label><select id="r-kind" v-model="resourceForm.kind"><option v-for="(label, key) in kindLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="r-unit">Unit</label><input id="r-unit" v-model="resourceForm.unit" required maxlength="16" placeholder="m3, h, t" /></div>
          <div><label for="r-price">Unit price</label><input id="r-price" v-model="resourceForm.unit_price" required inputmode="decimal" /></div>
          <div><label for="r-currency">Currency</label><select id="r-currency" v-model="resourceForm.currency" :disabled="resourceForm.id !== null"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
          <div><label for="r-wastage">Wastage (%)</label><input id="r-wastage" v-model="resourceForm.wastage_percent" inputmode="decimal" /></div>
          <div><label for="r-date">Price date</label><input id="r-date" v-model="resourceForm.price_date" type="date" required /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">{{ resourceForm.id ? "Save" : "Add resource" }}</button>
        </form>
        <p class="muted">Estimates keep the price they were built with; changing a price here affects new build-up lines only.</p>
      </section>
      <section class="construction-section" aria-labelledby="resource-list">
        <h2 id="resource-list">Cost database</h2>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Kind</th><th scope="col">Price</th><th scope="col">Wastage</th><th scope="col">Price date</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="resource in resources" :key="resource.id">
                <th scope="row">{{ resource.code }}</th><td>{{ resource.name }}</td><td>{{ kindLabels[resource.kind] }}</td>
                <td>{{ resource.unit_price }} {{ resource.currency }}/{{ resource.unit }}</td><td>{{ resource.wastage_percent }}%</td><td>{{ resource.price_date }}</td>
                <td><button class="edit-button" type="button" @click="editResource(resource)">Edit</button><button class="edit-button danger-button" type="button" :disabled="isSaving" @click="deactivate(resource)">Retire</button></td>
              </tr>
              <tr v-if="resources.length === 0"><td colspan="7" class="muted">No resources yet.</td></tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>
