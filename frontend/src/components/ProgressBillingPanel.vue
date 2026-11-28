<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, downloadFile, errorText } from "../lib/api";
import { amountForPercent, applicationStatusLabels, claimLines, parseAmount, percentOfItem, type Contract, type PaymentApplication, type Retention } from "../lib/construction";

const props = defineProps<{ projectId: number; contract: Contract }>();
const emit = defineEmits<{ changed: [] }>();

const applications = ref<PaymentApplication[]>([]);
const retention = ref<Retention | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const periodEnd = ref(today);
const claims = reactive<Record<number, string>>({});
const percents = reactive<Record<number, string>>({});
const certified = reactive<Record<number, string>>({});
const certificate = reactive({ certificate_reference: "", certifier_name: "", certified_on: today });
const invoiceDates = reactive({ invoice_date: today, due_date: "" });
const release = reactive({ amount: "", reason: "", invoice_date: today, due_date: "" });
const advanceDates = reactive({ invoice_date: today, due_date: "" });

const open = computed(() => applications.value.find((application) => application.status === "draft" || application.status === "submitted" || application.can_invoice) ?? null);
const history = computed(() => applications.value.filter((application) => application !== open.value).reverse());
const base = computed(() => `/construction/projects/${props.projectId}`);

async function load() {
  try {
    const [loaded, loadedRetention] = await Promise.all([
      apiRequest<PaymentApplication[]>(`${base.value}/payment-applications`),
      apiRequest<Retention>(`${base.value}/retention`),
    ]);
    applications.value = loaded;
    retention.value = loadedRetention;
    const current = open.value;
    for (const line of current?.lines ?? []) {
      claims[line.item_id] = line.claimed_cumulative;
      certified[line.item_id] = line.certified_cumulative ?? line.claimed_cumulative;
      percents[line.item_id] = "";
    }
    if (current) periodEnd.value = current.period_end;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load payment applications.");
  }
}

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
    emit("changed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

function applyPercent(itemId: number, itemAmount: string) {
  const amount = amountForPercent(itemAmount, percents[itemId] ?? "");
  if (amount === null) {
    errorMessage.value = "Percent complete is a number from 0 to 100 with at most two decimals.";
    return;
  }
  claims[itemId] = amount;
}

function startApplication() {
  return run(() => apiRequest(`${base.value}/payment-applications`, { method: "POST", body: JSON.stringify({ period_end: periodEnd.value, lines: [] }) }), "Draft payment application started from the last certified position.");
}

function saveClaims(application: PaymentApplication) {
  if (application.lines.some((line) => parseAmount(claims[line.item_id] ?? "", true) === null)) {
    errorMessage.value = "Every claim needs an amount with at most two decimals.";
    return;
  }
  const lines = claimLines(application.lines, claims);
  return run(() => apiRequest(`/construction/payment-applications/${application.id}`, { method: "PUT", body: JSON.stringify({ period_end: periodEnd.value, lines }) }), "Claims saved.");
}

function act(application: PaymentApplication, action: "submit" | "return") {
  return run(() => apiRequest(`/construction/payment-applications/${application.id}/${action}`, { method: "POST", body: "{}" }), action === "submit" ? `${application.reference} submitted to the client.` : `${application.reference} returned to draft.`);
}

function remove(application: PaymentApplication) {
  return run(() => apiRequest(`/construction/payment-applications/${application.id}`, { method: "DELETE" }), `${application.reference} deleted.`);
}

function certify(application: PaymentApplication) {
  const lines = application.lines.map((line) => ({ item_id: line.item_id, certified_cumulative: (certified[line.item_id] ?? line.claimed_cumulative).trim() }));
  return run(() => apiRequest(`/construction/payment-applications/${application.id}/certify`, { method: "POST", body: JSON.stringify({ ...certificate, lines }) }), `${application.reference} certified.`);
}

function invoice(application: PaymentApplication) {
  return run(() => apiRequest(`/construction/payment-applications/${application.id}/invoice`, { method: "POST", body: JSON.stringify({ invoice_date: invoiceDates.invoice_date, due_date: invoiceDates.due_date || null }) }), `Draft invoice created for ${application.reference}. Issue it from Invoices.`);
}

function invoiceAdvance() {
  return run(() => apiRequest(`${base.value}/advance/invoice`, { method: "POST", body: JSON.stringify({ invoice_date: advanceDates.invoice_date, due_date: advanceDates.due_date || null }) }), "Draft invoice created for the advance. Issue it from Invoices.");
}

async function downloadPdf(application: PaymentApplication) {
  errorMessage.value = "";
  try {
    await downloadFile(`/construction/payment-applications/${application.id}/pdf`, `${application.reference.toLowerCase()}.pdf`, "Unable to download the PDF.");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to download the PDF.");
  }
}

function releaseRetention() {
  return run(async () => {
    await apiRequest(`${base.value}/retention/releases`, { method: "POST", body: JSON.stringify({ ...release, due_date: release.due_date || null }) });
    Object.assign(release, { amount: "", reason: "" });
  }, "Retention release invoiced as a draft.");
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section v-if="contract.advance_amount !== '0.00'" class="construction-section" aria-labelledby="advance-heading">
      <h3 id="advance-heading">Advance payment</h3>
      <p>{{ contract.advance_amount }} {{ contract.currency }}, recovered at {{ contract.advance_recovery_percent }}% of the certified value until repaid.</p>
      <p v-if="contract.advance_invoice_id" class="muted">Invoiced as {{ contract.advance_invoice_number ?? `#${contract.advance_invoice_id}` }}; certificates now recover it.</p>
      <form v-else class="finance-inline-form construction-form" @submit.prevent="invoiceAdvance">
        <div><label for="adv-date">Invoice date</label><input id="adv-date" v-model="advanceDates.invoice_date" type="date" required /></div>
        <div><label for="adv-due">Due date</label><input id="adv-due" v-model="advanceDates.due_date" type="date" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Invoice the advance</button>
      </form>
    </section>

    <section class="construction-section" aria-labelledby="current-application">
      <h3 id="current-application">Current payment application</h3>
      <template v-if="!open">
        <p class="muted">Each application claims cumulative progress per contract item; retention of {{ contract.retention_percent }}% is withheld on the certified value to date.</p>
        <form class="finance-inline-form construction-form" @submit.prevent="startApplication">
          <div><label for="pa-period">Period end</label><input id="pa-period" v-model="periodEnd" type="date" required /></div>
          <button class="edit-button" type="submit" :disabled="isSaving || contract.items.length === 0">Start application</button>
        </form>
        <p v-if="contract.items.length === 0" class="muted">Add contract items under Cost control first.</p>
      </template>

      <template v-else>
        <div class="construction-actions">
          <p class="card-kicker">{{ open.reference }} · period to {{ open.period_end }} · <span class="status-pill">{{ applicationStatusLabels[open.status] }}</span></p>
          <button class="edit-button" type="button" @click="downloadPdf(open)">PDF</button>
        </div>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Item</th><th scope="col">Amount</th><th scope="col">Certified before</th><th scope="col">Claimed to date</th><th v-if="open.status !== 'draft'" scope="col">Certified to date</th></tr></thead>
            <tbody>
              <tr v-for="line in open.lines" :key="line.item_id">
                <th scope="row">{{ line.code }} <span class="muted">{{ line.description }}</span></th>
                <td>{{ line.item_amount }}</td>
                <td>{{ line.previous_certified }}</td>
                <td>
                  <span v-if="open.status === 'draft'" class="construction-cell-form">
                    <label class="sr-only" :for="`claim-${line.item_id}`">Claimed to date for {{ line.code }}</label>
                    <input :id="`claim-${line.item_id}`" v-model="claims[line.item_id]" inputmode="decimal" />
                    <label class="sr-only" :for="`percent-${line.item_id}`">Percent complete for {{ line.code }}</label>
                    <input :id="`percent-${line.item_id}`" v-model="percents[line.item_id]" class="construction-percent" inputmode="decimal" placeholder="%" @keydown.enter.prevent="applyPercent(line.item_id, line.item_amount)" />
                    <button class="edit-button" type="button" @click="applyPercent(line.item_id, line.item_amount)">Use %</button>
                  </span>
                  <template v-else>{{ line.claimed_cumulative }} <span class="muted">({{ percentOfItem(line.claimed_cumulative, line.item_amount) ?? "—" }}%)</span></template>
                </td>
                <td v-if="open.status === 'submitted'">
                  <label class="sr-only" :for="`certified-${line.item_id}`">Certified to date for {{ line.code }}</label>
                  <input :id="`certified-${line.item_id}`" v-model="certified[line.item_id]" inputmode="decimal" />
                </td>
                <td v-else-if="open.status !== 'draft'">{{ line.certified_cumulative }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p>Claimed to date {{ open.claimed_to_date }} {{ open.currency }} · certified before {{ open.previous_certified }} (retention {{ open.previous_retention }})</p>

        <div v-if="open.status === 'draft'" class="construction-actions">
          <div><label for="pa-period-edit">Period end</label><input id="pa-period-edit" v-model="periodEnd" type="date" /></div>
          <button class="edit-button" type="button" :disabled="isSaving" @click="saveClaims(open)">Save claims</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="act(open, 'submit')">Submit to client</button>
          <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="remove(open)">Delete draft</button>
        </div>
        <p v-if="open.status === 'draft' && !contract.billing_started" class="muted">Submitting the first application locks the original items, budgets and retention.</p>

        <form v-if="open.status === 'submitted'" class="finance-inline-form construction-form" @submit.prevent="certify(open)">
          <div><label for="cert-ref">Certificate reference</label><input id="cert-ref" v-model="certificate.certificate_reference" required maxlength="80" /></div>
          <div><label for="cert-name">Certified by</label><input id="cert-name" v-model="certificate.certifier_name" required maxlength="180" placeholder="Client's engineer" /></div>
          <div><label for="cert-date">Certified on</label><input id="cert-date" v-model="certificate.certified_on" type="date" required /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Record certificate</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="act(open, 'return')">Return to draft</button>
        </form>

        <template v-if="open.can_invoice">
          <div class="metric-list construction-metrics">
            <div><span>Certified to date</span><strong>{{ open.certified_to_date }}</strong></div>
            <div><span>Retention to date</span><strong>{{ open.retention_to_date }}</strong></div>
            <div v-if="open.advance_recovered_to_date && open.advance_recovered_to_date !== '0.00'"><span>Advance recovered to date</span><strong>{{ open.advance_recovered_to_date }}</strong></div>
            <div><span>Due on this certificate</span><strong>{{ open.net_due }} {{ open.currency }}</strong></div>
          </div>
          <form class="finance-inline-form construction-form" @submit.prevent="invoice(open)">
            <div><label for="inv-date">Invoice date</label><input id="inv-date" v-model="invoiceDates.invoice_date" type="date" required /></div>
            <div><label for="inv-due">Due date</label><input id="inv-due" v-model="invoiceDates.due_date" type="date" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Create draft invoice</button>
          </form>
        </template>
      </template>
    </section>

    <section class="construction-section" aria-labelledby="application-history">
      <h3 id="application-history">Certificates</h3>
      <p v-if="history.length === 0" class="muted">No certificates yet.</p>
      <div v-else class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Application</th><th scope="col">Period</th><th scope="col">Certificate</th><th scope="col">Certified to date</th><th scope="col">Retention</th><th scope="col">Advance recovered</th><th scope="col">Net due</th><th scope="col">Invoice</th><th scope="col"><span class="sr-only">PDF</span></th></tr></thead>
          <tbody>
            <tr v-for="application in history" :key="application.id">
              <th scope="row">{{ application.reference }}</th>
              <td>{{ application.period_end }}</td>
              <td>{{ application.certificate_reference }} <span class="muted">{{ application.certified_on }}</span></td>
              <td>{{ application.certified_to_date }}</td>
              <td>{{ application.retention_to_date }}</td>
              <td>{{ application.advance_recovered_to_date ?? "—" }}</td>
              <td :class="{ 'time-over-text': (parseAmount(application.net_due ?? '0', true) ?? 0) < 0 }">{{ application.net_due }}</td>
              <td>{{ application.invoice_number ?? (application.status === "invoiced" ? `#${application.invoice_id}` : "—") }}</td>
              <td><button class="edit-button" type="button" @click="downloadPdf(application)">PDF</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="muted">Certificate invoices are drafts: issue them in the Invoices section. A certificate below the previous one leaves nothing to invoice; correct an issued invoice there with a credit note.</p>
    </section>

    <section v-if="retention" class="construction-section" aria-labelledby="retention-heading">
      <h3 id="retention-heading">Retention</h3>
      <div class="metric-list construction-metrics">
        <div><span>Withheld to date</span><strong>{{ retention.withheld_to_date }}</strong></div>
        <div><span>Released</span><strong>{{ retention.released }}</strong></div>
        <div><span>Held</span><strong>{{ retention.held }} {{ retention.currency }}</strong></div>
      </div>
      <form v-if="retention.can_release" class="finance-inline-form construction-form" @submit.prevent="releaseRetention">
        <div><label for="rel-amount">Release amount</label><input id="rel-amount" v-model="release.amount" required inputmode="decimal" :placeholder="`Up to ${retention.held}`" /></div>
        <div><label for="rel-reason">Reason</label><input id="rel-reason" v-model="release.reason" required maxlength="255" placeholder="Practical completion" /></div>
        <div><label for="rel-date">Invoice date</label><input id="rel-date" v-model="release.invoice_date" type="date" required /></div>
        <div><label for="rel-due">Due date</label><input id="rel-due" v-model="release.due_date" type="date" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Release and invoice</button>
      </form>
      <p v-else-if="!retention.practical_completion_date" class="muted">Retention can be released after practical completion; record its date in the contract terms.</p>
      <ul v-if="retention.releases.length" class="detail-list">
        <li v-for="item in retention.releases" :key="item.id">{{ item.amount }} · {{ item.reason }} <span class="muted">· invoice {{ item.invoice_number ?? `#${item.invoice_id}` }} ({{ item.invoice_status }})</span></li>
      </ul>
    </section>
  </div>
</template>
