<script setup lang="ts">
import { onMounted, reactive, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { bondExpiryText, bondKindLabels, bondStatusLabels, parseAmount, type BondKind, type Contract, type ContractBond } from "../lib/construction";

/**
 * Bonds and guarantees given to the client under the contract (bid, performance, advance payment, retention). The API
 * keeps the amount in the contract currency and reminds the recorder before a held bond expires.
 */
const props = defineProps<{ projectId: number; contract: Contract }>();

const bonds = ref<ContractBond[]>([]);
const warningDays = ref(30);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const blank = () => ({ kind: "performance" as BondKind, issuer: "", reference: "", amount: "", issued_on: today, expires_on: "" });
const form = reactive(blank());
const editingId = ref<number | null>(null);
const closeOn = reactive<Record<number, string>>({});

async function load() {
  try {
    const result = await apiRequest<{ warning_days: number; bonds: ContractBond[] }>(`/construction/projects/${props.projectId}/bonds`);
    warningDays.value = result.warning_days;
    bonds.value = result.bonds;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the bonds.");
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
    errorMessage.value = errorText(error, "Unable to save the bond.");
  } finally {
    isSaving.value = false;
  }
}

function save() {
  if (parseAmount(form.amount) === null || parseAmount(form.amount) === 0) {
    errorMessage.value = "The bond amount is positive with at most two decimals.";
    return;
  }
  const body = JSON.stringify({ ...form, amount: form.amount.trim() });
  const id = editingId.value;
  return run(async () => {
    await apiRequest(id ? `/construction/bonds/${id}` : `/construction/projects/${props.projectId}/bonds`, { method: id ? "PUT" : "POST", body });
    Object.assign(form, blank());
    editingId.value = null;
  }, id ? "Bond updated." : "Bond recorded.");
}

function edit(bond: ContractBond) {
  editingId.value = bond.id;
  Object.assign(form, { kind: bond.kind, issuer: bond.issuer, reference: bond.reference, amount: bond.amount, issued_on: bond.issued_on, expires_on: bond.expires_on });
}

function cancelEdit() {
  editingId.value = null;
  Object.assign(form, blank());
}

function close(bond: ContractBond, status: "returned" | "called") {
  return run(() => apiRequest(`/construction/bonds/${bond.id}/close`, { method: "POST", body: JSON.stringify({ status, closed_on: closeOn[bond.id] || today }) }), `${bondKindLabels[bond.kind]} ${bond.reference} marked ${status}.`);
}

onMounted(load);
watch(() => props.projectId, load);
</script>

<template>
  <section class="construction-section" aria-labelledby="bonds-heading">
    <h3 id="bonds-heading">Bonds and guarantees <span class="muted">· {{ contract.currency }}</span></h3>
    <p class="muted">Bonds the client holds under this contract. Whoever records a bond is reminded {{ warningDays }} days before it expires while it is still held.</p>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <div v-if="bonds.length" class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">Bond</th><th scope="col">Issuer</th><th scope="col">Amount</th><th scope="col">Issued</th><th scope="col">Expires</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="bond in bonds" :key="bond.id">
            <th scope="row">{{ bondKindLabels[bond.kind] }}<br /><span class="muted">{{ bond.reference }}</span></th>
            <td>{{ bond.issuer }}</td>
            <td>{{ bond.amount }}</td>
            <td>{{ bond.issued_on }}</td>
            <td>{{ bond.expires_on }}<br /><span v-if="bondExpiryText(bond, today, warningDays).text" :class="bondExpiryText(bond, today, warningDays).warn ? 'error' : 'muted'">{{ bondExpiryText(bond, today, warningDays).text }}</span></td>
            <td><span class="status-pill">{{ bondStatusLabels[bond.status] }}</span><template v-if="bond.closed_on"> {{ bond.closed_on }}</template></td>
            <td>
              <span v-if="bond.status === 'held'" class="construction-actions">
                <button class="edit-button" type="button" :disabled="isSaving" @click="edit(bond)">Edit</button>
                <label class="sr-only" :for="`bond-close-${bond.id}`">Date returned or called for {{ bond.reference }}</label>
                <input :id="`bond-close-${bond.id}`" v-model="closeOn[bond.id]" type="date" :max="today" />
                <button class="edit-button" type="button" :disabled="isSaving" @click="close(bond, 'returned')">Returned</button>
                <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="close(bond, 'called')">Called</button>
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="muted">No bonds recorded.</p>
    <form class="finance-inline-form construction-form" @submit.prevent="save">
      <div><label for="bond-kind">Kind</label><select id="bond-kind" v-model="form.kind"><option v-for="(label, key) in bondKindLabels" :key="key" :value="key">{{ label }}</option></select></div>
      <div><label for="bond-issuer">Issuer</label><input id="bond-issuer" v-model="form.issuer" required maxlength="180" placeholder="Bank or insurer" /></div>
      <div><label for="bond-reference">Reference</label><input id="bond-reference" v-model="form.reference" required maxlength="120" /></div>
      <div><label for="bond-amount">Amount</label><input id="bond-amount" v-model="form.amount" required inputmode="decimal" /></div>
      <div><label for="bond-issued">Issued</label><input id="bond-issued" v-model="form.issued_on" type="date" required /></div>
      <div><label for="bond-expires">Expires</label><input id="bond-expires" v-model="form.expires_on" type="date" required :min="form.issued_on" /></div>
      <button class="edit-button" type="submit" :disabled="isSaving">{{ editingId ? "Save bond" : "Record bond" }}</button>
      <button v-if="editingId" class="edit-button" type="button" @click="cancelEdit">Cancel</button>
    </form>
  </section>
</template>
