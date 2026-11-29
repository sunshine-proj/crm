<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { parseAmount } from "../lib/construction";

/**
 * Fulfilment set-up: shipping methods and their rates (e-commerce managers), further warehouses per channel by
 * priority (managers), and 3PL and dropship partners (administrators; the signing secret is shown once).
 */
const props = defineProps<{ isManager: boolean; isAdmin: boolean; warehouses: { id: number; code: string; name: string }[] }>();

type Rate = { countries: string; min_weight_grams: string; max_weight_grams: string; min_order: string; max_order: string; price: string };
type Method = { id: number; code: string; name: string; carrier: string; channel_id: number | null; active: boolean; position: number; rates: { countries: string[]; min_weight_grams: number; max_weight_grams: number | null; min_order: string; max_order: string | null; price: string; currency: string }[] };
type Partner = { id: number; code: string; name: string; kind: "3pl" | "dropship"; warehouse_code: string; url: string; secret_hint: string; active: boolean; connector_url: string; requests: { id: number; status: string; attempts: number; order_number: string | null; last_error: string | null }[] };

const methods = ref<Method[]>([]);
const carriers = ref<Record<string, string>>({});
const channels = ref<{ id: number; name: string; warehouse_code: string }[]>([]);
const partners = ref<Partner[]>([]);
const errorMessage = ref("");
const notice = ref("");
const secret = ref("");
const blankRate = (): Rate => ({ countries: "", min_weight_grams: "", max_weight_grams: "", min_order: "", max_order: "", price: "" });
const form = reactive({ code: "", name: "", carrier: "manual", currency: "EUR", active: true, position: 0, rates: [blankRate()] as Rate[] });
const channelWarehouses = reactive<{ channel_id: number | null; rows: { warehouse_id: number | null; priority: number }[] }>({ channel_id: null, rows: [] });
const partner = reactive({ code: "", name: "", kind: "3pl", warehouse_id: null as number | null, url: "" });

async function load() {
  try {
    if (props.isManager) {
      const result = await apiRequest<{ carriers: Record<string, string>; methods: Method[] }>("/fulfilment/shipping-methods");
      [methods.value, carriers.value] = [result.methods, result.carriers];
      channels.value = await apiRequest("/ecommerce/channels");
    }
    partners.value = await apiRequest<Partner[]>("/fulfilment/partners");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the set-up.");
  }
}

async function act(action: () => Promise<unknown>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

function edit(method: Method) {
  Object.assign(form, { code: method.code, name: method.name, carrier: method.carrier, active: method.active, position: method.position, currency: method.rates[0]?.currency ?? "EUR", rates: method.rates.map((rate) => ({ countries: rate.countries.join(", "), min_weight_grams: rate.min_weight_grams ? String(rate.min_weight_grams) : "", max_weight_grams: rate.max_weight_grams === null ? "" : String(rate.max_weight_grams), min_order: rate.min_order === "0.00" ? "" : rate.min_order, max_order: rate.max_order ?? "", price: rate.price })) });
}

function saveMethod() {
  for (const rate of form.rates) {
    if (parseAmount(rate.price) === null || (rate.min_order && parseAmount(rate.min_order) === null) || (rate.max_order && parseAmount(rate.max_order) === null)) {
      errorMessage.value = "Rate prices and order values are amounts with at most two decimals.";
      return;
    }
  }
  const whole = (value: string) => (value.trim() === "" ? null : Number(value));
  const body = { ...form, rates: form.rates.map((rate) => ({ countries: rate.countries.split(/[\s,]+/).filter(Boolean).map((country) => country.toUpperCase()), min_weight_grams: whole(rate.min_weight_grams), max_weight_grams: whole(rate.max_weight_grams), min_order: rate.min_order || null, max_order: rate.max_order || null, price: rate.price.trim() })) };
  return act(() => apiRequest("/fulfilment/shipping-methods", { method: "PUT", body: JSON.stringify(body) }), "Shipping method saved.");
}

async function openChannel(id: number) {
  try {
    const result = await apiRequest<{ further: { warehouse_id: number; priority: number }[] }>(`/fulfilment/channels/${id}/warehouses`);
    Object.assign(channelWarehouses, { channel_id: id, rows: result.further.map((row) => ({ warehouse_id: row.warehouse_id, priority: row.priority })) });
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the channel warehouses.");
  }
}

const saveChannelWarehouses = () => act(() => apiRequest(`/fulfilment/channels/${channelWarehouses.channel_id}/warehouses`, { method: "PUT", body: JSON.stringify({ warehouses: channelWarehouses.rows.filter((row) => row.warehouse_id) }) }), "Channel warehouses saved.");
const addPartner = () => act(async () => {
  secret.value = (await apiRequest<{ secret: string }>("/fulfilment/partners", { method: "POST", body: JSON.stringify(partner) })).secret;
}, "Partner added. Give it the signing secret below.");

onMounted(load);
</script>

<template>
  <div class="construction-stack">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <section v-if="props.isManager" class="construction-section" aria-labelledby="methods-heading">
      <h2 id="methods-heading">Shipping methods</h2>
      <ul class="detail-list">
        <li v-for="method in methods" :key="method.id">{{ method.name }} <span class="muted">{{ method.code }} · {{ carriers[method.carrier] ?? method.carrier }} · {{ method.rates.map((rate) => `${rate.countries.join("/") || "everywhere"} ${rate.price}`).join("; ") }}{{ method.active ? "" : " · off" }}</span> <button class="edit-button" type="button" @click="edit(method)">Edit</button></li>
      </ul>
      <form class="construction-stack" aria-label="Shipping method" @submit.prevent="saveMethod">
        <div class="finance-inline-form construction-form">
          <div><label for="method-code">Code</label><input id="method-code" v-model="form.code" required maxlength="32" /></div>
          <div><label for="method-name">Name</label><input id="method-name" v-model="form.name" required maxlength="120" /></div>
          <div><label for="method-carrier">Carrier</label><select id="method-carrier" v-model="form.carrier"><option v-for="(name, key) in carriers" :key="key" :value="key">{{ name }}</option></select></div>
          <div><label for="method-currency">Currency</label><select id="method-currency" v-model="form.currency"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
          <label class="construction-check"><input v-model="form.active" type="checkbox" /> Offered</label>
        </div>
        <fieldset class="dms-fieldset">
          <legend>Rates <span class="muted">· the cheapest that fits is charged; no countries means everywhere</span></legend>
          <div v-for="(rate, index) in form.rates" :key="index" class="construction-line">
            <label class="sr-only" :for="`rate-countries-${index}`">Countries</label><input :id="`rate-countries-${index}`" v-model="rate.countries" placeholder="DE, AT" size="10" />
            <label class="sr-only" :for="`rate-min-w-${index}`">From grams</label><input :id="`rate-min-w-${index}`" v-model="rate.min_weight_grams" inputmode="numeric" placeholder="from g" size="6" />
            <label class="sr-only" :for="`rate-max-w-${index}`">Below grams</label><input :id="`rate-max-w-${index}`" v-model="rate.max_weight_grams" inputmode="numeric" placeholder="below g" size="6" />
            <label class="sr-only" :for="`rate-min-o-${index}`">From order value</label><input :id="`rate-min-o-${index}`" v-model="rate.min_order" inputmode="decimal" placeholder="from value" size="7" />
            <label class="sr-only" :for="`rate-price-${index}`">Price</label><input :id="`rate-price-${index}`" v-model="rate.price" inputmode="decimal" placeholder="price" size="6" required />
            <button class="edit-button danger-button" type="button" :disabled="form.rates.length === 1" @click="form.rates.splice(index, 1)">Remove</button>
          </div>
          <button class="edit-button" type="button" @click="form.rates.push(blankRate())">Add rate</button>
        </fieldset>
        <div class="construction-actions"><button class="edit-button" type="submit">Save method</button></div>
      </form>
    </section>

    <section v-if="props.isManager" class="construction-section" aria-labelledby="channel-wh-heading">
      <h2 id="channel-wh-heading">Warehouses per channel</h2>
      <p class="muted">Orders reserve stock in the channel's main warehouse first, then in these by priority (lower first).</p>
      <div class="construction-actions"><button v-for="channel in channels" :key="channel.id" class="edit-button" type="button" :class="{ active: channelWarehouses.channel_id === channel.id }" @click="openChannel(channel.id)">{{ channel.name }} ({{ channel.warehouse_code }})</button></div>
      <form v-if="channelWarehouses.channel_id" class="construction-stack" aria-label="Further warehouses" @submit.prevent="saveChannelWarehouses">
        <div v-for="(row, index) in channelWarehouses.rows" :key="index" class="construction-line">
          <label class="sr-only" :for="`cw-${index}`">Warehouse</label><select :id="`cw-${index}`" v-model.number="row.warehouse_id"><option :value="null" disabled>Warehouse</option><option v-for="warehouse in props.warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.code }}</option></select>
          <label class="sr-only" :for="`cw-priority-${index}`">Priority</label><input :id="`cw-priority-${index}`" v-model.number="row.priority" type="number" min="1" max="100" />
          <button class="edit-button danger-button" type="button" @click="channelWarehouses.rows.splice(index, 1)">Remove</button>
        </div>
        <div class="construction-actions"><button class="edit-button" type="button" @click="channelWarehouses.rows.push({ warehouse_id: null, priority: channelWarehouses.rows.length + 1 })">Add warehouse</button><button class="edit-button" type="submit">Save</button></div>
      </form>
    </section>

    <section class="construction-section" aria-labelledby="partners-heading">
      <h2 id="partners-heading">3PL and dropship partners</h2>
      <div v-if="secret" class="sales-notice" role="status"><p>Signing secret — copy it now, it is not shown again:</p><code class="integration-secret">{{ secret }}</code></div>
      <ul class="detail-list">
        <li v-for="item in partners" :key="item.id"><strong>{{ item.code }}</strong> {{ item.name }} <span class="muted">{{ item.kind }} · runs {{ item.warehouse_code }} · {{ item.url }} · secret …{{ item.secret_hint }} · sends to <code>{{ item.connector_url }}/shipments</code> and <code>/stock</code></span>
          <ul><li v-for="request in item.requests" :key="request.id" class="muted">{{ request.order_number }} · {{ request.status }}{{ request.last_error ? ` · ${request.last_error}` : "" }}</li></ul></li>
        <li v-if="partners.length === 0" class="muted">No partners.</li>
      </ul>
      <form v-if="props.isAdmin" class="finance-inline-form construction-form" aria-label="Add partner" @submit.prevent="addPartner">
        <div><label for="partner-code">Code</label><input id="partner-code" v-model="partner.code" required maxlength="32" /></div>
        <div><label for="partner-name">Name</label><input id="partner-name" v-model="partner.name" required maxlength="120" /></div>
        <div><label for="partner-kind">Kind</label><select id="partner-kind" v-model="partner.kind"><option value="3pl">Logistics provider (3PL)</option><option value="dropship">Dropship supplier</option></select></div>
        <div><label for="partner-warehouse">Runs warehouse</label><select id="partner-warehouse" v-model.number="partner.warehouse_id" required><option :value="null" disabled>Warehouse</option><option v-for="warehouse in props.warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.code }}</option></select></div>
        <div class="construction-wide"><label for="partner-url">Endpoint (https://)</label><input id="partner-url" v-model="partner.url" type="url" required maxlength="500" /></div>
        <button class="edit-button" type="submit">Add partner</button>
      </form>
    </section>
  </div>
</template>
