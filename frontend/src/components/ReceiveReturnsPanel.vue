<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import type { ReturnRequest } from "../lib/returns";

/** Approved returns waiting for their parcel, for warehouse staff: count what arrived and its condition. */
const props = defineProps<{ warehouseId: number | null }>();
const returns = ref<ReturnRequest[]>([]);
const counts = reactive<Record<string, { quantity: string; condition: "sellable" | "damaged" }>>({});
const errorMessage = ref("");
const notice = ref("");

async function load() {
  try {
    returns.value = await apiRequest<ReturnRequest[]>("/ecommerce/returns?status=approved");
    for (const item of returns.value) for (const line of item.lines) counts[`${item.id}-${line.product_id}`] ??= { quantity: String(line.quantity), condition: "sellable" };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load returns.");
  }
}

async function receive(item: ReturnRequest) {
  errorMessage.value = "";
  notice.value = "";
  try {
    const lines = item.lines.map((line) => ({ product_id: line.product_id, quantity: Number(counts[`${item.id}-${line.product_id}`]?.quantity ?? 0), condition: counts[`${item.id}-${line.product_id}`]?.condition ?? "sellable" }));
    await apiRequest(`/ecommerce/returns/${item.id}/receive`, { method: "POST", body: JSON.stringify({ warehouse_id: props.warehouseId, lines }) });
    notice.value = `${item.number} received.`;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to receive the return.");
  }
}

onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="receive-returns-heading">
    <h2 id="receive-returns-heading">Returns to receive</h2>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <article v-for="item in returns" :key="item.id" class="fulfilment-pick">
      <h3>{{ item.number }} <span class="muted">order {{ item.external_order_id }}</span></h3>
      <ul class="fulfilment-tally">
        <li v-for="line in item.lines" :key="line.product_id">
          <span>{{ line.sku }} <span class="muted">asked {{ line.quantity }}</span></span>
          <label><span class="sr-only">Received of {{ line.sku }}</span><input v-model="counts[`${item.id}-${line.product_id}`].quantity" inputmode="numeric" class="fulfilment-count" /></label>
          <label><span class="sr-only">Condition of {{ line.sku }}</span><select v-model="counts[`${item.id}-${line.product_id}`].condition"><option value="sellable">Sellable</option><option value="damaged">Damaged (write off)</option></select></label>
        </li>
      </ul>
      <button class="edit-button fulfilment-big" type="button" :disabled="!props.warehouseId" @click="receive(item)">Received</button>
    </article>
    <p v-if="returns.length === 0" class="muted">No returns on their way.</p>
  </section>
</template>
