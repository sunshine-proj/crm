<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { isFinanceToken } from "../lib/session";

/**
 * Tax codes for online sales outside the domestic case: destination VAT per EU country (One-Stop Shop), the reverse
 * charge for EU businesses and zero-rated exports. Finance sets them; orders keep the code they were imported with.
 */
type Rate = { id: number; kind: "destination" | "reverse_charge" | "export"; country: string | null; tax_code: string; rate_bp: number; active: boolean };
const kindLabels: Record<Rate["kind"], string> = { destination: "Destination VAT", reverse_charge: "Reverse charge (EU business)", export: "Export (outside the EU)" };

const canEdit = isFinanceToken(localStorage.getItem("crm_token"));
const rates = ref<Rate[]>([]);
const codes = ref<{ code: string; name: string; rate_percent: string; active: boolean }[]>([]);
const form = reactive({ kind: "destination" as Rate["kind"], country: "", tax_code: "" });
const errorMessage = ref("");
const notice = ref("");

async function load() {
  try {
    rates.value = await apiRequest<Rate[]>("/ecommerce/tax-rates");
    if (canEdit) codes.value = await apiRequest("/finance/tax-codes");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the tax codes.");
  }
}

async function save() {
  errorMessage.value = "";
  notice.value = "";
  try {
    await apiRequest("/ecommerce/tax-rates", { method: "PUT", body: JSON.stringify({ kind: form.kind, country: form.kind === "destination" ? form.country.trim().toUpperCase() : null, tax_code: form.tax_code }) });
    notice.value = "Tax code set. New orders use it.";
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

async function remove(rate: Rate) {
  if (!window.confirm(`Remove the ${kindLabels[rate.kind].toLowerCase()} code${rate.country ? ` for ${rate.country}` : ""}? Orders needing it are then refused until it is set again.`)) return;
  try {
    await apiRequest(`/ecommerce/tax-rates/${rate.id}`, { method: "DELETE" });
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to remove.");
  }
}

onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="tax-rates-heading">
    <h2 id="tax-rates-heading">Tax on online sales</h2>
    <p class="muted">Domestic sales use the organisation's standard code. Destination VAT applies with the One-Stop Shop setting under Settings → Modules → E-commerce.</p>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <div class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">For</th><th scope="col">Country</th><th scope="col">Tax code</th><th scope="col">Rate</th><th v-if="canEdit" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="rate in rates" :key="rate.id">
            <th scope="row">{{ kindLabels[rate.kind] }}</th><td>{{ rate.country ?? "—" }}</td><td>{{ rate.tax_code }}{{ rate.active ? "" : " (inactive)" }}</td><td>{{ (rate.rate_bp / 100).toFixed(2) }} %</td>
            <td v-if="canEdit"><button class="edit-button danger-button" type="button" @click="remove(rate)">Remove</button></td>
          </tr>
          <tr v-if="rates.length === 0"><td :colspan="canEdit ? 5 : 4" class="muted">None set.</td></tr>
        </tbody>
      </table>
    </div>
    <form v-if="canEdit" class="finance-inline-form construction-form" aria-label="Set a tax code" @submit.prevent="save">
      <div><label for="tax-kind">For</label><select id="tax-kind" v-model="form.kind"><option v-for="(label, key) in kindLabels" :key="key" :value="key">{{ label }}</option></select></div>
      <div v-if="form.kind === 'destination'"><label for="tax-country">EU country (2 letters)</label><input id="tax-country" v-model="form.country" required maxlength="2" size="3" /></div>
      <div><label for="tax-code">Tax code</label><select id="tax-code" v-model="form.tax_code" required><option value="" disabled>Tax code</option><option v-for="code in codes.filter((item) => item.active)" :key="code.code" :value="code.code">{{ code.code }} · {{ code.rate_percent }} %</option></select></div>
      <button class="edit-button" type="submit">Set</button>
    </form>
  </section>
</template>
