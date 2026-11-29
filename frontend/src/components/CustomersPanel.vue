<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, downloadFile, errorText } from "../lib/api";
import { addressPayload, blankAddress, formatAddress, type Address, type CustomerDetail, type CustomerSummary } from "../lib/customers";
import { term } from "../lib/modules";

/**
 * Online customers for customer service: search, details, addresses, marketing consent, the data export (right of
 * access) and, for e-commerce managers, erasure. Erasure keeps orders and invoices; it cannot be undone.
 */
const props = defineProps<{ isManager: boolean; clients: { id: number; label: string }[] }>();
const emit = defineEmits<{ showOrders: [customerId: number] }>();

const query = ref("");
const customers = ref<CustomerSummary[]>([]);
const detail = ref<CustomerDetail | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const form = reactive({ name: "", email: "", phone: "", client_id: "" });
const editing = ref(false);
const address = reactive<Address & { kind: "shipping" | "billing"; is_default: boolean }>({ ...blankAddress(), kind: "shipping", is_default: false });
const erasureReference = ref("");

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

async function search() {
  try {
    customers.value = await apiRequest<CustomerSummary[]>(`/ecommerce/customers?q=${encodeURIComponent(query.value.trim())}`);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load customers.");
  }
}

async function open(id: number) {
  try {
    detail.value = await apiRequest<CustomerDetail>(`/ecommerce/customers/${id}`);
    editing.value = false;
    erasureReference.value = "";
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the customer.");
  }
}

function startEdit(customer: CustomerDetail | null) {
  editing.value = true;
  Object.assign(form, customer ? { name: customer.name, email: customer.email, phone: customer.phone ?? "", client_id: customer.client_id ? String(customer.client_id) : "" } : { name: "", email: "", phone: "", client_id: "" });
  if (!customer) detail.value = null;
}

function save() {
  const id = detail.value?.id;
  const body = JSON.stringify({ name: form.name, email: form.email, phone: form.phone || null, client_id: form.client_id ? Number(form.client_id) : null });
  return run(async () => {
    detail.value = await apiRequest<CustomerDetail>(id ? `/ecommerce/customers/${id}` : "/ecommerce/customers", { method: id ? "PUT" : "POST", body });
    editing.value = false;
    await search();
  }, id ? "Customer saved." : "Customer added.");
}

function setConsent(granted: boolean) {
  const customer = detail.value;
  if (!customer) return;
  return run(async () => {
    detail.value = await apiRequest<CustomerDetail>(`/ecommerce/customers/${customer.id}/consent`, { method: "POST", body: JSON.stringify({ granted, source: "customer_service" }) });
  }, granted ? "Marketing consent recorded." : "Marketing consent withdrawn.");
}

function addAddress() {
  const customer = detail.value;
  if (!customer) return;
  const payload = addressPayload(address);
  if (typeof payload === "string") {
    errorMessage.value = payload;
    return;
  }
  return run(async () => {
    detail.value = await apiRequest<CustomerDetail>(`/ecommerce/customers/${customer.id}/addresses`, { method: "POST", body: JSON.stringify({ ...payload, kind: address.kind, is_default: address.is_default }) });
    Object.assign(address, { ...blankAddress(), kind: "shipping", is_default: false });
  }, "Address added.");
}

function removeAddress(id: number) {
  const customer = detail.value;
  if (!customer) return;
  return run(async () => {
    await apiRequest(`/ecommerce/customers/${customer.id}/addresses/${id}`, { method: "DELETE" });
    await open(customer.id);
  }, "Address removed.");
}

function exportData() {
  const customer = detail.value;
  if (!customer) return;
  return run(() => downloadFile(`/ecommerce/customers/${customer.id}/export`, `customer-${customer.id}.json`), "Export downloaded. Hand it over through a secure channel.");
}

function erase() {
  const customer = detail.value;
  if (!customer || !window.confirm(`Erase the personal data of ${customer.name}? Orders and invoices stay, without the person. This cannot be undone.`)) return;
  return run(async () => {
    detail.value = await apiRequest<CustomerDetail>(`/ecommerce/customers/${customer.id}/erase`, { method: "POST", body: JSON.stringify({ reference: erasureReference.value.trim() }) });
    await search();
  }, "Personal data erased.");
}

onMounted(search);
</script>

<template>
  <div class="construction-stack">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <section class="construction-section" aria-labelledby="customers-heading">
      <h2 id="customers-heading">Customers</h2>
      <form class="finance-inline-form construction-form" role="search" @submit.prevent="search">
        <div><label for="customer-search">Name or email</label><input id="customer-search" v-model="query" type="search" /></div>
        <button class="edit-button" type="submit">Search</button>
        <button class="edit-button" type="button" @click="startEdit(null)">Add customer</button>
      </form>
      <div class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Customer</th><th scope="col">Type</th><th scope="col">Orders</th><th scope="col">Marketing</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="customer in customers" :key="customer.id" :class="{ 'is-selected': detail?.id === customer.id }">
              <th scope="row">{{ customer.name }}<br /><span class="muted">{{ customer.email }}</span></th>
              <td>{{ customer.type === "business" ? `Business (${customer.client_title})` : "Consumer" }}{{ customer.guest ? " · guest" : "" }}</td>
              <td>{{ customer.orders }}</td><td>{{ customer.marketing_consent ? "Consented" : "No" }}</td>
              <td><button class="edit-button" type="button" @click="open(customer.id)">Open</button></td>
            </tr>
            <tr v-if="customers.length === 0"><td colspan="5" class="muted">No customers match.</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <form v-if="editing" class="construction-section finance-inline-form construction-form" :aria-label="detail ? 'Edit customer' : 'Add customer'" @submit.prevent="save">
      <div><label for="customer-name">Name</label><input id="customer-name" v-model="form.name" required maxlength="180" /></div>
      <div><label for="customer-email">Email</label><input id="customer-email" v-model="form.email" type="email" required maxlength="180" /></div>
      <div><label for="customer-phone">Phone</label><input id="customer-phone" v-model="form.phone" type="tel" maxlength="40" /></div>
      <div><label for="customer-client">Business account of</label><select id="customer-client" v-model="form.client_id"><option value="">None (consumer)</option><option v-for="client in props.clients" :key="client.id" :value="String(client.id)">{{ client.label }}</option></select></div>
      <button class="edit-button" type="submit" :disabled="isSaving">Save customer</button>
      <button class="edit-button" type="button" @click="editing = false">Cancel</button>
    </form>

    <section v-if="detail && !editing" class="construction-section" aria-labelledby="customer-heading">
      <h2 id="customer-heading">{{ detail.name }} <span class="muted">· {{ detail.email }}</span></h2>
      <template v-if="detail.erased_at">
        <p class="muted">Personal data erased on {{ detail.erased_at.slice(0, 10) }}. Orders and invoices were kept without the person.</p>
      </template>
      <template v-else>
        <p>{{ detail.type === "business" ? `Business account of ${detail.client_title}: orders bill this ${term("client").toLowerCase()}.` : "Consumer: orders bill the channel's account." }} {{ detail.phone ?? "" }}</p>
        <div class="construction-actions">
          <button class="edit-button" type="button" @click="startEdit(detail)">Edit</button>
          <button class="edit-button" type="button" @click="emit('showOrders', detail.id)">Show orders ({{ detail.orders }})</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="exportData">Export data</button>
        </div>
        <h3>Marketing consent</h3>
        <p>{{ detail.marketing_consent ? "Consented" : "Not consented" }}<template v-if="detail.consent_changed_at"> since {{ detail.consent_changed_at.slice(0, 10) }} ({{ detail.consent_source }})</template>.</p>
        <button class="edit-button" type="button" :disabled="isSaving" @click="setConsent(!detail.marketing_consent)">{{ detail.marketing_consent ? "Record withdrawal" : "Record consent" }}</button>
        <details>
          <summary>Consent history</summary>
          <ol class="detail-list"><li v-for="(record, index) in detail.consent_history" :key="index">{{ record.recorded_at.slice(0, 16).replace("T", " ") }} · {{ record.granted ? "granted" : "withdrawn" }} · {{ record.source }} · {{ record.actor }}</li></ol>
        </details>
        <h3>Addresses</h3>
        <ul class="detail-list">
          <li v-for="item in detail.addresses" :key="item.id"><span class="dms-prewrap">{{ formatAddress(item) }}</span><br /><span class="muted">{{ item.kind }}{{ item.is_default ? " · default" : "" }}</span> <button class="edit-button danger-button" type="button" @click="removeAddress(item.id)">Remove</button></li>
        </ul>
        <form class="finance-inline-form construction-form" aria-label="Add address" @submit.prevent="addAddress">
          <div><label for="address-kind">For</label><select id="address-kind" v-model="address.kind"><option value="shipping">Shipping</option><option value="billing">Billing</option></select></div>
          <div><label for="address-name">Name</label><input id="address-name" v-model="address.name" required maxlength="180" /></div>
          <div><label for="address-company">Company</label><input id="address-company" v-model="address.company" maxlength="180" /></div>
          <div><label for="address-line1">Street</label><input id="address-line1" v-model="address.line1" required maxlength="180" /></div>
          <div><label for="address-line2">Address line 2</label><input id="address-line2" v-model="address.line2" maxlength="180" /></div>
          <div><label for="address-postal">Postal code</label><input id="address-postal" v-model="address.postal_code" required maxlength="20" size="8" /></div>
          <div><label for="address-city">City</label><input id="address-city" v-model="address.city" required maxlength="120" /></div>
          <div><label for="address-country">Country (2 letters)</label><input id="address-country" v-model="address.country" required maxlength="2" size="3" /></div>
          <label class="construction-check"><input v-model="address.is_default" type="checkbox" /> Default</label>
          <button class="edit-button" type="submit" :disabled="isSaving">Add address</button>
        </form>
        <form v-if="isManager" class="finance-inline-form construction-form" aria-label="Erase personal data" @submit.prevent="erase">
          <div class="construction-wide"><label for="erase-reference">Erasure request reference</label><input id="erase-reference" v-model="erasureReference" required maxlength="500" /></div>
          <button class="edit-button danger-button" type="submit" :disabled="isSaving">Erase personal data</button>
        </form>
      </template>
      <button class="edit-button" type="button" @click="detail = null">Close</button>
    </section>
  </div>
</template>
