<script setup lang="ts">
import { onMounted, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { amountTone, type Portfolio } from "../lib/construction";
import { detailHref } from "../lib/route";

/** Company view of construction contracts for quantity surveyors: backlog, margin, billing position and retention. */
const portfolio = ref<Portfolio | null>(null);
const includeFinished = ref(false);
const errorMessage = ref("");
const isLoading = ref(true);

async function load() {
  isLoading.value = true;
  errorMessage.value = "";
  try {
    portfolio.value = await apiRequest<Portfolio>(`/construction/portfolio${includeFinished.value ? "?include_finished=1" : ""}`);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the construction portfolio.");
  } finally {
    isLoading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="page-content">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Construction</p>
        <h1>Contract portfolio</h1>
      </div>
      <label class="construction-check"><input v-model="includeFinished" type="checkbox" @change="load" /> Include completed and cancelled projects</label>
    </div>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="isLoading" class="muted">Loading…</p>
    <template v-else-if="portfolio">
      <p v-if="portfolio.projects.length === 0" class="muted">No construction contracts yet. Set one up from a project's Construction panel.</p>
      <div v-else class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Project</th><th scope="col">Contract</th><th scope="col">Certified</th><th scope="col">Backlog</th><th scope="col">Forecast cost</th><th scope="col">Forecast margin</th><th scope="col">Complete</th><th scope="col">Over/under billed</th><th scope="col">Retention held by client</th><th scope="col">Retention withheld from subs</th><th scope="col">Open items</th></tr></thead>
          <tbody>
            <tr v-for="row in portfolio.projects" :key="row.project_id">
              <th scope="row"><a :href="detailHref('project', row.project_id)">{{ row.project_title }}</a><span class="muted"> {{ row.client_title }} · {{ row.status.replace("_", " ") }}</span></th>
              <td>{{ row.contract }} {{ row.currency }}</td>
              <td>{{ row.certified }}</td>
              <td>{{ row.backlog }}</td>
              <td>{{ row.forecast_cost }}</td>
              <td :class="{ 'time-over-text': row.margin_warning || amountTone(row.margin) === 'bad' }">{{ row.margin }}</td>
              <td>{{ row.percent_complete ?? "—" }}%</td>
              <td>{{ row.over_under_billing }}</td>
              <td>{{ row.retention_receivable }}</td>
              <td>{{ row.retention_payable }}</td>
              <td>{{ row.open_rfis }} RFI · {{ row.open_punch_items }} defects</td>
            </tr>
            <tr v-for="total in portfolio.totals" :key="total.currency" class="finance-table-total">
              <th scope="row">Total {{ total.currency }}</th>
              <td>{{ total.contract }}</td><td>{{ total.certified }}</td><td>{{ total.backlog }}</td><td>{{ total.forecast_cost }}</td><td>{{ total.margin }}</td><td></td><td>{{ total.over_under_billing }}</td><td>{{ total.retention_receivable }}</td><td>{{ total.retention_payable }}</td><td></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="finance-report-basis">Backlog is contract value (with approved change orders) not yet certified. Forecast margin, percent complete and over/under billing use each project's cost report (cost-to-cost). Over/under billing is certified minus earned revenue: positive means billed ahead of the work. Totals are per currency; nothing is converted.</p>
    </template>
  </div>
</template>
