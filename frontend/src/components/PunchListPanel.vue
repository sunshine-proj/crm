<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { punchStatusLabels, type PunchItem, type PunchStatus } from "../lib/construction";
import { hasModule } from "../lib/modules";
import SitePhotos from "./SitePhotos.vue";

const props = defineProps<{ projectId: number }>();
type Supplier = { id: number; code: string; name: string };
const items = ref<PunchItem[]>([]);
const suppliers = ref<Supplier[]>([]);
const canWrite = ref(false);
const filter = ref<PunchStatus | "">("");
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const editingId = ref<number | null>(null);
const emptyForm = () => ({ title: "", description: "", location: "", supplier_id: "", due_date: "", drawing_id: "", pin_x: "", pin_y: "" });
const drawings = ref<{ id: number; number: string; title: string }[]>([]);
const form = reactive(emptyForm());
const notes = reactive<Record<number, string>>({});
const counts = computed(() => ({ open: items.value.filter((item) => item.status !== "closed").length, overdue: items.value.filter((item) => item.overdue).length }));

async function load() {
  try {
    const result = await apiRequest<{ can_write: boolean; items: PunchItem[] }>(`/construction/projects/${props.projectId}/punch-items${filter.value ? `?status=${filter.value}` : ""}`);
    canWrite.value = result.can_write;
    items.value = result.items;
    if (canWrite.value && suppliers.value.length === 0) suppliers.value = await apiRequest<Supplier[]>("/inventory/suppliers").catch(() => []);
    if (hasModule("drawings") && drawings.value.length === 0) drawings.value = (await apiRequest<{ items: { id: number; number: string; title: string }[] }>(`/construction/projects/${props.projectId}/drawings`).catch(() => ({ items: [] }))).items;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the punch list.");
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
    errorMessage.value = errorText(error, "Unable to save the punch item.");
  } finally {
    isSaving.value = false;
  }
}

function edit(item: PunchItem) {
  editingId.value = item.id;
  Object.assign(form, { title: item.title, description: item.description, location: item.location, supplier_id: item.supplier_id ? String(item.supplier_id) : "", due_date: item.due_date ?? "", drawing_id: item.drawing_id ? String(item.drawing_id) : "", pin_x: item.pin_x ?? "", pin_y: item.pin_y ?? "" });
}

function save() {
  const body = { title: form.title, description: form.description, location: form.location, supplier_id: form.supplier_id ? Number(form.supplier_id) : null, due_date: form.due_date || null, ...(form.drawing_id ? { drawing_id: Number(form.drawing_id), pin_x: form.pin_x.trim(), pin_y: form.pin_y.trim() } : {}) };
  const id = editingId.value;
  return run(async () => {
    await apiRequest(id ? `/construction/punch-items/${id}/actions` : `/construction/projects/${props.projectId}/punch-items`, { method: "POST", body: JSON.stringify(id ? { action: "edit", ...body } : body) });
    editingId.value = null;
    Object.assign(form, emptyForm());
  }, id ? "Punch item updated." : "Punch item raised.");
}

function act(item: PunchItem, action: "ready" | "close" | "reopen") {
  const note = (notes[item.id] ?? "").trim();
  const body = action === "close" ? { action, evidence: note } : action === "reopen" ? { action, reason: note } : { action };
  return run(async () => {
    await apiRequest(`/construction/punch-items/${item.id}/actions`, { method: "POST", body: JSON.stringify(body) });
    notes[item.id] = "";
  }, `${item.reference}: ${punchStatusLabels[action === "ready" ? "ready_for_inspection" : action === "close" ? "closed" : "open"].toLowerCase()}.`);
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <section v-if="canWrite" class="construction-section" aria-labelledby="punch-form">
      <h3 id="punch-form">{{ editingId ? "Edit punch item" : "Raise a defect" }}</h3>
      <form class="finance-inline-form construction-form" @submit.prevent="save">
        <div class="construction-wide"><label for="punch-title">Defect</label><input id="punch-title" v-model="form.title" required maxlength="255" /></div>
        <div><label for="punch-location">Location</label><input id="punch-location" v-model="form.location" required maxlength="180" placeholder="Level 2, bathroom 2.04" /></div>
        <div><label for="punch-supplier">Responsible</label><select id="punch-supplier" v-model="form.supplier_id"><option value="">Own team</option><option v-for="supplier in suppliers" :key="supplier.id" :value="String(supplier.id)">{{ supplier.name }}</option></select></div>
        <div><label for="punch-due">Fix by</label><input id="punch-due" v-model="form.due_date" type="date" /></div>
        <template v-if="drawings.length">
          <div><label for="punch-drawing">Pin on drawing</label><select id="punch-drawing" v-model="form.drawing_id"><option value="">None</option><option v-for="drawing in drawings" :key="drawing.id" :value="String(drawing.id)">{{ drawing.number }} {{ drawing.title }}</option></select></div>
          <template v-if="form.drawing_id"><div><label for="punch-x">Across (%)</label><input id="punch-x" v-model="form.pin_x" required inputmode="decimal" /></div><div><label for="punch-y">Down (%)</label><input id="punch-y" v-model="form.pin_y" required inputmode="decimal" /></div></template>
        </template>
        <div class="construction-wide"><label for="punch-description">Details</label><textarea id="punch-description" v-model="form.description" rows="2" maxlength="10000" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">{{ editingId ? "Save" : "Raise defect" }}</button>
        <button v-if="editingId" class="edit-button" type="button" @click="editingId = null; Object.assign(form, emptyForm())">Cancel</button>
      </form>
    </section>
    <section class="construction-section" aria-labelledby="punch-list">
      <div class="construction-actions">
        <h3 id="punch-list">Punch list <span class="muted">· {{ counts.open }} not closed</span> <span v-if="counts.overdue" class="time-over-text">· {{ counts.overdue }} overdue</span></h3>
        <div><label for="punch-filter">Show</label><select id="punch-filter" v-model="filter" @change="load"><option value="">All</option><option v-for="(label, key) in punchStatusLabels" :key="key" :value="key">{{ label }}</option></select></div>
      </div>
      <p v-if="items.length === 0" class="muted">No defects recorded.</p>
      <article v-for="item in items" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ item.reference }} · {{ item.location }} · {{ item.responsible }}<template v-if="item.due_date"> · fix by {{ item.due_date }}</template><template v-if="item.defects_period"> · defects period</template></p>
          <h4>{{ item.title }} <span class="status-pill">{{ punchStatusLabels[item.status] }}</span> <span v-if="item.overdue" class="time-over-text">overdue</span></h4>
          <p v-if="item.description" class="muted dms-prewrap">{{ item.description }}</p>
          <p v-if="item.drawing_number" class="muted">Pinned on {{ item.drawing_number }} at {{ item.pin_x }}% across, {{ item.pin_y }}% down</p>
          <SitePhotos v-if="hasModule('drawings')" :project-id="projectId" subject-type="punch_item" :subject-id="item.id" :can-add="item.can_edit && item.status !== 'closed'" />
          <p v-if="item.evidence" class="dms-prewrap"><strong>Closed by {{ item.closed_by }}:</strong> {{ item.evidence }}</p>
          <div v-if="item.can_edit && item.status !== 'open'" class="construction-decision">
            <label :for="`punch-note-${item.id}`">{{ item.status === "ready_for_inspection" ? "Inspection evidence (to close) or reason (to reopen)" : "Reason to reopen" }}</label>
            <input :id="`punch-note-${item.id}`" v-model="notes[item.id]" maxlength="5000" />
          </div>
        </div>
        <div v-if="item.can_edit" class="construction-actions">
          <button v-if="item.status === 'open'" class="edit-button" type="button" :disabled="isSaving" @click="edit(item)">Edit</button>
          <button v-if="item.status === 'open'" class="edit-button" type="button" :disabled="isSaving" @click="act(item, 'ready')">Ready for inspection</button>
          <button v-if="item.status === 'ready_for_inspection'" class="edit-button" type="button" :disabled="isSaving" @click="act(item, 'close')">Close</button>
          <button v-if="item.status !== 'open'" class="edit-button danger-button" type="button" :disabled="isSaving" @click="act(item, 'reopen')">Reopen</button>
        </div>
      </article>
    </section>
  </div>
</template>
