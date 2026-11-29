<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { describePromotion, promotionKindLabels, promotionPayload, type Promotion, type PromotionForm } from "../lib/promotions";

/** Discount codes and automatic promotions; the API works out every discount, the screen only sets the terms. */
const props = defineProps<{ isManager: boolean; products: { id: number; sku: string; name: string }[] }>();

const promotions = ref<Promotion[]>([]);
const errorMessage = ref("");
const notice = ref("");
const editing = ref<number | null>(null);
const blank = (): PromotionForm => ({ name: "", code: "", kind: "percentage", percent: "", amount: "", currency: "EUR", buy_quantity: "", get_quantity: "", minimum_order: "", product_ids: [], valid_from: "", valid_until: "", usage_limit: "", per_customer_limit: "", active: true });
const form = reactive<PromotionForm>(blank());

async function load() {
  try {
    promotions.value = await apiRequest<Promotion[]>("/promotions");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load promotions.");
  }
}

function edit(promotion: Promotion | null) {
  editing.value = promotion?.id ?? null;
  const text = (value: number | string | null) => (value === null ? "" : String(value));
  Object.assign(form, promotion ? {
    name: promotion.name, code: promotion.code ?? "", kind: promotion.kind, percent: text(promotion.percent), amount: text(promotion.amount), currency: promotion.currency ?? "EUR",
    buy_quantity: text(promotion.buy_quantity), get_quantity: text(promotion.get_quantity), minimum_order: text(promotion.minimum_order), product_ids: [...promotion.product_ids],
    valid_from: promotion.valid_from?.slice(0, 10) ?? "", valid_until: promotion.valid_until?.slice(0, 10) ?? "", usage_limit: text(promotion.usage_limit), per_customer_limit: text(promotion.per_customer_limit), active: promotion.active,
  } : blank());
}

async function save() {
  errorMessage.value = "";
  notice.value = "";
  const body = promotionPayload(form);
  if (typeof body === "string") {
    errorMessage.value = body;
    return;
  }
  try {
    await apiRequest(editing.value ? `/promotions/${editing.value}` : "/promotions", { method: editing.value ? "PUT" : "POST", body: JSON.stringify(body) });
    notice.value = editing.value ? "Promotion saved." : "Promotion added.";
    edit(null);
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save the promotion.");
  }
}

onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="promotions-heading">
    <h2 id="promotions-heading">Promotions</h2>
    <p class="muted">Automatic promotions (no code) apply to orders of the own webshop; codes apply where the customer enters them. Orders from platforms keep the discount the platform applied.</p>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <div class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">Promotion</th><th scope="col">Code</th><th scope="col">Terms</th><th scope="col">State</th><th v-if="props.isManager" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="promotion in promotions" :key="promotion.id">
            <th scope="row">{{ promotion.name }}</th><td>{{ promotion.code ?? "automatic" }}</td><td>{{ describePromotion(promotion) }}</td><td>{{ promotion.active ? "Active" : "Off" }}</td>
            <td v-if="props.isManager"><button class="edit-button" type="button" @click="edit(promotion)">Edit</button></td>
          </tr>
          <tr v-if="promotions.length === 0"><td :colspan="props.isManager ? 5 : 4" class="muted">No promotions yet.</td></tr>
        </tbody>
      </table>
    </div>
    <form v-if="props.isManager" class="finance-inline-form construction-form" :aria-label="editing ? 'Edit promotion' : 'Add promotion'" @submit.prevent="save">
      <div><label for="promo-name">Name</label><input id="promo-name" v-model="form.name" required maxlength="120" /></div>
      <div><label for="promo-code">Code (blank: automatic)</label><input id="promo-code" v-model="form.code" maxlength="32" /></div>
      <div><label for="promo-kind">Kind</label><select id="promo-kind" v-model="form.kind"><option v-for="(label, key) in promotionKindLabels" :key="key" :value="key">{{ label }}</option></select></div>
      <div v-if="form.kind === 'percentage'"><label for="promo-percent">Percent off</label><input id="promo-percent" v-model="form.percent" inputmode="decimal" size="6" /></div>
      <div v-if="form.kind === 'fixed'"><label for="promo-amount">Amount off</label><input id="promo-amount" v-model="form.amount" inputmode="decimal" size="8" /></div>
      <template v-if="form.kind === 'buy_x_get_y'">
        <div><label for="promo-buy">Buy</label><input id="promo-buy" v-model="form.buy_quantity" inputmode="numeric" size="4" /></div>
        <div><label for="promo-get">Get free</label><input id="promo-get" v-model="form.get_quantity" inputmode="numeric" size="4" /></div>
      </template>
      <div><label for="promo-minimum">Minimum order</label><input id="promo-minimum" v-model="form.minimum_order" inputmode="decimal" size="8" /></div>
      <div><label for="promo-currency">Currency</label><select id="promo-currency" v-model="form.currency"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
      <div><label for="promo-from">From</label><input id="promo-from" v-model="form.valid_from" type="date" /></div>
      <div><label for="promo-until">Until</label><input id="promo-until" v-model="form.valid_until" type="date" /></div>
      <div><label for="promo-limit">Uses in total</label><input id="promo-limit" v-model="form.usage_limit" inputmode="numeric" size="6" /></div>
      <div><label for="promo-per-customer">Uses per customer</label><input id="promo-per-customer" v-model="form.per_customer_limit" inputmode="numeric" size="4" /></div>
      <div class="construction-wide"><label for="promo-products">Only for products (none chosen: all)</label><select id="promo-products" v-model="form.product_ids" multiple size="4"><option v-for="product in props.products" :key="product.id" :value="product.id">{{ product.sku }} {{ product.name }}</option></select></div>
      <label class="construction-check"><input v-model="form.active" type="checkbox" /> Active</label>
      <button class="edit-button" type="submit">{{ editing ? "Save promotion" : "Add promotion" }}</button>
      <button v-if="editing" class="edit-button" type="button" @click="edit(null)">Cancel</button>
    </form>
  </section>
</template>
