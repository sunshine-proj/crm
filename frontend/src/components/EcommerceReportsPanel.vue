<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { isEcommerceManagerToken, isFinanceToken } from "../lib/session";

/**
 * E-commerce reports from the API (amounts are decimal strings, rates basis points): sales, returns and stock cover
 * for managers; margins, the OSS VAT report and the reconciliation of orders, invoices, payments and payouts for
 * finance. Nothing is added up in the browser.
 */
const props = defineProps<{ channels: { id: number; name: string }[] }>();
const token = localStorage.getItem("crm_token");
const isManager = isEcommerceManagerToken(token);
const isFinance = isFinanceToken(token);
const today = new Date();
const filters = reactive({ from: new Date(today.getFullYear(), today.getMonth(), 1).toISOString().slice(0, 10), to: today.toISOString().slice(0, 10), currency: "EUR", channel_id: props.channels[0]?.id ?? null as number | null });
type Row = Record<string, unknown>;
type Sales = { total: Row; by_channel: Row[]; by_country: Row[]; by_product: Row[] };
type Returns = { by_product: Row[]; by_reason: Row[] };
type Stock = { products: Row[] };
type Margins = { total: Row; orders: Row[] };
type Oss = { rows: Row[]; orders_in_other_currencies: number };
const sales = ref<Sales | null>(null);
const returns = ref<Returns | null>(null);
const stock = ref<Stock | null>(null);
const margins = ref<Margins | null>(null);
const oss = ref<Oss | null>(null);
const reconciliation = ref<Record<string, unknown> | null>(null);
const errorMessage = ref("");

const percent = (bp: unknown) => (typeof bp === "number" ? `${(bp / 100).toFixed(2)} %` : "—");

async function load() {
  errorMessage.value = "";
  const query = `?from=${filters.from}&to=${filters.to}&currency=${filters.currency}`;
  try {
    if (isManager) {
      [sales.value, returns.value] = await Promise.all([apiRequest<Sales>(`/ecommerce/reports/sales${query}`), apiRequest<Returns>(`/ecommerce/reports/returns${query}`)]);
      stock.value = filters.channel_id ? await apiRequest<Stock>(`/ecommerce/reports/stock?channel_id=${filters.channel_id}`) : null;
    }
    if (isFinance) {
      [margins.value, oss.value, reconciliation.value] = await Promise.all([apiRequest<Margins>(`/ecommerce/reports/margins${query}`), apiRequest<Oss>(`/ecommerce/reports/oss?from=${filters.from}&to=${filters.to}`), apiRequest<Record<string, unknown>>("/ecommerce/reports/reconciliation")]);
    }
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the reports.");
  }
}

onMounted(load);
</script>

<template>
  <div class="construction-stack">
    <form class="finance-inline-form construction-form" aria-label="Report period" @submit.prevent="load">
      <div><label for="report-from">From</label><input id="report-from" v-model="filters.from" type="date" required /></div>
      <div><label for="report-to">To</label><input id="report-to" v-model="filters.to" type="date" required /></div>
      <div><label for="report-currency">Currency</label><select id="report-currency" v-model="filters.currency"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
      <div v-if="isManager"><label for="report-channel">Stock of channel</label><select id="report-channel" v-model.number="filters.channel_id"><option v-for="channel in props.channels" :key="channel.id" :value="channel.id">{{ channel.name }}</option></select></div>
      <button class="edit-button" type="submit">Show</button>
    </form>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>

    <section v-if="sales" class="construction-section" aria-labelledby="sales-report-heading">
      <h2 id="sales-report-heading">Sales</h2>
      <p>{{ sales.total.orders }} orders · {{ sales.total.gross }} {{ filters.currency }} paid · {{ sales.total.net }} net · {{ sales.total.tax }} tax · average order {{ sales.total.average_order }}</p>
      <div class="finance-table-wrap"><table class="finance-table"><caption>By channel</caption><thead><tr><th scope="col">Channel</th><th scope="col">Orders</th><th scope="col">Paid</th><th scope="col">Net</th><th scope="col">Average</th></tr></thead>
        <tbody><tr v-for="row in sales.by_channel" :key="String(row.channel)"><th scope="row">{{ row.channel }}</th><td>{{ row.orders }}</td><td>{{ row.gross }}</td><td>{{ row.net }}</td><td>{{ row.average_order }}</td></tr></tbody></table></div>
      <div class="finance-table-wrap"><table class="finance-table"><caption>By country</caption><thead><tr><th scope="col">Country</th><th scope="col">Orders</th><th scope="col">Paid</th><th scope="col">Tax</th></tr></thead>
        <tbody><tr v-for="row in sales.by_country" :key="String(row.country)"><th scope="row">{{ row.country ?? "unknown" }}</th><td>{{ row.orders }}</td><td>{{ row.gross }}</td><td>{{ row.tax }}</td></tr></tbody></table></div>
      <div class="finance-table-wrap"><table class="finance-table"><caption>By product</caption><thead><tr><th scope="col">Product</th><th scope="col">Units</th><th scope="col">Net</th></tr></thead>
        <tbody><tr v-for="row in sales.by_product" :key="String(row.sku)"><th scope="row">{{ row.sku }}</th><td>{{ row.units }}</td><td>{{ row.net }}</td></tr></tbody></table></div>
    </section>

    <section v-if="margins" class="construction-section" aria-labelledby="margin-report-heading">
      <h2 id="margin-report-heading">Gross margin</h2>
      <p>Revenue {{ margins.total.revenue }} · cost {{ margins.total.cost }} · fees {{ margins.total.fees }} · margin {{ margins.total.margin }} ({{ percent(margins.total.margin_bp) }})</p>
      <div class="finance-table-wrap"><table class="finance-table"><thead><tr><th scope="col">Order</th><th scope="col">Revenue</th><th scope="col">Cost</th><th scope="col">Fees</th><th scope="col">Margin</th></tr></thead>
        <tbody><tr v-for="row in margins.orders" :key="String(row.order_id)"><th scope="row">{{ row.external_order_id }} <span class="muted">{{ row.channel }}</span></th><td>{{ row.revenue }}</td><td>{{ row.cost }}</td><td>{{ row.fees }}</td><td>{{ row.margin }} ({{ percent(row.margin_bp) }})</td></tr></tbody></table></div>
    </section>

    <section v-if="returns" class="construction-section" aria-labelledby="return-report-heading">
      <h2 id="return-report-heading">Returns</h2>
      <div class="finance-table-wrap"><table class="finance-table"><thead><tr><th scope="col">Product</th><th scope="col">Dispatched</th><th scope="col">Returned</th><th scope="col">Rate</th></tr></thead>
        <tbody><tr v-for="row in returns.by_product" :key="String(row.sku)"><th scope="row">{{ row.sku }}</th><td>{{ row.dispatched }}</td><td>{{ row.returned }}</td><td>{{ percent(row.return_rate_bp) }}</td></tr></tbody></table></div>
      <p class="muted">{{ returns.by_reason.map((row) => `${row.reason}: ${row.returns}`).join(" · ") || "No returns." }}</p>
    </section>

    <section v-if="stock" class="construction-section" aria-labelledby="stock-report-heading">
      <h2 id="stock-report-heading">Stock cover</h2>
      <div class="finance-table-wrap"><table class="finance-table"><thead><tr><th scope="col">Product</th><th scope="col">On hand</th><th scope="col">Sellable</th><th scope="col">Sold in 30 days</th><th scope="col">Cover (days)</th></tr></thead>
        <tbody><tr v-for="row in stock.products" :key="String(row.sku)" :class="{ 'time-over-text': row.slow_mover }"><th scope="row">{{ row.sku }}{{ row.slow_mover ? " · slow mover" : "" }}</th><td>{{ row.on_hand }}</td><td>{{ row.sellable }}</td><td>{{ row.dispatched_30_days }}</td><td>{{ row.cover_days ?? "—" }}</td></tr></tbody></table></div>
    </section>

    <section v-if="oss" class="construction-section" aria-labelledby="oss-report-heading">
      <h2 id="oss-report-heading">OSS / IOSS VAT (EUR)</h2>
      <div class="finance-table-wrap"><table class="finance-table"><thead><tr><th scope="col">Scheme</th><th scope="col">Country</th><th scope="col">Rate</th><th scope="col">Orders</th><th scope="col">Net</th><th scope="col">VAT</th></tr></thead>
        <tbody><tr v-for="row in oss.rows" :key="`${row.scheme}-${row.country}-${row.rate_bp}`"><th scope="row">{{ row.scheme }}</th><td>{{ row.country }}</td><td>{{ percent(row.rate_bp) }}</td><td>{{ row.orders }}</td><td>{{ row.net }}</td><td>{{ row.tax }}</td></tr>
          <tr v-if="oss.rows.length === 0"><td colspan="6" class="muted">No OSS sales in the period.</td></tr></tbody></table></div>
      <p v-if="oss.orders_in_other_currencies" class="muted">{{ oss.orders_in_other_currencies }} OSS order(s) in other currencies need converting before filing.</p>
    </section>

    <section v-if="reconciliation" class="construction-section" aria-labelledby="online-reconciliation-heading">
      <h2 id="online-reconciliation-heading">Orders, invoices, payments and payouts</h2>
      <p>{{ reconciliation.reconciled ? "Everything lines up." : "Some records need attention:" }}</p>
      <ul class="detail-list">
        <li v-for="(rows, key) in reconciliation" v-show="Array.isArray(rows) && rows.length" :key="key">{{ String(key).replace(/_/g, " ") }}: {{ (rows as Row[]).length }}</li>
      </ul>
    </section>
  </div>
</template>
