<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import type { WarrantyClaim } from "../lib/safety";

/** Warranty claims after handover: record, accept or reject, and record the fix with its cost. */
const props = defineProps<{ projectId: number }>();
type Supplier = { id: number; name: string };
const claims = ref<WarrantyClaim[]>([]);
const suppliers = ref<Supplier[]>([]);
const canWrite = ref(false);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const form = reactive({ reported_on: today, reported_by: "", location: "", description: "", supplier_id: "" });
const decisions = reactive<Record<number, { reason: string; resolution: string; fixed_on: string; remedy_cost: string }>>({});

async function load() {
  try {
    const result = await apiRequest<{ can_write: boolean; items: WarrantyClaim[] }>(`/construction/projects/${props.projectId}/warranty-claims`);
    canWrite.value = result.can_write;
    claims.value = result.items;
    for (const claim of claims.value) decisions[claim.id] ??= { reason: "", resolution: "", fixed_on: today, remedy_cost: "0.00" };
    if (canWrite.value && suppliers.value.length === 0) suppliers.value = await apiRequest<Supplier[]>("/inventory/suppliers").catch(() => []);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load warranty claims.");
  }
}

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save the claim.");
  } finally {
    isSaving.value = false;
  }
}

function raise() {
  return run(async () => {
    await apiRequest(`/construction/projects/${props.projectId}/warranty-claims`, { method: "POST", body: JSON.stringify({ ...form, supplier_id: form.supplier_id ? Number(form.supplier_id) : null }) });
    Object.assign(form, { reported_by: "", location: "", description: "", supplier_id: "" });
  }, "Warranty claim recorded.");
}

function act(claim: WarrantyClaim, action: "accept" | "reject" | "fix") {
  const values = decisions[claim.id];
  const body = action === "fix" ? { action, resolution: values.resolution, fixed_on: values.fixed_on, remedy_cost: values.remedy_cost } : { action, reason: values.reason };
  return run(() => apiRequest(`/construction/warranty-claims/${claim.id}/actions`, { method: "POST", body: JSON.stringify(body) }), `${claim.reference} updated.`);
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="raise">
      <div><label for="w-on">Reported on</label><input id="w-on" v-model="form.reported_on" type="date" required /></div>
      <div><label for="w-by">Reported by</label><input id="w-by" v-model="form.reported_by" required maxlength="180" /></div>
      <div><label for="w-where">Location</label><input id="w-where" v-model="form.location" required maxlength="180" /></div>
      <div><label for="w-who">Responsible</label><select id="w-who" v-model="form.supplier_id"><option value="">Own team</option><option v-for="supplier in suppliers" :key="supplier.id" :value="String(supplier.id)">{{ supplier.name }}</option></select></div>
      <div class="construction-wide"><label for="w-what">What is wrong</label><textarea id="w-what" v-model="form.description" required rows="2" maxlength="10000" /></div>
      <button class="edit-button" type="submit" :disabled="isSaving">Record claim</button>
    </form>
    <article v-for="claim in claims" :key="claim.id" class="construction-record">
      <div>
        <p class="card-kicker">{{ claim.reference }} · {{ claim.reported_on }} · {{ claim.reported_by }} · {{ claim.location }} · {{ claim.responsible }}</p>
        <h4>{{ claim.description }} <span class="status-pill">{{ claim.status }}</span></h4>
        <p v-if="claim.resolution" class="muted">{{ claim.resolution }}<template v-if="claim.fixed_on"> · fixed {{ claim.fixed_on }} · cost {{ claim.remedy_cost }}</template></p>
        <div v-if="claim.can_edit && claim.status === 'open'" class="construction-decision"><label :for="`w-reason-${claim.id}`">Reason (required to reject)</label><input :id="`w-reason-${claim.id}`" v-model="decisions[claim.id].reason" maxlength="2000" /></div>
        <div v-if="claim.can_edit && claim.status === 'accepted'" class="construction-decision">
          <label :for="`w-res-${claim.id}`">Fix</label><input :id="`w-res-${claim.id}`" v-model="decisions[claim.id].resolution" maxlength="2000" />
          <label :for="`w-fixed-${claim.id}`">Fixed on</label><input :id="`w-fixed-${claim.id}`" v-model="decisions[claim.id].fixed_on" type="date" />
          <label :for="`w-cost-${claim.id}`">Remedy cost</label><input :id="`w-cost-${claim.id}`" v-model="decisions[claim.id].remedy_cost" inputmode="decimal" />
        </div>
      </div>
      <div v-if="claim.can_edit" class="construction-actions">
        <template v-if="claim.status === 'open'"><button class="edit-button" type="button" :disabled="isSaving" @click="act(claim, 'accept')">Accept</button><button class="edit-button danger-button" type="button" :disabled="isSaving" @click="act(claim, 'reject')">Reject</button></template>
        <button v-if="claim.status === 'accepted'" class="edit-button" type="button" :disabled="isSaving" @click="act(claim, 'fix')">Record fix</button>
      </div>
    </article>
    <p v-if="claims.length === 0" class="muted">No warranty claims.</p>
  </div>
</template>
