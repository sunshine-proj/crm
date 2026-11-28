<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, downloadFile, errorText } from "../lib/api";
import { hasModule } from "../lib/modules";

/** Finance view of construction: revenue recognition runs per project (posted to contract WIP) and the site payroll export. */
type Project = { id: number; title: string };
type Run = { id: number; as_of: string; currency: string; percent_complete: string | null; earned: string; certified: string; position: string; change: string; created_by: string };
const projects = ref<Project[]>([]);
const projectId = ref("");
const runs = ref<Run[]>([]);
const ledgerActive = ref(false);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const asOf = ref(today);
const payroll = reactive({ from: today.slice(0, 8) + "01", to: today });

async function loadRuns() {
  if (!projectId.value) return;
  try {
    const result = await apiRequest<{ ledger_active: boolean; runs: Run[] }>(`/construction/projects/${projectId.value}/revenue-recognition`);
    ledgerActive.value = result.ledger_active;
    runs.value = result.runs;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load revenue recognition.");
  }
}

async function recognise() {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const run = await apiRequest<Run>(`/construction/projects/${projectId.value}/revenue-recognition`, { method: "POST", body: JSON.stringify({ as_of: asOf.value }) });
    notice.value = run.change === "0.00" ? "No change since the last run; nothing posted." : `Posted ${run.change} ${run.currency} to contract work in progress.`;
    await loadRuns();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to post revenue recognition.");
  } finally {
    isSaving.value = false;
  }
}

function exportPayroll() {
  downloadFile(`/construction/payroll-export?from=${payroll.from}&to=${payroll.to}`, `site-payroll-${payroll.from}-${payroll.to}.csv`, "Unable to export payroll.").catch((error: unknown) => (errorMessage.value = errorText(error, "Unable to export payroll.")));
}

onMounted(async () => {
  projects.value = await apiRequest<Project[]>("/projects").catch(() => []);
});
</script>

<template>
  <section class="finance-section" aria-labelledby="construction-finance">
    <div class="finance-section-heading"><div><p class="card-kicker">Construction</p><h2 id="construction-finance">Revenue recognition and site payroll</h2></div></div>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <form class="finance-inline-form construction-form" @submit.prevent="recognise">
      <div><label for="rr-project">Project</label><select id="rr-project" v-model="projectId" required @change="loadRuns"><option value="" disabled>Project with a contract</option><option v-for="project in projects" :key="project.id" :value="String(project.id)">{{ project.title }}</option></select></div>
      <div><label for="rr-asof">As of</label><input id="rr-asof" v-model="asOf" type="date" :max="today" required /></div>
      <button class="edit-button" type="submit" :disabled="isSaving || !projectId || !ledgerActive">Post revenue recognition</button>
    </form>
    <p v-if="projectId && !ledgerActive" class="muted">Map the four construction accounts under Reporting &amp; mappings to post retention, advances and revenue recognition.</p>
    <div v-if="runs.length" class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">As of</th><th scope="col">Complete</th><th scope="col">Earned</th><th scope="col">Certified</th><th scope="col">WIP position</th><th scope="col">Posted change</th></tr></thead>
        <tbody><tr v-for="run in runs" :key="run.id"><th scope="row">{{ run.as_of }}</th><td>{{ run.percent_complete ?? "—" }}%</td><td>{{ run.earned }}</td><td>{{ run.certified }}</td><td>{{ run.position }}</td><td>{{ run.change }} {{ run.currency }}</td></tr></tbody>
      </table>
    </div>
    <form v-if="hasModule('time_tracking')" class="finance-inline-form construction-form" @submit.prevent="exportPayroll">
      <div><label for="pr-from">Payroll from</label><input id="pr-from" v-model="payroll.from" type="date" required /></div>
      <div><label for="pr-to">To</label><input id="pr-to" v-model="payroll.to" type="date" required /></div>
      <button class="edit-button" type="submit">Export approved site time (CSV)</button>
    </form>
  </section>
</template>
