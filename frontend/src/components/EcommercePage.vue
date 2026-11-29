<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { parseAmount } from "../lib/construction";
import { channelKindLabels, fulfilmentLabels, importLines, orderState, parseSafetyStock, type Channel, type ChannelKind, type ImportRow, type Listing, type OnlineOrder, type OrderDetail } from "../lib/ecommerce";
import { term } from "../lib/modules";
import { isEcommerceManagerToken } from "../lib/session";

/**
 * E-commerce: the online order queue for customer service (payment, stock allocation, cancellation, manual import)
 * and, for e-commerce managers, sales channels and their prices. Orders ship through their sales order under Sales
 * and are dispatched under Inventory; the API decides every amount and stock figure.
 */
type Option = { id: number; label: string };

const isManager = isEcommerceManagerToken(localStorage.getItem("crm_token"));
const tab = ref<"Orders" | "Channels">("Orders");
const channels = ref<Channel[]>([]);
const orders = ref<OnlineOrder[]>([]);
const detail = ref<OrderDetail | null>(null);
const filters = reactive({ channel_id: "", status: "open", payment_status: "" });
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);

const payment = reactive({ reference: "" });
const cancelReason = ref("");
const deliveredOn = ref("");
const blankImport = () => ({ channel_id: "", external_order_id: "", customer_name: "", customer_email: "", shipping_address: "", paid_reference: "", rows: [{ sku: "", quantity: "1", unit_price: "" }] as ImportRow[] });
const manual = reactive(blankImport());
const showImport = ref(false);

const clients = ref<Option[]>([]);
const warehouses = ref<Option[]>([]);
const products = ref<{ id: number; sku: string; name: string; active: boolean }[]>([]);
const blankChannel = () => ({ code: "", name: "", kind: "own_webshop" as ChannelKind, currency: "EUR", client_id: "", warehouse_id: "", allow_backorders: false, active: true });
const channelForm = reactive(blankChannel());
const editingChannel = ref<number | null>(null);
const listingChannel = ref<Channel | null>(null);
const listings = ref<Listing[]>([]);
const prices = reactive<Record<number, { price: string; published: boolean; safety: string }>>({});

const activeChannels = computed(() => channels.value.filter((channel) => channel.active));

async function run(action: () => Promise<unknown>, done: string, fallback = "Unable to save.") {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
  } catch (error) {
    errorMessage.value = errorText(error, fallback);
  } finally {
    isSaving.value = false;
  }
}

async function loadChannels() {
  channels.value = await apiRequest<Channel[]>("/ecommerce/channels");
}

async function loadOrders() {
  const query = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== ""));
  orders.value = await apiRequest<OnlineOrder[]>(`/ecommerce/orders?${query.toString()}`);
}

async function load() {
  try {
    await Promise.all([loadChannels(), loadOrders()]);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load online orders.");
  }
}

async function openOrder(id: number) {
  try {
    detail.value = await apiRequest<OrderDetail>(`/ecommerce/orders/${id}`);
    payment.reference = "";
    cancelReason.value = "";
    deliveredOn.value = "";
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the order.");
  }
}

async function afterOrderChange(order: OrderDetail) {
  detail.value = order;
  await loadOrders();
}

function markPaid(order: OrderDetail) {
  return run(async () => afterOrderChange(await apiRequest<OrderDetail>(`/ecommerce/orders/${order.id}/payment`, { method: "POST", body: JSON.stringify({ reference: payment.reference.trim() }) })), `Order ${order.external_order_id} marked paid.`);
}

function allocate(order: OrderDetail) {
  return run(async () => afterOrderChange(await apiRequest<OrderDetail>(`/ecommerce/orders/${order.id}/allocate`, { method: "POST", body: "{}" })), "Available stock reserved.");
}

function confirmDelivery(order: OrderDetail) {
  // A blank date means now; a date alone means midday that day in the browser's time zone.
  const body = deliveredOn.value ? { delivered_at: `${deliveredOn.value}T12:00:00${offset(new Date(`${deliveredOn.value}T12:00:00`))}` } : {};
  return run(async () => afterOrderChange(await apiRequest<OrderDetail>(`/ecommerce/orders/${order.id}/delivered`, { method: "POST", body: JSON.stringify(body) })), `Delivery of order ${order.external_order_id} confirmed.`);
}

function offset(date: Date): string {
  const minutes = -date.getTimezoneOffset();
  const hours = String(Math.floor(Math.abs(minutes) / 60)).padStart(2, "0");
  return `${minutes < 0 ? "-" : "+"}${hours}:${String(Math.abs(minutes) % 60).padStart(2, "0")}`;
}

function cancel(order: OrderDetail) {
  if (!window.confirm(`Cancel order ${order.external_order_id}? Its reserved stock is released.`)) return;
  return run(async () => afterOrderChange(await apiRequest<OrderDetail>(`/ecommerce/orders/${order.id}/cancel`, { method: "POST", body: JSON.stringify({ reason: cancelReason.value.trim() }) })), `Order ${order.external_order_id} cancelled.`);
}

function importOrder() {
  const lines = importLines(manual.rows);
  if (typeof lines === "string") {
    errorMessage.value = lines;
    return;
  }
  const body = {
    external_order_id: manual.external_order_id.trim(), placed_at: new Date().toISOString().slice(0, 19) + "+00:00",
    customer: { name: manual.customer_name, email: manual.customer_email }, shipping_address: manual.shipping_address, lines,
    ...(manual.paid_reference.trim() ? { payment: { reference: manual.paid_reference.trim() } } : {}),
  };
  return run(async () => {
    const order = await apiRequest<OrderDetail & { duplicate: boolean }>(`/ecommerce/channels/${manual.channel_id}/orders`, { method: "POST", body: JSON.stringify(body) });
    Object.assign(manual, blankImport());
    showImport.value = false;
    await afterOrderChange(order);
    if (order.duplicate) notice.value = `Order ${order.external_order_id} was already imported; it is shown unchanged.`;
  }, "Order imported.");
}

async function loadReferenceData() {
  try {
    const [loadedClients, loadedWarehouses, loadedProducts] = await Promise.all([
      apiRequest<{ id: number; title: string }[]>("/clients"),
      apiRequest<{ id: number; code: string; name: string; active: boolean }[]>("/inventory/warehouses"),
      apiRequest<{ id: number; sku: string; name: string; active: boolean }[]>("/products"),
    ]);
    clients.value = loadedClients.map((client) => ({ id: client.id, label: client.title }));
    warehouses.value = loadedWarehouses.filter((warehouse) => warehouse.active).map((warehouse) => ({ id: warehouse.id, label: `${warehouse.code} ${warehouse.name}` }));
    products.value = loadedProducts;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load clients, warehouses and products.");
  }
}

function editChannel(channel: Channel) {
  editingChannel.value = channel.id;
  Object.assign(channelForm, { code: channel.code, name: channel.name, kind: channel.kind, currency: channel.currency, client_id: String(channel.client_id), warehouse_id: String(channel.warehouse_id), allow_backorders: channel.allow_backorders, active: channel.active });
}

function saveChannel() {
  const id = editingChannel.value;
  const body = JSON.stringify({ ...channelForm, client_id: Number(channelForm.client_id), warehouse_id: Number(channelForm.warehouse_id) });
  return run(async () => {
    await apiRequest(id ? `/ecommerce/channels/${id}` : "/ecommerce/channels", { method: id ? "PUT" : "POST", body });
    editingChannel.value = null;
    Object.assign(channelForm, blankChannel());
    await loadChannels();
  }, id ? "Channel saved." : "Channel created.");
}

async function openListings(channel: Channel) {
  listingChannel.value = channel;
  try {
    listings.value = await apiRequest<Listing[]>(`/ecommerce/channels/${channel.id}/listings`);
    for (const product of products.value) {
      const listing = listings.value.find((item) => item.product_id === product.id);
      prices[product.id] = { price: listing?.price ?? "", published: listing?.published ?? false, safety: listing && listing.safety_stock > 0 ? String(listing.safety_stock) : "" };
    }
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the channel prices.");
  }
}

function saveListing(productId: number) {
  const channel = listingChannel.value;
  const entry = prices[productId];
  if (!channel || !entry) return;
  if (parseAmount(entry.price) === null) {
    errorMessage.value = "Prices are non-negative amounts with at most two decimals.";
    return;
  }
  const safetyStock = parseSafetyStock(entry.safety);
  if (safetyStock === null) {
    errorMessage.value = "Safety stock is a whole number from 0 to 1000000.";
    return;
  }
  return run(async () => {
    await apiRequest(`/ecommerce/channels/${channel.id}/listings/${productId}`, { method: "PUT", body: JSON.stringify({ price: entry.price.trim(), published: entry.published, safety_stock: safetyStock }) });
    await openListings(channel);
  }, "Price saved.");
}

const listingFor = (productId: number) => listings.value.find((item) => item.product_id === productId) ?? null;

onMounted(() => {
  void load();
  if (isManager) void loadReferenceData();
});
</script>

<template>
  <div class="page-content">
    <div class="page-heading">
      <div><p class="eyebrow">E-commerce</p><h1>Online orders</h1></div>
    </div>
    <nav class="sales-tabs" aria-label="E-commerce sections">
      <button v-for="item in (isManager ? ['Orders', 'Channels'] : ['Orders']) as ('Orders' | 'Channels')[]" :key="item" type="button" :class="{ active: tab === item }" :aria-pressed="tab === item" @click="tab = item">{{ item }}</button>
    </nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <template v-if="tab === 'Orders'">
      <section class="construction-section" aria-labelledby="queue-heading">
        <h2 id="queue-heading">Order queue</h2>
        <form class="finance-inline-form construction-form" @submit.prevent="loadOrders">
          <div><label for="filter-channel">Channel</label><select id="filter-channel" v-model="filters.channel_id"><option value="">All channels</option><option v-for="channel in channels" :key="channel.id" :value="String(channel.id)">{{ channel.name }}</option></select></div>
          <div><label for="filter-status">Status</label><select id="filter-status" v-model="filters.status"><option value="">All</option><option value="open">Open</option><option value="cancelled">Cancelled</option></select></div>
          <div><label for="filter-payment">Payment</label><select id="filter-payment" v-model="filters.payment_status"><option value="">All</option><option value="pending">Awaiting payment</option><option value="paid">Paid</option></select></div>
          <button class="edit-button" type="submit">Show</button>
          <button class="edit-button" type="button" :disabled="activeChannels.length === 0" :aria-expanded="showImport" @click="showImport = !showImport">Enter an order</button>
        </form>

        <form v-if="showImport" class="construction-stack" aria-label="Enter an order" @submit.prevent="importOrder">
          <p class="muted">For orders taken by phone or e-mail, or a channel without a connector. The channel order id is the key: entering the same id again shows the existing order.</p>
          <div class="finance-inline-form construction-form">
            <div><label for="import-channel">Channel</label><select id="import-channel" v-model="manual.channel_id" required><option value="" disabled>Channel</option><option v-for="channel in activeChannels" :key="channel.id" :value="String(channel.id)">{{ channel.name }}</option></select></div>
            <div><label for="import-id">Channel order id</label><input id="import-id" v-model="manual.external_order_id" required maxlength="64" /></div>
            <div><label for="import-name">Customer</label><input id="import-name" v-model="manual.customer_name" required maxlength="180" /></div>
            <div><label for="import-email">Email</label><input id="import-email" v-model="manual.customer_email" type="email" required maxlength="180" /></div>
            <div class="construction-wide"><label for="import-address">Shipping address</label><textarea id="import-address" v-model="manual.shipping_address" rows="3" required maxlength="1000" /></div>
            <div><label for="import-paid">Payment reference (if already paid)</label><input id="import-paid" v-model="manual.paid_reference" maxlength="120" /></div>
          </div>
          <fieldset class="dms-fieldset">
            <legend>Lines <span class="muted">· a blank price uses the channel price</span></legend>
            <div v-for="(row, index) in manual.rows" :key="index" class="construction-line">
              <label :for="`import-sku-${index}`" class="sr-only">SKU</label><input :id="`import-sku-${index}`" v-model="row.sku" required placeholder="SKU" />
              <label :for="`import-qty-${index}`" class="sr-only">Quantity</label><input :id="`import-qty-${index}`" v-model="row.quantity" required inputmode="numeric" size="5" />
              <label :for="`import-price-${index}`" class="sr-only">Unit price</label><input :id="`import-price-${index}`" v-model="row.unit_price" inputmode="decimal" placeholder="Unit price" size="8" />
              <button class="edit-button danger-button" type="button" :disabled="manual.rows.length === 1" @click="manual.rows.splice(index, 1)">Remove</button>
            </div>
            <button class="edit-button" type="button" @click="manual.rows.push({ sku: '', quantity: '1', unit_price: '' })">Add line</button>
          </fieldset>
          <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving">Import order</button></div>
        </form>

        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">Total</th><th scope="col">Next step</th><th scope="col">Shipping</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="order in orders" :key="order.id" :class="{ 'is-selected': detail?.id === order.id }">
                <th scope="row">{{ order.external_order_id }}<br /><span class="muted">{{ order.channel.name }} · {{ order.placed_at.slice(0, 10) }}</span></th>
                <td>{{ order.customer_name }}<br /><span class="muted">{{ order.customer_email }}</span></td>
                <td>{{ order.total }} {{ order.currency }}</td>
                <td><span class="order-state" :class="`tone-${orderState(order).tone}`">{{ orderState(order).label }}</span></td>
                <td>{{ fulfilmentLabels[order.fulfilment] }}</td>
                <td><button class="edit-button" type="button" @click="openOrder(order.id)">Open</button></td>
              </tr>
              <tr v-if="orders.length === 0"><td colspan="6" class="muted">No orders match.</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <section v-if="detail" class="construction-section" aria-labelledby="order-heading">
        <h2 id="order-heading">Order {{ detail.external_order_id }} <span class="muted">· {{ detail.order_number }} · {{ detail.channel.name }}</span></h2>
        <p><span class="order-state" :class="`tone-${orderState(detail).tone}`">{{ orderState(detail).label }}</span> · {{ fulfilmentLabels[detail.fulfilment] }} · {{ detail.payment_status === "paid" ? `Paid (${detail.payment_reference})` : "Awaiting payment" }}<template v-if="detail.delivered_at"> · Delivered {{ detail.delivered_at.slice(0, 10) }}</template></p>
        <p v-if="detail.stock_on_payment" class="muted">Stock for this order is reserved when it is paid. Until then the quantities below count as waiting.</p>
        <p class="dms-prewrap">{{ detail.customer_name }} · {{ detail.customer_email }}<br />{{ detail.shipping_address }}</p>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Product</th><th scope="col">Quantity</th><th scope="col">Unit price</th><th scope="col">Line total</th><th scope="col">Reserved</th><th scope="col">Waiting for stock</th></tr></thead>
            <tbody>
              <tr v-for="line in detail.lines" :key="line.product_id">
                <th scope="row">{{ line.sku }} <span class="muted">{{ line.description }}</span></th>
                <td>{{ line.quantity }}</td><td>{{ line.unit_price }}</td><td>{{ line.line_total }}</td><td>{{ line.reserved }}</td>
                <td :class="{ 'time-over-text': line.waiting > 0 }">{{ line.waiting }}</td>
              </tr>
            </tbody>
            <tfoot><tr><th scope="row" colspan="3">Total ({{ detail.currency }}, net)</th><td>{{ detail.total }}</td><td colspan="2"></td></tr></tfoot>
          </table>
        </div>
        <p class="muted">Ship it under Sales (order {{ detail.order_number }}, {{ term("client").toLowerCase() }} account of the channel) and dispatch it under Inventory; dispatch uses up the reserved stock.</p>
        <div v-if="detail.status === 'open'" class="construction-stack">
          <form v-if="detail.payment_status === 'pending'" class="finance-inline-form construction-form" @submit.prevent="markPaid(detail)">
            <div><label for="pay-reference">Payment reference</label><input id="pay-reference" v-model="payment.reference" required maxlength="120" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Mark paid</button>
          </form>
          <div class="construction-actions">
            <button v-if="detail.waiting_for_stock" class="edit-button" type="button" :disabled="isSaving" @click="allocate(detail)">Reserve arrived stock</button>
          </div>
          <form v-if="(detail.fulfilment === 'shipped' || detail.fulfilment === 'invoiced') && !detail.delivered_at" class="finance-inline-form construction-form" @submit.prevent="confirmDelivery(detail)">
            <div><label for="delivered-on">Delivered on (blank: now)</label><input id="delivered-on" v-model="deliveredOn" type="date" /></div>
            <button class="edit-button" type="submit" :disabled="isSaving">Confirm delivery</button>
          </form>
          <form v-if="detail.fulfilment === 'open'" class="finance-inline-form construction-form" @submit.prevent="cancel(detail)">
            <div class="construction-wide"><label for="cancel-reason">Reason for cancelling</label><input id="cancel-reason" v-model="cancelReason" required maxlength="500" /></div>
            <button class="edit-button danger-button" type="submit" :disabled="isSaving">Cancel order</button>
          </form>
        </div>
        <p v-else class="muted">Cancelled: {{ detail.cancel_reason }}</p>
        <h3>Timeline</h3>
        <ol class="detail-list">
          <li v-for="event in detail.events" :key="event.id">{{ event.created_at.slice(0, 16).replace("T", " ") }} · {{ event.actor }}: {{ event.message }}</li>
        </ol>
        <button class="edit-button" type="button" @click="detail = null">Close</button>
      </section>
    </template>

    <template v-else>
      <section class="construction-section" aria-labelledby="channels-heading">
        <h2 id="channels-heading">Sales channels</h2>
        <p class="muted">Orders of a channel are billed to its {{ term("client").toLowerCase() }} account and reserve stock in its warehouse. Prices are net.</p>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Channel</th><th scope="col">Kind</th><th scope="col">Currency</th><th scope="col">Bills to</th><th scope="col">Warehouse</th><th scope="col">State</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="channel in channels" :key="channel.id">
                <th scope="row">{{ channel.code }} {{ channel.name }}</th>
                <td>{{ channelKindLabels[channel.kind] }}</td><td>{{ channel.currency }}</td><td>{{ channel.client_title }}</td><td>{{ channel.warehouse_code }}</td>
                <td>{{ channel.active ? "Active" : "Inactive" }}{{ channel.allow_backorders ? " · backorders" : "" }}</td>
                <td><button class="edit-button" type="button" @click="editChannel(channel)">Edit</button><button class="edit-button" type="button" @click="openListings(channel)">Prices</button></td>
              </tr>
              <tr v-if="channels.length === 0"><td colspan="7" class="muted">No channels yet.</td></tr>
            </tbody>
          </table>
        </div>
        <form class="finance-inline-form construction-form" @submit.prevent="saveChannel">
          <div><label for="channel-code">Code</label><input id="channel-code" v-model="channelForm.code" required maxlength="32" /></div>
          <div><label for="channel-name">Name</label><input id="channel-name" v-model="channelForm.name" required maxlength="120" /></div>
          <div><label for="channel-kind">Kind</label><select id="channel-kind" v-model="channelForm.kind"><option v-for="(label, key) in channelKindLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="channel-currency">Currency</label><input id="channel-currency" v-model="channelForm.currency" required maxlength="3" size="4" /></div>
          <div><label for="channel-client">Bills to</label><select id="channel-client" v-model="channelForm.client_id" required><option value="" disabled>{{ term("client") }} account</option><option v-for="client in clients" :key="client.id" :value="String(client.id)">{{ client.label }}</option></select></div>
          <div><label for="channel-warehouse">Warehouse</label><select id="channel-warehouse" v-model="channelForm.warehouse_id" required><option value="" disabled>Warehouse</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">{{ warehouse.label }}</option></select></div>
          <label class="construction-check"><input v-model="channelForm.allow_backorders" type="checkbox" /> Accept backorders</label>
          <label class="construction-check"><input v-model="channelForm.active" type="checkbox" /> Active</label>
          <button class="edit-button" type="submit" :disabled="isSaving">{{ editingChannel ? "Save channel" : "Add channel" }}</button>
          <button v-if="editingChannel" class="edit-button" type="button" @click="editingChannel = null; Object.assign(channelForm, blankChannel())">Cancel</button>
        </form>
      </section>

      <section v-if="listingChannel" class="construction-section" aria-labelledby="listings-heading">
        <h2 id="listings-heading">Prices on {{ listingChannel.name }} <span class="muted">· {{ listingChannel.currency }}, net</span></h2>
        <p class="muted">"Offered" is what the channel is told it can sell: stock in the warehouse that is not reserved for orders, less the safety stock. Orders that are already placed may still use the safety stock.{{ listingChannel.allow_backorders ? "" : " This channel does not accept backorders, so an order its stock cannot cover is refused." }}</p>
        <div class="finance-table-wrap">
          <table class="finance-table">
            <thead><tr><th scope="col">Product</th><th scope="col">Price</th><th scope="col">Published</th><th scope="col">Safety stock</th><th scope="col">Offered from {{ listingChannel.warehouse_code }}</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="product in products" :key="product.id">
                <th scope="row">{{ product.sku }} <span class="muted">{{ product.name }}{{ product.active ? "" : " · inactive" }}</span></th>
                <td><label class="sr-only" :for="`price-${product.id}`">Price of {{ product.sku }}</label><input v-if="prices[product.id]" :id="`price-${product.id}`" v-model="prices[product.id].price" inputmode="decimal" size="8" placeholder="Not listed" /></td>
                <td><label class="construction-check"><input v-if="prices[product.id]" v-model="prices[product.id].published" type="checkbox" :disabled="!product.active" /><span class="sr-only">Publish {{ product.sku }}</span></label></td>
                <td><label class="sr-only" :for="`safety-${product.id}`">Safety stock of {{ product.sku }}</label><input v-if="prices[product.id]" :id="`safety-${product.id}`" v-model="prices[product.id].safety" inputmode="numeric" size="5" placeholder="0" /></td>
                <td>{{ listingFor(product.id)?.sellable ?? "—" }}</td>
                <td><button class="edit-button" type="button" :disabled="isSaving || !prices[product.id]?.price" @click="saveListing(product.id)">Save</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <button class="edit-button" type="button" @click="listingChannel = null">Close</button>
      </section>
    </template>
  </div>
</template>
