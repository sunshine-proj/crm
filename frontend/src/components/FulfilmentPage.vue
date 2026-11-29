<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { overPacked, tally, type PickList, type QueueEntry } from "../lib/fulfilment";
import { hasModule } from "../lib/modules";
import { isAdminToken, isEcommerceManagerToken } from "../lib/session";
import FulfilmentSetup from "./FulfilmentSetup.vue";
import ReceiveReturnsPanel from "./ReceiveReturnsPanel.vue";

/**
 * Fulfilment for the warehouse, laid out for a phone or a handheld scanner: the packing queue of a warehouse, pick
 * lists, and packing by scanning (a scanner types the code and Enter). The server checks every scan again when the
 * parcel ships; stock, tracking and the order follow from there. Managers set shipping methods and rates, channel
 * warehouses; administrators set 3PL and dropship partners.
 */
type Warehouse = { id: number; code: string; name: string; active: boolean };
const token = localStorage.getItem("crm_token");
const isManager = isEcommerceManagerToken(token);
const isAdmin = isAdminToken(token);
const tab = ref<"Pack" | "Pick lists" | "Returns" | "Setup">("Pack");
const warehouses = ref<Warehouse[]>([]);
const warehouseId = ref<number | null>(null);
const queue = ref<QueueEntry[]>([]);
const selected = ref<Set<number>>(new Set());
const pickLists = ref<PickList[]>([]);
const errorMessage = ref("");
const notice = ref("");
const packing = ref<QueueEntry | null>(null);
const scans = ref<string[]>([]);
const code = ref("");
const scanInput = ref<HTMLInputElement | null>(null);
const carriers = ref<Record<string, string>>({});
const parcel = reactive({ carrier: "manual", tracking_number: "", tracking_url: "", weight_grams: "", length_mm: "", width_mm: "", height_mm: "" });

const progress = computed(() => (packing.value ? tally(packing.value.lines, scans.value) : null));

async function run(action: () => Promise<unknown>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

async function loadQueue() {
  if (!warehouseId.value) return;
  try {
    [queue.value, pickLists.value] = await Promise.all([apiRequest<QueueEntry[]>(`/fulfilment/warehouses/${warehouseId.value}/queue`), apiRequest<PickList[]>(`/fulfilment/pick-lists?warehouse_id=${warehouseId.value}`)]);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the queue.");
  }
}

async function load() {
  try {
    warehouses.value = (await apiRequest<Warehouse[]>("/inventory/warehouses")).filter((warehouse) => warehouse.active);
    warehouseId.value ??= warehouses.value[0]?.id ?? null;
    await loadQueue();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load warehouses.");
  }
}

function toggle(id: number) {
  const next = new Set(selected.value);
  next.has(id) ? next.delete(id) : next.add(id);
  selected.value = next;
}

const createPickList = () => run(async () => {
  await apiRequest("/fulfilment/pick-lists", { method: "POST", body: JSON.stringify({ warehouse_id: warehouseId.value, sales_order_ids: [...selected.value] }) });
  selected.value = new Set();
  tab.value = "Pick lists";
  await loadQueue();
}, "Pick list created.");

const markPicked = (list: PickList) => run(async () => {
  await apiRequest(`/fulfilment/pick-lists/${list.id}/picked`, { method: "POST", body: JSON.stringify({ picked: Object.fromEntries(list.lines.map((line) => [line.product_id, line.picked || line.quantity])) }) });
  await loadQueue();
}, "Marked as picked.");

async function startPacking(entry: QueueEntry) {
  packing.value = entry;
  scans.value = [];
  Object.assign(parcel, { carrier: "manual", tracking_number: "", tracking_url: "", weight_grams: "", length_mm: "", width_mm: "", height_mm: "" });
  try {
    carriers.value = (await apiRequest<{ carriers: Record<string, string> }>(`/fulfilment/orders/${entry.sales_order_id}`)).carriers;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the order.");
  }
  await nextTick();
  scanInput.value?.focus();
}

async function scan() {
  const value = code.value.trim();
  code.value = "";
  if (!value || !packing.value) return;
  errorMessage.value = "";
  try {
    await apiRequest(`/fulfilment/orders/${packing.value.sales_order_id}/scan`, { method: "POST", body: JSON.stringify({ code: value, scanned: scans.value }) });
    scans.value = [...scans.value, value];
    if (navigator.vibrate) navigator.vibrate(30);
  } catch (error) {
    errorMessage.value = errorText(error, "This item does not belong in the parcel.");
    if (navigator.vibrate) navigator.vibrate([80, 40, 80]);
  }
  scanInput.value?.focus();
}

function ship() {
  const entry = packing.value;
  if (!entry || !progress.value || progress.value.units === 0 || overPacked(progress.value)) return;
  const number = (value: string) => (value.trim() === "" ? null : Number(value));
  const body = { warehouse_id: warehouseId.value, scans: scans.value, carrier: parcel.carrier, tracking_number: parcel.tracking_number || null, tracking_url: parcel.tracking_url || null, weight_grams: number(parcel.weight_grams), length_mm: number(parcel.length_mm), width_mm: number(parcel.width_mm), height_mm: number(parcel.height_mm) };
  return run(async () => {
    await apiRequest(`/fulfilment/orders/${entry.sales_order_id}/pack`, { method: "POST", body: JSON.stringify(body) });
    packing.value = null;
    await loadQueue();
  }, `${entry.order_number} shipped.`);
}

onMounted(load);
</script>

<template>
  <div class="page-content fulfilment-page">
    <div class="page-heading"><div><p class="eyebrow">Warehouse</p><h1>Fulfilment</h1></div></div>
    <nav class="sales-tabs" aria-label="Fulfilment sections">
      <button v-for="item in (isManager || isAdmin ? ['Pack', 'Pick lists', 'Returns', 'Setup'] : ['Pack', 'Pick lists', 'Returns']) as ('Pack' | 'Pick lists' | 'Returns' | 'Setup')[]" :key="item" type="button" :class="{ active: tab === item }" :aria-pressed="tab === item" @click="tab = item">{{ item }}</button>
    </nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <div v-if="tab !== 'Setup'" class="finance-inline-form">
      <label for="fulfilment-warehouse">Warehouse</label>
      <select id="fulfilment-warehouse" v-model.number="warehouseId" @change="loadQueue"><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.code }} {{ warehouse.name }}</option></select>
    </div>

    <template v-if="tab === 'Pack' && !packing">
      <ul class="fulfilment-queue">
        <li v-for="entry in queue" :key="entry.sales_order_id">
          <label class="construction-check"><input type="checkbox" :checked="selected.has(entry.sales_order_id)" @change="toggle(entry.sales_order_id)" /> <span class="sr-only">Add {{ entry.order_number }} to a pick list</span></label>
          <div>
            <strong>{{ entry.order_number }}</strong> <span class="muted">{{ entry.external_order_id ?? entry.client }} · {{ entry.placed_at.slice(0, 10) }}</span>
            <p class="muted">{{ entry.lines.map((line) => `${line.quantity} × ${line.sku}`).join(", ") }}</p>
          </div>
          <button class="edit-button fulfilment-big" type="button" @click="startPacking(entry)">Pack</button>
        </li>
        <li v-if="queue.length === 0" class="muted">Nothing to pack here.</li>
      </ul>
      <button class="edit-button" type="button" :disabled="selected.size === 0" @click="createPickList">Pick list for {{ selected.size }} order(s)</button>
    </template>

    <section v-if="tab === 'Pack' && packing && progress" class="construction-section" aria-labelledby="packing-heading">
      <h2 id="packing-heading">Packing {{ packing.order_number }}</h2>
      <p v-if="packing.shipping_address" class="dms-prewrap muted">{{ packing.shipping_address }}</p>
      <form class="fulfilment-scan" @submit.prevent="scan">
        <label for="scan-code">Scan barcode or type SKU</label>
        <input id="scan-code" ref="scanInput" v-model="code" autocomplete="off" autocapitalize="off" enterkeyhint="done" inputmode="text" />
      </form>
      <ul class="fulfilment-tally">
        <li v-for="line in progress.lines" :key="line.product_id" :class="{ done: line.scanned === line.quantity }">
          <span>{{ line.sku }} <span class="muted">{{ line.description }}</span></span><strong>{{ line.scanned }} / {{ line.quantity }}</strong>
        </li>
      </ul>
      <button class="edit-button" type="button" :disabled="scans.length === 0" @click="scans = scans.slice(0, -1)">Undo last scan</button>
      <fieldset class="dms-fieldset">
        <legend>Parcel</legend>
        <div class="finance-inline-form construction-form">
          <div><label for="parcel-carrier">Carrier</label><select id="parcel-carrier" v-model="parcel.carrier"><option v-for="(name, key) in carriers" :key="key" :value="key">{{ name }}</option></select></div>
          <div><label for="parcel-tracking">Tracking number</label><input id="parcel-tracking" v-model="parcel.tracking_number" maxlength="64" autocomplete="off" /></div>
          <div><label for="parcel-link">Tracking link</label><input id="parcel-link" v-model="parcel.tracking_url" type="url" maxlength="500" /></div>
          <div><label for="parcel-weight">Weight (g)</label><input id="parcel-weight" v-model="parcel.weight_grams" inputmode="numeric" size="6" /></div>
          <div><label for="parcel-length">L (mm)</label><input id="parcel-length" v-model="parcel.length_mm" inputmode="numeric" size="5" /></div>
          <div><label for="parcel-width">W (mm)</label><input id="parcel-width" v-model="parcel.width_mm" inputmode="numeric" size="5" /></div>
          <div><label for="parcel-height">H (mm)</label><input id="parcel-height" v-model="parcel.height_mm" inputmode="numeric" size="5" /></div>
        </div>
      </fieldset>
      <div class="construction-actions">
        <button class="edit-button fulfilment-big" type="button" :disabled="progress.units === 0" @click="ship">{{ progress.complete ? "Ship parcel" : `Ship ${progress.units} item(s), rest later` }}</button>
        <button class="edit-button" type="button" @click="packing = null">Back</button>
      </div>
    </section>

    <section v-if="tab === 'Pick lists'" class="construction-section" aria-labelledby="pick-heading">
      <h2 id="pick-heading">Pick lists</h2>
      <article v-for="list in pickLists" :key="list.id" class="fulfilment-pick">
        <h3>#{{ list.id }} · {{ list.orders.map((order) => order.order_number).join(", ") }} <span class="muted">{{ list.status }}</span></h3>
        <ul class="fulfilment-tally">
          <li v-for="line in list.lines" :key="line.product_id"><span>{{ line.sku }} <span class="muted">{{ line.name }}{{ line.barcode ? ` · ${line.barcode}` : "" }}</span></span>
            <label v-if="list.status === 'open'"><span class="sr-only">Picked of {{ line.sku }}</span><input v-model.number="line.picked" type="number" min="0" :max="line.quantity" inputmode="numeric" class="fulfilment-count" /></label>
            <strong>{{ list.status === "open" ? `of ${line.quantity}` : `${line.picked} / ${line.quantity}` }}</strong></li>
        </ul>
        <button v-if="list.status === 'open'" class="edit-button fulfilment-big" type="button" @click="markPicked(list)">Picked</button>
      </article>
      <p v-if="pickLists.length === 0" class="muted">No open pick lists.</p>
    </section>

    <ReceiveReturnsPanel v-if="tab === 'Returns' && hasModule('ecommerce')" :warehouse-id="warehouseId" />
    <FulfilmentSetup v-if="tab === 'Setup'" :is-manager="isManager && hasModule('ecommerce')" :is-admin="isAdmin" :warehouses="warehouses" />
  </div>
</template>
