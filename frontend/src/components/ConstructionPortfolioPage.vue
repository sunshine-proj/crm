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
type CashMonth = { month: string; in: string; out: string; net: string; cumulative: string };
type Commitment = { supplier_name: string; currency: string; subcontracts: number; value: string; approved: string; remaining: string; retention_held: string; open_claims: number };
const cashFlow = ref<{ currency: string; months: CashMonth[] }[]>([]);
const commitments = ref<Commitment[]>([]);

async function load() {
  isLoading.value = true;
  errorMessage.value = "";
  try {
    portfolio.value = await apiRequest<Portfolio>(`/construction/portfolio${includeFinished.value ? "?include_finished=1" : ""}`);
    cashFlow.value = await apiRequest<{ currency: string; months: CashMonth[] }[]>("/construction/portfolio/cash-flow?months=6");
    commitments.value = await apiRequest<Commitment[]>("/construction/portfolio/subcontractors").catch(() => []);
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
      <section v-for="block in cashFlow" :key="block.currency" class="construction-section" aria-label="Cash flow forecast">
        <h2>Cash flow forecast · {{ block.currency }}</h2>
        <div class="finance-table-wrap"><table class="finance-table">
          <thead><tr><th scope="col">Month</th><th scope="col">In</th><th scope="col">Out</th><th scope="col">Net</th><th scope="col">Cumulative</th></tr></thead>
          <tbody><tr v-for="row in block.months" :key="row.month"><th scope="row">{{ row.month }}</th><td>{{ row.in }}</td><td>{{ row.out }}</td><td :class="{ 'time-over-text': amountTone(row.net) === 'bad' }">{{ row.net }}</td><td :class="{ 'time-over-text': amountTone(row.cumulative) === 'bad' }">{{ row.cumulative }}</td></tr></tbody>
        </table></div>
        <p class="muted">An estimate: open invoice and bill balances by due date, then the work still to certify (net of retention) and the cost still to come spread evenly to each project's planned end.</p>
      </section>
      <section v-if="commitments.length" class="construction-section" aria-label="Subcontractor commitments">
        <h2>Subcontractor commitments</h2>
        <div class="finance-table-wrap"><table class="finance-table">
          <thead><tr><th scope="col">Subcontractor</th><th scope="col">Active</th><th scope="col">Value</th><th scope="col">Approved</th><th scope="col">Remaining</th><th scope="col">Retention held</th><th scope="col">Open claims</th></tr></thead>
          <tbody><tr v-for="row in commitments" :key="row.supplier_name + row.currency"><th scope="row">{{ row.supplier_name }}</th><td>{{ row.subcontracts }}</td><td>{{ row.value }} {{ row.currency }}</td><td>{{ row.approved }}</td><td>{{ row.remaining }}</td><td>{{ row.retention_held }}</td><td>{{ row.open_claims }}</td></tr></tbody>
        </table></div>
      </section>
      <p class="finance-report-basis">Backlog is contract value (with approved change orders) not yet certified. Forecast margin, percent complete and over/under billing use each project's cost report (cost-to-cost). Over/under billing is certified minus earned revenue: positive means billed ahead of the work. Totals are per currency; nothing is converted.</p>
    </template>
  </div>
</template>
