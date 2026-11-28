<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { crewRows, type CrewSheet } from "../lib/construction";
import { formatMinutes } from "../lib/timeTracking";

/** Crew sheets: one day's hours for several workers, each saved as a pending time entry in the worker's name. */
const props = defineProps<{ projectId: number }>();

type Person = { id: number; email: string };
type Task = { id: number; title: string; project_id: number | null };
const sheets = ref<CrewSheet[] | null>(null);
const people = ref<Person[]>([]);
const tasks = ref<Task[]>([]);
const forbidden = ref(false);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const emptyRow = () => ({ user_id: "", hours: "", task_id: "" });
const form = reactive({ work_date: today, description: "", task_id: "", billable: false, rows: [emptyRow(), emptyRow(), emptyRow()] });

async function load() {
  try {
    sheets.value = await apiRequest<CrewSheet[]>(`/construction/projects/${props.projectId}/crew-time`);
    const [loadedPeople, loadedTasks] = await Promise.all([apiRequest<Person[]>("/projects/managers"), apiRequest<Task[]>("/tasks")]);
    people.value = loadedPeople;
    tasks.value = loadedTasks.filter((task) => task.project_id === props.projectId);
  } catch (error) {
    const message = errorText(error, "Unable to load crew sheets.");
    if (message.startsWith("Crew sheets show time per worker")) forbidden.value = true;
    else errorMessage.value = message;
  }
}

async function save() {
  const rows = crewRows(form.rows);
  if (typeof rows === "string") {
    errorMessage.value = rows;
    return;
  }
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const sheet = await apiRequest<CrewSheet>(`/construction/projects/${props.projectId}/crew-time`, {
      method: "POST",
      body: JSON.stringify({ work_date: form.work_date, description: form.description, task_id: form.task_id ? Number(form.task_id) : null, billable: form.billable, rows }),
    });
    notice.value = `${sheet.rows.length} time entries (${formatMinutes(sheet.total_minutes)}) recorded for approval.`;
    Object.assign(form, { description: "", rows: [emptyRow(), emptyRow(), emptyRow()] });
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to record the crew sheet.");
  } finally {
    isSaving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="forbidden" class="muted">Crew sheets show time per worker, so only site managers, the project manager and finance see them.</p>
    <template v-else>
      <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
      <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
      <section class="construction-section" aria-labelledby="crew-form">
        <h3 id="crew-form">Record crew time</h3>
        <form class="construction-stack" @submit.prevent="save">
          <div class="finance-inline-form construction-form">
            <div><label for="crew-date">Work date</label><input id="crew-date" v-model="form.work_date" type="date" :max="today" required /></div>
            <div class="construction-wide"><label for="crew-description">Work done</label><input id="crew-description" v-model="form.description" required maxlength="255" /></div>
            <div><label for="crew-task">Task (default)</label><select id="crew-task" v-model="form.task_id"><option value="">No task</option><option v-for="task in tasks" :key="task.id" :value="String(task.id)">{{ task.title }}</option></select></div>
            <div><label class="construction-check"><input v-model="form.billable" type="checkbox" /> Billable</label></div>
          </div>
          <fieldset class="dms-fieldset">
            <legend>Workers</legend>
            <div v-for="(row, index) in form.rows" :key="index" class="construction-line">
              <label class="sr-only" :for="`crew-user-${index}`">Worker</label>
              <select :id="`crew-user-${index}`" v-model="row.user_id"><option value="">Worker</option><option v-for="person in people" :key="person.id" :value="String(person.id)">{{ person.email }}</option></select>
              <label class="sr-only" :for="`crew-task-${index}`">Task</label>
              <select :id="`crew-task-${index}`" v-model="row.task_id"><option value="">Default task</option><option value="none">No task</option><option v-for="task in tasks" :key="task.id" :value="String(task.id)">{{ task.title }}</option></select>
              <label class="sr-only" :for="`crew-hours-${index}`">Hours</label>
              <input :id="`crew-hours-${index}`" v-model="row.hours" class="construction-percent" inputmode="decimal" placeholder="Hours" />
              <button class="edit-button danger-button" type="button" @click="form.rows.splice(index, 1)">Remove</button>
            </div>
            <button class="edit-button" type="button" @click="form.rows.push(emptyRow())">Add worker</button>
          </fieldset>
          <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving">Record crew sheet</button></div>
          <p class="muted">Each row becomes a pending time entry in the worker's name, approved as usual. Workers can withdraw their own pending entries.</p>
        </form>
      </section>
      <section class="construction-section" aria-labelledby="crew-list">
        <h3 id="crew-list">Crew sheets</h3>
        <p v-if="sheets && sheets.length === 0" class="muted">No crew sheets yet.</p>
        <article v-for="sheet in sheets ?? []" :key="sheet.id" class="construction-record">
          <div>
            <p class="card-kicker">{{ sheet.work_date }} · recorded by {{ sheet.recorded_by }}</p>
            <h4>{{ sheet.description }} · {{ formatMinutes(sheet.total_minutes) }}</h4>
            <p class="muted">{{ sheet.rows.map((row) => `${row.user_email} ${formatMinutes(row.minutes)}`).join(" · ") }}</p>
          </div>
        </article>
      </section>
    </template>
  </div>
</template>
