<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, apiUpload, downloadFile, errorText } from "../lib/api";
import { changeOrderStatusLabels, originLabels, parseAmount, pricedLineAmount, pricedLinesPayload, sumAmounts, type ChangeOrder, type PricedLineRow, type Contract, type CostCode } from "../lib/construction";

const props = defineProps<{ projectId: number; contract: Contract; costCodes: CostCode[] }>();
const emit = defineEmits<{ changed: [] }>();

const changeOrders = ref<ChangeOrder[]>([]);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const editingId = ref<number | null>(null);
const comments = reactive<Record<number, string>>({});
const form = reactive({ title: "", description: "", origin: "client_instruction" as ChangeOrder["origin"], revenue: "", time_impact_days: "0", client_reference: "", lines: [] as { cost_code_id: string; amount: string }[], priced: [] as PricedLineRow[] });
const signedFiles = reactive<Record<number, File | null>>({});
const costTotal = computed(() => sumAmounts(form.lines.filter((line) => line.amount.trim() !== "").map((line) => line.amount.trim())));
const codeLabel = (id: number) => props.costCodes.find((code) => code.id === id)?.code ?? `#${id}`;

async function load() {
  try {
    changeOrders.value = await apiRequest<ChangeOrder[]>(`/construction/projects/${props.projectId}/change-orders`);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load change orders.");
  }
}

function reset() {
  editingId.value = null;
  Object.assign(form, { title: "", description: "", origin: "client_instruction", revenue: "", time_impact_days: "0", client_reference: "", lines: [], priced: [] });
}

function edit(order: ChangeOrder) {
  editingId.value = order.id;
  Object.assign(form, {
    title: order.title, description: order.description, origin: order.origin, revenue: order.revenue, time_impact_days: String(order.time_impact_days),
    client_reference: order.client_reference ?? "", lines: order.cost_lines.map((line) => ({ cost_code_id: String(line.cost_code_id), amount: line.amount })),
    priced: order.priced_lines.map((line) => ({ description: line.description, unit: line.unit, quantity: line.quantity, rate: line.rate })),
  });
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
    errorMessage.value = errorText(error, "Unable to save the change order.");
  } finally {
    isSaving.value = false;
  }
}

function save() {
  const revenue = form.revenue.trim() || "0";
  if (parseAmount(revenue, true) === null || form.lines.some((line) => !line.cost_code_id || parseAmount(line.amount, true) === null)) {
    errorMessage.value = "Amounts may be negative but need at most two decimals, and each cost line needs a cost code.";
    return;
  }
  const priced = pricedLinesPayload(form.priced);
  if (typeof priced === "string") {
    errorMessage.value = priced;
    return;
  }
  if (!/^-?\d{1,4}$/.test(form.time_impact_days.trim())) {
    errorMessage.value = "Time impact is a whole number of days.";
    return;
  }
  const body = {
    title: form.title, description: form.description, origin: form.origin, revenue, time_impact_days: Number(form.time_impact_days),
    client_reference: form.client_reference.trim() || null,
    cost_lines: form.lines.map((line) => ({ cost_code_id: Number(line.cost_code_id), amount: line.amount.trim() })),
    priced_lines: priced,
  };
  const id = editingId.value;
  return run(async () => {
    await apiRequest(id ? `/construction/change-orders/${id}` : `/construction/projects/${props.projectId}/change-orders`, { method: id ? "PUT" : "POST", body: JSON.stringify(body) });
    reset();
  }, id ? "Change order updated." : "Change order created as a draft.");
}

function act(order: ChangeOrder, action: "submit" | "withdraw") {
  return run(() => apiRequest(`/construction/change-orders/${order.id}/${action}`, { method: "POST", body: "{}" }), action === "submit" ? `${order.reference} submitted for a decision.` : `${order.reference} withdrawn.`);
}

function decide(order: ChangeOrder, decision: "approved" | "rejected") {
  return run(() => apiRequest(`/construction/change-orders/${order.id}/decision`, { method: "POST", body: JSON.stringify({ decision, comment: comments[order.id]?.trim() || null }) }), `${order.reference} ${decision}.`);
}

async function downloadPdf(order: ChangeOrder) {
  errorMessage.value = "";
  try {
    await downloadFile(`/construction/change-orders/${order.id}/pdf`, `${order.reference.toLowerCase()}.pdf`, "Unable to download the PDF.");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to download the PDF.");
  }
}

function attachSigned(order: ChangeOrder) {
  const file = signedFiles[order.id];
  if (!file) return;
  const data = new FormData();
  data.append("file", file);
  return run(async () => {
    await apiUpload(`/construction/change-orders/${order.id}/signed-copy`, data, "Unable to upload the signed copy.");
    signedFiles[order.id] = null;
  }, `Signed copy of ${order.reference} stored.`);
}

async function downloadSigned(order: ChangeOrder) {
  errorMessage.value = "";
  try {
    await downloadFile(`/construction/change-orders/${order.id}/signed-copy`, order.signed_copy?.file_name ?? `${order.reference.toLowerCase()}-signed`, "Unable to download the signed copy.");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to download the signed copy.");
  }
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section class="construction-section" aria-labelledby="change-order-form">
      <h3 id="change-order-form">{{ editingId ? "Edit draft change order" : "New change order" }}</h3>
      <form class="construction-stack" @submit.prevent="save">
        <div class="finance-inline-form construction-form">
          <div class="construction-wide"><label for="co-title">Title</label><input id="co-title" v-model="form.title" required maxlength="255" /></div>
          <div><label for="co-origin">Origin</label><select id="co-origin" v-model="form.origin"><option v-for="(label, key) in originLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="co-revenue">Price change ({{ contract.currency }})</label><input id="co-revenue" v-model="form.revenue" inputmode="decimal" placeholder="0.00, negative for omissions" /></div>
          <div><label for="co-days">Time impact (days)</label><input id="co-days" v-model="form.time_impact_days" inputmode="numeric" /></div>
          <div><label for="co-reference">Client reference</label><input id="co-reference" v-model="form.client_reference" maxlength="120" /></div>
          <div class="construction-wide"><label for="co-description">Description</label><textarea id="co-description" v-model="form.description" rows="3" maxlength="10000" /></div>
        </div>
        <fieldset class="dms-fieldset">
          <legend>Priced items <span class="muted">· when given, their total is the price change</span></legend>
          <div v-for="(line, index) in form.priced" :key="index" class="construction-line">
            <label :for="`co-priced-desc-${index}`" class="sr-only">Description</label>
            <input :id="`co-priced-desc-${index}`" v-model="line.description" required maxlength="255" placeholder="Description" />
            <label :for="`co-priced-unit-${index}`" class="sr-only">Unit</label>
            <input :id="`co-priced-unit-${index}`" v-model="line.unit" required maxlength="16" placeholder="Unit" size="5" />
            <label :for="`co-priced-qty-${index}`" class="sr-only">Quantity</label>
            <input :id="`co-priced-qty-${index}`" v-model="line.quantity" required inputmode="decimal" placeholder="Quantity" size="8" />
            <label :for="`co-priced-rate-${index}`" class="sr-only">Rate</label>
            <input :id="`co-priced-rate-${index}`" v-model="line.rate" required inputmode="decimal" placeholder="Rate (negative to omit)" size="10" />
            <span class="muted">{{ pricedLineAmount(line.quantity, line.rate) ?? "—" }}</span>
            <button class="edit-button danger-button" type="button" @click="form.priced.splice(index, 1)">Remove</button>
          </div>
          <button class="edit-button" type="button" @click="form.priced.push({ description: '', unit: '', quantity: '', rate: '' })">Add priced item</button>
        </fieldset>
        <fieldset class="dms-fieldset">
          <legend>Budget adjustments <span v-if="costTotal" class="muted">· total {{ costTotal }}</span></legend>
          <div v-for="(line, index) in form.lines" :key="index" class="construction-line">
            <label :for="`co-line-code-${index}`" class="sr-only">Cost code</label>
            <select :id="`co-line-code-${index}`" v-model="line.cost_code_id" required><option value="" disabled>Cost code</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select>
            <label :for="`co-line-amount-${index}`" class="sr-only">Amount</label>
            <input :id="`co-line-amount-${index}`" v-model="line.amount" inputmode="decimal" placeholder="Amount (may be negative)" />
            <button class="edit-button danger-button" type="button" @click="form.lines.splice(index, 1)">Remove</button>
          </div>
          <button class="edit-button" type="button" :disabled="costCodes.length === 0" @click="form.lines.push({ cost_code_id: '', amount: '' })">Add budget line</button>
        </fieldset>
        <div class="construction-actions">
          <button class="edit-button" type="submit" :disabled="isSaving">{{ editingId ? "Save draft" : "Create draft" }}</button>
          <button v-if="editingId" class="edit-button" type="button" @click="reset">Cancel</button>
        </div>
      </form>
    </section>

    <section class="construction-section" aria-labelledby="change-order-list">
      <h3 id="change-order-list">Change orders</h3>
      <p v-if="changeOrders.length === 0" class="muted">No change orders yet.</p>
      <article v-for="order in changeOrders" :key="order.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ order.reference }} · {{ originLabels[order.origin] }} · {{ order.author_email }}</p>
          <h4>{{ order.title }} <span class="status-pill">{{ changeOrderStatusLabels[order.status] }}</span></h4>
          <p v-if="order.description" class="muted dms-prewrap">{{ order.description }}</p>
          <p>
            Price {{ order.revenue }} {{ contract.currency }} · budget {{ order.cost_total }}
            <template v-if="order.cost_lines.length"> ({{ order.cost_lines.map((line) => `${codeLabel(line.cost_code_id)} ${line.amount}`).join(", ") }})</template>
            · {{ order.time_impact_days }} day{{ Math.abs(order.time_impact_days) === 1 ? "" : "s" }}
          </p>
          <ul v-if="order.priced_lines.length" class="detail-list">
            <li v-for="(line, index) in order.priced_lines" :key="index">{{ line.description }}: {{ line.quantity }} {{ line.unit }} × {{ line.rate }} = {{ line.amount }}</li>
          </ul>
          <p v-if="order.signed_copy" class="muted">Signed copy {{ order.signed_copy.file_name }} · {{ order.signed_copy.uploaded_by }} · {{ order.signed_copy.uploaded_at.slice(0, 10) }}</p>
          <div v-else-if="order.status === 'approved'" class="construction-decision">
            <label :for="`co-signed-${order.id}`">Client's signed copy (PDF or image)</label>
            <input :id="`co-signed-${order.id}`" type="file" accept="application/pdf,image/jpeg,image/png" @change="signedFiles[order.id] = ($event.target as HTMLInputElement).files?.[0] ?? null" />
          </div>
          <p v-if="order.decided_by" class="muted">{{ changeOrderStatusLabels[order.status] }} by {{ order.decided_by }}<template v-if="order.decision_comment"> · {{ order.decision_comment }}</template></p>
          <div v-if="order.status === 'submitted'" class="construction-decision">
            <label :for="`co-comment-${order.id}`">Decision note (required to reject)</label>
            <input :id="`co-comment-${order.id}`" v-model="comments[order.id]" maxlength="500" />
          </div>
        </div>
        <div class="construction-actions">
          <button class="edit-button" type="button" @click="downloadPdf(order)">PDF</button>
          <button v-if="order.signed_copy" class="edit-button" type="button" @click="downloadSigned(order)">Signed copy</button>
          <button v-else-if="order.status === 'approved'" class="edit-button" type="button" :disabled="isSaving || !signedFiles[order.id]" @click="attachSigned(order)">Store signed copy</button>
          <template v-if="order.status === 'draft'">
            <button class="edit-button" type="button" :disabled="isSaving" @click="edit(order)">Edit</button>
            <button class="edit-button" type="button" :disabled="isSaving" @click="act(order, 'submit')">Submit</button>
          </template>
          <template v-if="order.status === 'submitted'">
            <button class="edit-button" type="button" :disabled="isSaving" @click="decide(order, 'approved')">Approve</button>
            <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="decide(order, 'rejected')">Reject</button>
          </template>
          <button v-if="order.status === 'draft' || order.status === 'submitted'" class="edit-button danger-button" type="button" :disabled="isSaving" @click="act(order, 'withdraw')">Withdraw</button>
        </div>
      </article>
      <p class="muted">The author of a change order cannot decide it. Approval adds the price change as a contract item and the budget adjustments to their cost codes.</p>
    </section>
  </div>
</template>
