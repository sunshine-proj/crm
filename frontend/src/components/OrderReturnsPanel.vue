<script setup lang="ts">
import { onMounted, reactive, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { daysLeft, reasonLabels, returnLines, returnStatusLabels, type ReturnRequest } from "../lib/returns";

/** Returns of one online order for customer service: ask for one, approve or reject, refund or exchange. */
const props = defineProps<{ orderId: number; isManager: boolean; lines: { product_id: number; sku: string }[] }>();
const emit = defineEmits<{ changed: [] }>();

const data = ref<{ returnable: Record<string, number>; window_ends_on: string; returns: ReturnRequest[] } | null>(null);
const errorMessage = ref("");
const notice = ref("");
const form = reactive({ reason: "damaged", resolution: "refund", note: "", refund_shipping: false, override_reason: "", wanted: {} as Record<number, string> });
const exchange = reactive<Record<number, string>>({});
const today = new Date().toISOString().slice(0, 10);

async function load() {
  try {
    data.value = await apiRequest(`/ecommerce/orders/${props.orderId}/returns`);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load returns.");
  }
}

async function act(action: () => Promise<unknown>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
    emit("changed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

function request() {
  const lines = returnLines(form.wanted, data.value?.returnable ?? {}, Object.fromEntries(props.lines.map((line) => [line.product_id, line.sku])));
  if (typeof lines === "string") {
    errorMessage.value = lines;
    return;
  }
  return act(async () => {
    await apiRequest(`/ecommerce/orders/${props.orderId}/returns`, { method: "POST", body: JSON.stringify({ reason: form.reason, resolution: form.resolution, note: form.note, refund_shipping: form.refund_shipping, lines, override_reason: form.override_reason || null }) });
    Object.assign(form, { note: "", override_reason: "", wanted: {} });
  }, "Return recorded.");
}

const decide = (item: ReturnRequest, step: "approve" | "reject" | "refund") => act(() => apiRequest(`/ecommerce/returns/${item.id}/${step}`, { method: "POST", body: "{}" }), step === "refund" ? "Refund requested; above the limit it waits for finance." : step === "approve" ? "Return approved." : "Return rejected.");
const swap = (item: ReturnRequest) => act(() => apiRequest(`/ecommerce/returns/${item.id}/exchange`, { method: "POST", body: JSON.stringify({ lines: [{ sku: exchange[item.id] ?? "", quantity: 1 }] }) }), "Replacement order created.");

watch(() => props.orderId, load);
onMounted(load);
</script>

<template>
  <section v-if="data" aria-labelledby="order-returns-heading">
    <h3 id="order-returns-heading">Returns</h3>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <ul class="detail-list">
      <li v-for="item in data.returns" :key="item.id">
        <strong>{{ item.number }}</strong> · {{ returnStatusLabels[item.status] }} · {{ reasonLabels[item.reason] }} · {{ item.lines.map((line) => `${line.received ?? line.quantity} × ${line.sku}${line.condition ? ` (${line.condition})` : ""}`).join(", ") }}
        <span v-if="item.refund_due" class="muted"> · refund due {{ item.refund_due }} {{ item.currency }}</span>
        <span v-if="item.credit_note" class="muted"> · credit note {{ item.credit_note.number }}</span>
        <span v-if="item.window_override" class="muted"> · late: {{ item.window_override }}</span>
        <span class="construction-actions">
          <button v-if="item.status === 'requested'" class="edit-button" type="button" @click="decide(item, 'approve')">Approve</button>
          <button v-if="item.status === 'requested' || item.status === 'approved'" class="edit-button danger-button" type="button" @click="decide(item, 'reject')">Reject</button>
          <button v-if="item.status === 'received' && item.resolution === 'refund'" class="edit-button" type="button" @click="decide(item, 'refund')">Refund {{ item.refund_due }}</button>
          <template v-if="item.status === 'received' && item.resolution === 'exchange'">
            <label class="sr-only" :for="`exchange-${item.id}`">Replacement SKU</label><input :id="`exchange-${item.id}`" v-model="exchange[item.id]" placeholder="Replacement SKU" size="10" />
            <button class="edit-button" type="button" @click="swap(item)">Send replacement</button>
          </template>
        </span>
      </li>
      <li v-if="data.returns.length === 0" class="muted">No returns.</li>
    </ul>
    <form v-if="Object.keys(data.returnable).length" class="construction-stack" aria-label="Ask for a return" @submit.prevent="request">
      <p class="muted">Window ends {{ data.window_ends_on }} ({{ daysLeft(data.window_ends_on, today) >= 0 ? `${daysLeft(data.window_ends_on, today)} days left` : "ended" }}).</p>
      <div class="finance-inline-form construction-form">
        <div v-for="line in props.lines.filter((item) => data?.returnable[item.product_id])" :key="line.product_id"><label :for="`return-${line.product_id}`">{{ line.sku }} (up to {{ data.returnable[line.product_id] }})</label><input :id="`return-${line.product_id}`" v-model="form.wanted[line.product_id]" inputmode="numeric" size="4" /></div>
        <div><label for="return-reason">Reason</label><select id="return-reason" v-model="form.reason"><option v-for="(label, key) in reasonLabels" :key="key" :value="key">{{ label }}</option></select></div>
        <div><label for="return-resolution">Wants</label><select id="return-resolution" v-model="form.resolution"><option value="refund">Refund</option><option value="exchange">Exchange</option></select></div>
        <label class="construction-check"><input v-model="form.refund_shipping" type="checkbox" /> Refund shipping too</label>
        <div class="construction-wide"><label for="return-note">Note</label><input id="return-note" v-model="form.note" maxlength="1000" /></div>
        <div v-if="props.isManager && daysLeft(data.window_ends_on, today) < 0" class="construction-wide"><label for="return-override">Accept although late, because</label><input id="return-override" v-model="form.override_reason" maxlength="400" /></div>
      </div>
      <div class="construction-actions"><button class="edit-button" type="submit">Record return</button></div>
    </form>
  </section>
</template>
