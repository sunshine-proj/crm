<script setup lang="ts">
import { computed, onMounted, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import type { Contract, CostCode } from "../lib/construction";
import { hasModule } from "../lib/modules";
import { isQuantitySurveyorToken } from "../lib/session";
import BondsPanel from "./BondsPanel.vue";
import ChangeOrdersPanel from "./ChangeOrdersPanel.vue";
import DrawingsPanel from "./DrawingsPanel.vue";
import PlanningPanel from "./PlanningPanel.vue";
import CrewTimePanel from "./CrewTimePanel.vue";
import PunchListPanel from "./PunchListPanel.vue";
import RfiPanel from "./RfiPanel.vue";
import SafetyPanel from "./SafetyPanel.vue";
import WarrantyPanel from "./WarrantyPanel.vue";
import ConstructionCostPanel from "./ConstructionCostPanel.vue";
import ProgressBillingPanel from "./ProgressBillingPanel.vue";
import SiteDiaryPanel from "./SiteDiaryPanel.vue";
import SubcontractsPanel from "./SubcontractsPanel.vue";

/**
 * Construction workspace of a project. Commercial tabs are for quantity surveyors (the API enforces the role); the
 * site tab is open to everyone, and the API decides who may write the diary or verify claims.
 */
const props = defineProps<{ projectId: number }>();

const isSurveyor = isQuantitySurveyorToken(localStorage.getItem("crm_token"));
const tabs = computed(() => [
  ...(isSurveyor ? ["Cost control", "Change orders", "Billing"] : []),
  ...(isSurveyor && hasModule("subcontracting") ? ["Subcontracts"] : []),
  "Site diary",
  "RFIs",
  "Punch list",
  ...(hasModule("time_tracking") ? ["Crew time"] : []),
  ...(hasModule("planning") ? ["Planning"] : []),
  ...(hasModule("drawings") ? ["Drawings"] : []),
  ...(hasModule("site_safety_quality") ? ["Safety"] : []),
  "Warranty",
]);
const siteTabs = ["Site diary", "RFIs", "Punch list", "Crew time", "Planning", "Drawings", "Safety", "Warranty"];
const tab = ref(tabs.value[0]);
const contract = ref<Contract | null>(null);
const costCodes = ref<CostCode[]>([]);
const loadError = ref("");
const isLoading = ref(false);

async function loadContract() {
  if (!isSurveyor) return;
  isLoading.value = true;
  loadError.value = "";
  try {
    contract.value = await apiRequest<Contract>(`/construction/projects/${props.projectId}/contract`).catch((error: unknown) => {
      if (errorText(error, "").startsWith("This project has no construction contract")) return null;
      throw error;
    });
    costCodes.value = contract.value ? await apiRequest<CostCode[]>(`/construction/projects/${props.projectId}/cost-codes`) : [];
  } catch (error) {
    loadError.value = errorText(error, "Unable to load the construction contract.");
  } finally {
    isLoading.value = false;
  }
}

onMounted(loadContract);
watch(() => props.projectId, loadContract);
</script>

<template>
  <section class="detail-card wide construction-panel" aria-labelledby="construction-heading">
    <div class="pm-section-heading">
      <div>
        <p class="card-kicker">Construction</p>
        <h2 id="construction-heading">Contract, cost and site</h2>
      </div>
      <span v-if="contract" class="status-pill">{{ contract.contract_value }} {{ contract.currency }}</span>
    </div>
    <nav class="sales-tabs" aria-label="Construction sections">
      <button v-for="item in tabs" :key="item" type="button" :class="{ active: tab === item }" :aria-pressed="tab === item" @click="tab = item">{{ item }}</button>
    </nav>
    <p v-if="loadError" class="error" role="alert">{{ loadError }}</p>
    <p v-else-if="isLoading" class="muted">Loading the contract…</p>

    <ConstructionCostPanel v-if="tab === 'Cost control'" :project-id="projectId" :contract="contract" :cost-codes="costCodes" @changed="loadContract" />
    <template v-else-if="!siteTabs.includes(tab) && !contract && !isLoading">
      <p class="sales-notice">Set up the contract under Cost control first.</p>
    </template>
    <ChangeOrdersPanel v-else-if="tab === 'Change orders' && contract" :project-id="projectId" :contract="contract" :cost-codes="costCodes" @changed="loadContract" />
    <template v-else-if="tab === 'Billing' && contract">
      <ProgressBillingPanel :project-id="projectId" :contract="contract" @changed="loadContract" />
      <BondsPanel :project-id="projectId" :contract="contract" />
    </template>
    <SubcontractsPanel v-else-if="tab === 'Subcontracts' && contract" :project-id="projectId" :contract="contract" :cost-codes="costCodes" />
    <SiteDiaryPanel v-if="tab === 'Site diary'" :project-id="projectId" />
    <RfiPanel v-if="tab === 'RFIs'" :project-id="projectId" />
    <PunchListPanel v-if="tab === 'Punch list'" :project-id="projectId" />
    <CrewTimePanel v-if="tab === 'Crew time'" :project-id="projectId" />
    <PlanningPanel v-if="tab === 'Planning'" :project-id="projectId" />
    <DrawingsPanel v-if="tab === 'Drawings'" :project-id="projectId" />
    <SafetyPanel v-if="tab === 'Safety'" :project-id="projectId" />
    <WarrantyPanel v-if="tab === 'Warranty'" :project-id="projectId" />
  </section>
</template>
