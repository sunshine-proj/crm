<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { costKindLabels, equipmentStatusLabels, isHours, machineWarnings, type Machine, type MachineCost, type Usage } from "../lib/equipment";
import { isSiteManagerToken } from "../lib/session";

/** Equipment register: everyone sees it; site managers keep it; whoever runs a project's site logs usage. */
type Option = { id: number; title?: string; name?: string; code?: string; email?: string };
const machines = ref<Machine[]>([]);
const projects = ref<Option[]>([]);
const suppliers = ref<Option[]>([]);
const people = ref<Option[]>([]);
const selected = ref<Machine | null>(null);
const usage = ref<Usage[]>([]);
const costs = ref<MachineCost[]>([]);
const costCodes = ref<Option[]>([]);
const includeRetired = ref(false);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const canManage = isSiteManagerToken(localStorage.getItem("crm_token"));
const today = new Date().toISOString().slice(0, 10);
const emptyForm = () => ({ id: null as number | null, code: "", name: "", category: "", serial_number: "", ownership: "owned" as "owned" | "hired", currency: "EUR", charge_rate: "", hire_supplier_id: "", hire_rate: "", on_hire_date: "", planned_off_hire_date: "", next_service_date: "", inspection_valid_until: "", responsible_id: "", meter_hours: "" });
const form = reactive(emptyForm());
const usageForm = reactive({ project_id: "", cost_code_id: "", work_date: today, hours: "", meter_hours: "", note: "" });
const costForm = reactive({ kind: "fuel" as MachineCost["kind"], cost_date: today, amount: "", description: "", project_id: "", cost_code_id: "" });
const assignTo = ref("");
const offHireDate = ref(today);
const warnings = computed(() => machines.value.filter((machine) => machineWarnings(machine).length > 0).length);

async function run<T>(action: () => Promise<T>, done: string): Promise<T | undefined> {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const result = await action();
    notice.value = done;
    return result;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
    return undefined;
  } finally {
    isSaving.value = false;
  }
}

async function load() {
  try {
    machines.value = await apiRequest<Machine[]>(`/equipment${includeRetired.value ? "?include_retired=1" : ""}`);
    if (projects.value.length === 0) {
      const [loadedProjects, loadedPeople] = await Promise.all([apiRequest<Option[]>("/projects"), apiRequest<Option[]>("/projects/managers")]);
      projects.value = loadedProjects;
      people.value = loadedPeople;
      if (canManage) suppliers.value = await apiRequest<Option[]>("/inventory/suppliers").catch(() => []);
    }
    if (selected.value) await open(selected.value.id);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the equipment register.");
  }
}

async function open(id: number) {
  selected.value = machines.value.find((machine) => machine.id === id) ?? null;
  if (!selected.value) return;
  usage.value = await apiRequest<Usage[]>(`/equipment/${id}/usage`);
  costs.value = canManage ? await apiRequest<MachineCost[]>(`/equipment/${id}/costs`) : [];
  usageForm.project_id = selected.value.project_id ? String(selected.value.project_id) : "";
  await loadCostCodes(usageForm.project_id);
}

async function loadCostCodes(projectId: string) {
  costCodes.value = projectId ? await apiRequest<Option[]>(`/equipment/projects/${projectId}/cost-codes`).catch(() => []) : [];
}

function edit(machine: Machine) {
  Object.assign(form, {
    id: machine.id, code: machine.code, name: machine.name, category: machine.category, serial_number: machine.serial_number ?? "", ownership: machine.ownership, currency: machine.currency, charge_rate: machine.charge_rate,
    hire_supplier_id: machine.hire_supplier_id ? String(machine.hire_supplier_id) : "", hire_rate: machine.hire_rate ?? "", on_hire_date: machine.on_hire_date ?? "", planned_off_hire_date: machine.planned_off_hire_date ?? "",
    next_service_date: machine.next_service_date ?? "", inspection_valid_until: machine.inspection_valid_until ?? "", responsible_id: machine.responsible_id ? String(machine.responsible_id) : "", meter_hours: machine.meter_hours,
  });
}

async function save() {
  const body: Record<string, unknown> = { code: form.code, name: form.name, category: form.category, serial_number: form.serial_number, charge_rate: form.charge_rate.trim(), next_service_date: form.next_service_date || null, inspection_valid_until: form.inspection_valid_until || null, responsible_id: form.responsible_id ? Number(form.responsible_id) : null };
  if (!form.id) Object.assign(body, { ownership: form.ownership, currency: form.currency });
  if (form.meter_hours.trim()) body.meter_hours = form.meter_hours.trim();
  if (form.ownership === "hired" && form.hire_supplier_id) Object.assign(body, { hire_supplier_id: Number(form.hire_supplier_id), hire_rate: form.hire_rate.trim(), on_hire_date: form.on_hire_date, planned_off_hire_date: form.planned_off_hire_date || null });
  const id = form.id;
  await run(() => apiRequest(id ? `/equipment/${id}` : "/equipment", { method: id ? "PUT" : "POST", body: JSON.stringify(body) }), id ? "Machine updated." : "Machine added to the register.");
  Object.assign(form, emptyForm());
  await load();
}

async function act(path: string, body: Record<string, unknown>, done: string) {
  await run(() => apiRequest(`/equipment/${selected.value?.id}/${path}`, { method: "POST", body: JSON.stringify(body) }), done);
  await load();
}

async function logUsage() {
  if (!isHours(usageForm.hours)) {
    errorMessage.value = "Hours are a number from 0.1 to 24 with one decimal.";
    return;
  }
  const body = { project_id: Number(usageForm.project_id), cost_code_id: usageForm.cost_code_id ? Number(usageForm.cost_code_id) : null, work_date: usageForm.work_date, hours: usageForm.hours.trim(), meter_hours: usageForm.meter_hours.trim() || null, note: usageForm.note };
  await run(() => apiRequest(`/equipment/${selected.value?.id}/usage`, { method: "POST", body: JSON.stringify(body) }), "Usage logged and charged to the project.");
  Object.assign(usageForm, { hours: "", meter_hours: "", note: "" });
  await load();
}

async function recordCost() {
  const body = { kind: costForm.kind, cost_date: costForm.cost_date, amount: costForm.amount.trim(), description: costForm.description, project_id: costForm.project_id ? Number(costForm.project_id) : null, cost_code_id: costForm.cost_code_id ? Number(costForm.cost_code_id) : null };
  await run(() => apiRequest(`/equipment/${selected.value?.id}/costs`, { method: "POST", body: JSON.stringify(body) }), "Cost recorded.");
  Object.assign(costForm, { amount: "", description: "" });
  await load();
}

onMounted(load);
</script>

<template>
  <div class="page-content">
    <div class="page-heading">
      <div><p class="eyebrow">Construction</p><h1>Equipment and plant</h1></div>
      <label class="construction-check"><input v-model="includeRetired" type="checkbox" @change="load" /> Show retired</label>
    </div>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <p v-if="warnings" class="error" role="status">{{ warnings }} machine{{ warnings === 1 ? " needs" : "s need" }} attention.</p>

    <section class="construction-section" aria-labelledby="register">
      <h2 id="register">Register</h2>
      <div class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Machine</th><th scope="col">Status</th><th scope="col">Where</th><th scope="col">Hours</th><th scope="col">Rate / h</th><th scope="col">Attention</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="machine in machines" :key="machine.id">
              <th scope="row">{{ machine.code }} {{ machine.name }}<span class="muted"> · {{ machine.category }} · {{ machine.ownership }}</span></th>
              <td><span class="status-pill">{{ equipmentStatusLabels[machine.status] }}</span></td>
              <td>{{ machine.project_title ?? (machine.status === "available" ? "Yard" : "—") }}</td>
              <td>{{ machine.meter_hours }}</td>
              <td>{{ machine.charge_rate }} {{ machine.currency }}</td>
              <td class="time-over-text">{{ machineWarnings(machine).join(" · ") }}</td>
              <td><button class="edit-button" type="button" @click="open(machine.id)">Open</button><button v-if="canManage" class="edit-button" type="button" @click="edit(machine)">Edit</button></td>
            </tr>
            <tr v-if="machines.length === 0"><td colspan="7" class="muted">No equipment registered.</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="selected" class="construction-section" aria-labelledby="machine-detail">
      <h2 id="machine-detail">{{ selected.code }} {{ selected.name }} <span class="status-pill">{{ equipmentStatusLabels[selected.status] }}</span></h2>
      <p class="muted">
        <template v-if="selected.ownership === 'hired'">Hired from {{ selected.hire_supplier_name }} at {{ selected.hire_rate }} / day since {{ selected.on_hire_date }}<template v-if="selected.planned_off_hire_date">, planned off-hire {{ selected.planned_off_hire_date }}</template><template v-if="selected.off_hired_on">, off-hired {{ selected.off_hired_on }}</template>. </template>
        Responsible: {{ selected.responsible_email ?? "nobody" }} · service {{ selected.next_service_date ?? "not planned" }} · inspection valid to {{ selected.inspection_valid_until ?? "—" }}
      </p>
      <div v-if="canManage && selected.status !== 'retired'" class="construction-actions">
        <div><label for="assign-to">Assign to</label><select id="assign-to" v-model="assignTo"><option value="">Yard</option><option v-for="project in projects" :key="project.id" :value="String(project.id)">{{ project.title }}</option></select></div>
        <button class="edit-button" type="button" :disabled="isSaving || selected.status === 'off_hired'" @click="act('assign', { project_id: assignTo ? Number(assignTo) : null }, 'Assignment saved.')">Move</button>
        <template v-if="selected.ownership === 'hired' && !selected.off_hired_on">
          <div><label for="off-hire">Off-hire on</label><input id="off-hire" v-model="offHireDate" type="date" /></div>
          <button class="edit-button" type="button" :disabled="isSaving" @click="act('off-hire', { off_hire_date: offHireDate }, 'Off-hired.')">Off-hire</button>
        </template>
        <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="act('retire', {}, 'Machine retired.')">Retire</button>
      </div>

      <form v-if="selected.status !== 'retired'" class="finance-inline-form construction-form" @submit.prevent="logUsage">
        <div><label for="u-project">Project</label><select id="u-project" v-model="usageForm.project_id" required @change="loadCostCodes(usageForm.project_id)"><option value="" disabled>Project</option><option v-for="project in projects" :key="project.id" :value="String(project.id)">{{ project.title }}</option></select></div>
        <div><label for="u-code">Cost code</label><select id="u-code" v-model="usageForm.cost_code_id"><option value="">None</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select></div>
        <div><label for="u-date">Day</label><input id="u-date" v-model="usageForm.work_date" type="date" :max="today" required /></div>
        <div><label for="u-hours">Operating hours</label><input id="u-hours" v-model="usageForm.hours" required inputmode="decimal" /></div>
        <div><label for="u-meter">Meter reading</label><input id="u-meter" v-model="usageForm.meter_hours" inputmode="decimal" :placeholder="selected.meter_hours" /></div>
        <div class="construction-wide"><label for="u-note">Note</label><input id="u-note" v-model="usageForm.note" maxlength="255" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Log usage</button>
      </form>
      <ul class="detail-list">
        <li v-for="row in usage" :key="row.id">{{ row.work_date }} · {{ row.project_title }} · {{ row.hours }} h · {{ row.charge }} {{ row.currency }}<span class="muted"> · {{ row.recorded_by }}<template v-if="row.note"> · {{ row.note }}</template></span></li>
        <li v-if="usage.length === 0" class="muted">No usage logged.</li>
      </ul>

      <template v-if="canManage">
        <h3>Running costs</h3>
        <form class="finance-inline-form construction-form" @submit.prevent="recordCost">
          <div><label for="c-kind">Kind</label><select id="c-kind" v-model="costForm.kind"><option v-for="(label, key) in costKindLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="c-date">Date</label><input id="c-date" v-model="costForm.cost_date" type="date" required /></div>
          <div><label for="c-amount">Amount ({{ selected.currency }})</label><input id="c-amount" v-model="costForm.amount" required inputmode="decimal" /></div>
          <div class="construction-wide"><label for="c-description">Description</label><input id="c-description" v-model="costForm.description" required maxlength="255" /></div>
          <div><label for="c-project">Charge to project</label><select id="c-project" v-model="costForm.project_id" @change="loadCostCodes(costForm.project_id)"><option value="">No (equipment overhead)</option><option v-for="project in projects" :key="project.id" :value="String(project.id)">{{ project.title }}</option></select></div>
          <div v-if="costForm.project_id"><label for="c-code">Cost code</label><select id="c-code" v-model="costForm.cost_code_id"><option value="">None</option><option v-for="code in costCodes" :key="code.id" :value="String(code.id)">{{ code.code }} {{ code.name }}</option></select></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Record cost</button>
        </form>
        <ul class="detail-list">
          <li v-for="cost in costs" :key="cost.id">{{ cost.cost_date }} · {{ costKindLabels[cost.kind] }} · {{ cost.amount }} {{ cost.currency }} · {{ cost.description }}<span class="muted"> · {{ cost.project_title ?? "overhead" }}</span></li>
        </ul>
      </template>
    </section>

    <section v-if="canManage" class="construction-section" aria-labelledby="machine-form">
      <h2 id="machine-form">{{ form.id ? "Edit machine" : "Add a machine" }}</h2>
      <form class="finance-inline-form construction-form" @submit.prevent="save">
        <div><label for="f-code">Code</label><input id="f-code" v-model="form.code" required maxlength="32" /></div>
        <div class="construction-wide"><label for="f-name">Name</label><input id="f-name" v-model="form.name" required maxlength="255" /></div>
        <div><label for="f-category">Category</label><input id="f-category" v-model="form.category" required maxlength="80" /></div>
        <div><label for="f-serial">Serial number</label><input id="f-serial" v-model="form.serial_number" maxlength="80" /></div>
        <div><label for="f-ownership">Ownership</label><select id="f-ownership" v-model="form.ownership" :disabled="form.id !== null"><option value="owned">Owned</option><option value="hired">Hired</option></select></div>
        <div><label for="f-currency">Currency</label><select id="f-currency" v-model="form.currency" :disabled="form.id !== null"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
        <div><label for="f-rate">Charge-out rate / h</label><input id="f-rate" v-model="form.charge_rate" required inputmode="decimal" /></div>
        <div><label for="f-meter">Hours meter</label><input id="f-meter" v-model="form.meter_hours" inputmode="decimal" /></div>
        <template v-if="form.ownership === 'hired'">
          <div><label for="f-supplier">Hire company</label><select id="f-supplier" v-model="form.hire_supplier_id" required><option value="" disabled>Supplier</option><option v-for="supplier in suppliers" :key="supplier.id" :value="String(supplier.id)">{{ supplier.name }}</option></select></div>
          <div><label for="f-hire">Hire rate / day</label><input id="f-hire" v-model="form.hire_rate" required inputmode="decimal" /></div>
          <div><label for="f-on">On hire</label><input id="f-on" v-model="form.on_hire_date" type="date" required /></div>
          <div><label for="f-off">Planned off-hire</label><input id="f-off" v-model="form.planned_off_hire_date" type="date" /></div>
        </template>
        <div><label for="f-service">Next service</label><input id="f-service" v-model="form.next_service_date" type="date" /></div>
        <div><label for="f-inspection">Inspection valid until</label><input id="f-inspection" v-model="form.inspection_valid_until" type="date" /></div>
        <div><label for="f-responsible">Responsible (reminders)</label><select id="f-responsible" v-model="form.responsible_id"><option value="">Nobody</option><option v-for="person in people" :key="person.id" :value="String(person.id)">{{ person.email }}</option></select></div>
        <button class="edit-button" type="submit" :disabled="isSaving">{{ form.id ? "Save" : "Add machine" }}</button>
        <button v-if="form.id" class="edit-button" type="button" @click="Object.assign(form, emptyForm())">Cancel</button>
      </form>
    </section>
  </div>
</template>
