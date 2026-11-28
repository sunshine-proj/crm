<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { rfiStatusLabels, type Rfi, type RfiStatus } from "../lib/construction";
import { hasModule } from "../lib/modules";

const props = defineProps<{ projectId: number }>();
const items = ref<Rfi[]>([]);
const canWrite = ref(false);
const filter = ref<RfiStatus | "">("");
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const form = reactive({ subject: "", question: "", addressed_to: "", due_date: "", drawing_id: "" });
const drawings = ref<{ id: number; number: string; title: string }[]>([]);
const answers = reactive<Record<number, { answer: string; answered_by: string; answered_on: string; reason: string; due_date: string }>>({});
const overdue = computed(() => items.value.filter((item) => item.overdue).length);

async function load() {
  try {
    const result = await apiRequest<{ can_write: boolean; items: Rfi[] }>(`/construction/projects/${props.projectId}/rfis${filter.value ? `?status=${filter.value}` : ""}`);
    canWrite.value = result.can_write;
    items.value = result.items;
    if (hasModule("drawings") && drawings.value.length === 0) drawings.value = (await apiRequest<{ items: { id: number; number: string; title: string }[] }>(`/construction/projects/${props.projectId}/drawings`).catch(() => ({ items: [] }))).items;
    for (const item of items.value) answers[item.id] ??= { answer: "", answered_by: item.addressed_to, answered_on: today, reason: "", due_date: "" };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load RFIs.");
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
    errorMessage.value = errorText(error, "Unable to save the RFI.");
  } finally {
    isSaving.value = false;
  }
}

function raise() {
  return run(async () => {
    const rfi = await apiRequest<Rfi>(`/construction/projects/${props.projectId}/rfis`, { method: "POST", body: JSON.stringify({ ...form, drawing_id: form.drawing_id ? Number(form.drawing_id) : null }) });
    Object.assign(form, { subject: "", question: "", addressed_to: "", due_date: "", drawing_id: "" });
    notice.value = `${rfi.reference} raised.`;
  }, "RFI raised.");
}

function act(item: Rfi, action: "answer" | "close" | "reopen") {
  const values = answers[item.id];
  const body = action === "answer" ? { action, answer: values.answer, answered_by: values.answered_by, answered_on: values.answered_on } : action === "reopen" ? { action, reason: values.reason, due_date: values.due_date } : { action };
  return run(() => apiRequest(`/construction/rfis/${item.id}/actions`, { method: "POST", body: JSON.stringify(body) }), `${item.reference}: ${action === "answer" ? "answer recorded" : action === "close" ? "closed" : "reopened"}.`);
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <section v-if="canWrite" class="construction-section" aria-labelledby="rfi-form">
      <h3 id="rfi-form">Raise an RFI</h3>
      <form class="finance-inline-form construction-form" @submit.prevent="raise">
        <div class="construction-wide"><label for="rfi-subject">Subject</label><input id="rfi-subject" v-model="form.subject" required maxlength="255" /></div>
        <div><label for="rfi-to">Addressed to</label><input id="rfi-to" v-model="form.addressed_to" required maxlength="180" placeholder="Architect, engineer, client" /></div>
        <div><label for="rfi-due">Answer due</label><input id="rfi-due" v-model="form.due_date" type="date" required /></div>
        <div v-if="drawings.length"><label for="rfi-drawing">Drawing</label><select id="rfi-drawing" v-model="form.drawing_id"><option value="">None</option><option v-for="drawing in drawings" :key="drawing.id" :value="String(drawing.id)">{{ drawing.number }} {{ drawing.title }}</option></select></div>
        <div class="construction-wide"><label for="rfi-question">Question</label><textarea id="rfi-question" v-model="form.question" required rows="3" maxlength="10000" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Raise RFI</button>
      </form>
    </section>
    <section class="construction-section" aria-labelledby="rfi-list">
      <div class="construction-actions">
        <h3 id="rfi-list">RFIs <span v-if="overdue" class="time-over-text">· {{ overdue }} overdue</span></h3>
        <div><label for="rfi-filter">Show</label><select id="rfi-filter" v-model="filter" @change="load"><option value="">All</option><option v-for="(label, key) in rfiStatusLabels" :key="key" :value="key">{{ label }}</option></select></div>
      </div>
      <p v-if="items.length === 0" class="muted">No RFIs.</p>
      <article v-for="item in items" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ item.reference }}<template v-if="item.drawing_number"> · {{ item.drawing_number }}</template> · to {{ item.addressed_to }} · due {{ item.due_date }} · raised by {{ item.raised_by }}</p>
          <h4>{{ item.subject }} <span class="status-pill">{{ rfiStatusLabels[item.status] }}</span> <span v-if="item.overdue" class="time-over-text">overdue</span></h4>
          <p class="dms-prewrap">{{ item.question }}</p>
          <p v-if="item.answer" class="dms-prewrap"><strong>Answer from {{ item.answered_by }} ({{ item.answered_on }}):</strong> {{ item.answer }}</p>
          <p v-if="item.closed_by" class="muted">Closed by {{ item.closed_by }}</p>
          <div v-if="item.can_edit && item.status === 'open'" class="construction-decision">
            <label :for="`rfi-answer-${item.id}`">Answer received</label><textarea :id="`rfi-answer-${item.id}`" v-model="answers[item.id].answer" rows="2" maxlength="10000" />
            <label :for="`rfi-by-${item.id}`">Answered by</label><input :id="`rfi-by-${item.id}`" v-model="answers[item.id].answered_by" maxlength="180" />
            <label :for="`rfi-on-${item.id}`">Answered on</label><input :id="`rfi-on-${item.id}`" v-model="answers[item.id].answered_on" type="date" />
          </div>
          <div v-if="item.can_edit && item.status !== 'open'" class="construction-decision">
            <label :for="`rfi-reason-${item.id}`">Reopen because</label><input :id="`rfi-reason-${item.id}`" v-model="answers[item.id].reason" maxlength="2000" />
            <label :for="`rfi-redue-${item.id}`">New answer due</label><input :id="`rfi-redue-${item.id}`" v-model="answers[item.id].due_date" type="date" />
          </div>
        </div>
        <div v-if="item.can_edit" class="construction-actions">
          <button v-if="item.status === 'open'" class="edit-button" type="button" :disabled="isSaving" @click="act(item, 'answer')">Record answer</button>
          <button v-if="item.status === 'answered'" class="edit-button" type="button" :disabled="isSaving" @click="act(item, 'close')">Close</button>
          <button v-if="item.status !== 'open'" class="edit-button danger-button" type="button" :disabled="isSaving" @click="act(item, 'reopen')">Reopen</button>
        </div>
      </article>
    </section>
  </div>
</template>
