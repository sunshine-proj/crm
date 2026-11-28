<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import type { SubcontractClaim } from "../lib/construction";

/** Finance view of approved subcontractor claims that still need a vendor bill (net of retention). */
const emit = defineEmits<{ billed: [] }>();
const claims = ref<SubcontractClaim[]>([]);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const forms = reactive<Record<number, { vendor_reference: string; bill_date: string; due_date: string }>>({});

async function load() {
  try {
    claims.value = await apiRequest<SubcontractClaim[]>("/subcontracts/claims/payable-queue");
    for (const claim of claims.value) forms[claim.id] ??= { vendor_reference: claim.supplier_reference ?? "", bill_date: today, due_date: "" };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load subcontractor claims.");
  }
}

async function bill(claim: SubcontractClaim) {
  const form = forms[claim.id];
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await apiRequest(`/subcontracts/claims/${claim.id}/payable`, { method: "POST", body: JSON.stringify({ vendor_reference: form.vendor_reference.trim() || null, bill_date: form.bill_date, due_date: form.due_date || null }) });
    notice.value = `Vendor bill recorded for ${claim.supplier_name} (${claim.subcontract_reference} claim ${claim.number}).`;
    await load();
    emit("billed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to record the vendor bill.");
  } finally {
    isSaving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <section class="finance-section" aria-labelledby="subcontract-payables">
    <div class="finance-section-heading"><div><p class="card-kicker">Subcontracting</p><h2 id="subcontract-payables">Approved claims to bill</h2></div></div>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <p v-if="claims.length === 0" class="muted">No approved subcontractor claims are waiting for a vendor bill.</p>
    <article v-for="claim in claims" :key="claim.id" class="construction-record">
      <div>
        <p class="card-kicker">{{ claim.project_title }} · {{ claim.subcontract_reference }} {{ claim.subcontract_title }} · claim {{ claim.number }} to {{ claim.period_end }}</p>
        <h4>{{ claim.supplier_name }}: {{ claim.net_payable }} {{ claim.currency }} payable</h4>
        <p class="muted">Approved to date {{ claim.approved_to_date }}, retention {{ claim.retention_to_date }}, approved by {{ claim.decided_by }}.</p>
        <p v-if="claim.compliant === false" :class="claim.compliance_override ? 'muted' : 'error'">{{ claim.compliance_override ? `Compliance override: ${claim.compliance_override}` : "Compliance documents are missing or expired." }}</p>
        <form class="finance-inline-form construction-form" @submit.prevent="bill(claim)">
          <div><label :for="`bill-ref-${claim.id}`">Vendor invoice reference</label><input :id="`bill-ref-${claim.id}`" v-model="forms[claim.id].vendor_reference" required maxlength="80" /></div>
          <div><label :for="`bill-date-${claim.id}`">Bill date</label><input :id="`bill-date-${claim.id}`" v-model="forms[claim.id].bill_date" type="date" required /></div>
          <div><label :for="`bill-due-${claim.id}`">Due date</label><input :id="`bill-due-${claim.id}`" v-model="forms[claim.id].due_date" type="date" /></div>
          <button class="edit-button" type="submit" :disabled="isSaving || (claim.compliant === false && !claim.compliance_override)">Record vendor bill</button>
        </form>
      </div>
    </article>
  </section>
</template>
