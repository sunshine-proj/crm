<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { attendeeList, incidentKindLabels, permitTypeLabels, severityLabels, type ChecklistTemplate, type Incident, type Inspection, type SafetyRecord, type SafetyReport } from "../lib/safety";
import { isAdminToken, rolesFromToken } from "../lib/session";

/** Safety and quality of one project: register, incidents, inspections and the summary report. */
const props = defineProps<{ projectId: number }>();
type Person = { id: number; email: string };
const view = ref<"Register" | "Incidents" | "Inspections" | "Report">("Register");
const records = ref<SafetyRecord[]>([]);
const incidents = ref<Incident[]>([]);
const inspections = ref<Inspection[]>([]);
const templates = ref<ChecklistTemplate[]>([]);
const report = ref<SafetyReport | null>(null);
const people = ref<Person[]>([]);
const canWrite = ref(false);
const isHse = rolesFromToken(localStorage.getItem("crm_token")).includes("ROLE_HSE") || isAdminToken(localStorage.getItem("crm_token"));
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const base = `/safety/projects/${props.projectId}`;
const recordForm = reactive({ kind: "induction" as SafetyRecord["kind"], record_date: today, subject: "", party: "", attendees: "", permit_type: "hot_work", location: "", valid_from: `${today}T07:00`, valid_until: `${today}T17:00` });
const closeNotes = reactive<Record<number, string>>({});
const incidentForm = reactive({ kind: "near_miss", severity: "none", occurred_at: `${today}T09:00`, location: "", description: "" });
const investigation = reactive<Record<number, { root_cause: string; findings: string; action: string; assignee_id: string; due_date: string }>>({});
const actionNotes = reactive<Record<number, string>>({});
const templateForm = reactive({ name: "", discipline: "quality", stage: "", questions: "" });
const inspectionForm = reactive({ template_id: "", location: "", inspection_date: today });
const answers = reactive<Record<number, { result: string; note: string }[]>>({});
const signatures = reactive<Record<number, { signed_by: string; raise_defects: boolean }>>({});

async function run<T>(action: () => Promise<T>, done: string): Promise<T | undefined> {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const result = await action();
    notice.value = done;
    await load();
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
    const [loadedRecords, loadedIncidents, loadedInspections, loadedTemplates, loadedReport] = await Promise.all([
      apiRequest<{ can_write: boolean; items: SafetyRecord[] }>(`${base}/records`),
      apiRequest<{ items: Incident[] }>(`${base}/incidents`),
      apiRequest<{ items: Inspection[] }>(`${base}/inspections`),
      apiRequest<ChecklistTemplate[]>("/safety/templates"),
      apiRequest<SafetyReport>(`${base}/report`),
    ]);
    canWrite.value = loadedRecords.can_write;
    records.value = loadedRecords.items;
    incidents.value = loadedIncidents.items;
    inspections.value = loadedInspections.items;
    templates.value = loadedTemplates;
    report.value = loadedReport;
    if (people.value.length === 0) people.value = await apiRequest<Person[]>("/projects/managers");
    for (const incident of incidents.value) investigation[incident.id] ??= { root_cause: incident.root_cause ?? "", findings: incident.findings ?? "", action: "", assignee_id: "", due_date: today };
    for (const item of inspections.value) {
      answers[item.id] ??= item.answers.map((answer) => ({ result: answer.result ?? "", note: answer.note }));
      signatures[item.id] ??= { signed_by: "", raise_defects: item.discipline === "quality" };
    }
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load safety records.");
  }
}

function saveRecord() {
  const body: Record<string, unknown> = { kind: recordForm.kind, subject: recordForm.subject };
  if (recordForm.kind === "permit") Object.assign(body, { permit_type: recordForm.permit_type, location: recordForm.location, party: recordForm.party, valid_from: recordForm.valid_from, valid_until: recordForm.valid_until });
  else Object.assign(body, { record_date: recordForm.record_date, party: recordForm.party, attendees: recordForm.kind === "toolbox_talk" ? attendeeList(recordForm.attendees) : undefined });
  return run(async () => {
    await apiRequest(`${base}/records`, { method: "POST", body: JSON.stringify(body) });
    Object.assign(recordForm, { subject: "", party: "", attendees: "", location: "" });
  }, "Recorded.");
}

function closePermit(record: SafetyRecord, outcome: "closed" | "cancelled") {
  return run(() => apiRequest(`/safety/records/${record.id}/close`, { method: "POST", body: JSON.stringify({ outcome, note: closeNotes[record.id] ?? "" }) }), `Permit ${outcome}.`);
}

function reportIncident() {
  return run(async () => {
    await apiRequest(`${base}/incidents`, { method: "POST", body: JSON.stringify(incidentForm) });
    Object.assign(incidentForm, { location: "", description: "" });
  }, "Incident reported. Thank you.");
}

function progress(incident: Incident, action: "investigate" | "close" | "add_action") {
  const values = investigation[incident.id];
  const body = action === "investigate" ? { action, root_cause: values.root_cause, findings: values.findings } : action === "add_action" ? { action, description: values.action, assignee_id: Number(values.assignee_id), due_date: values.due_date } : { action };
  return run(() => apiRequest(`/safety/incidents/${incident.id}/actions`, { method: "POST", body: JSON.stringify(body) }), action === "close" ? "Incident closed." : action === "investigate" ? "Investigation saved." : "Corrective action added.");
}

function completeAction(id: number) {
  return run(() => apiRequest(`/safety/corrective-actions/${id}/complete`, { method: "POST", body: JSON.stringify({ note: actionNotes[id] ?? "" }) }), "Action done.");
}

function saveTemplate() {
  return run(async () => {
    await apiRequest("/safety/templates", { method: "POST", body: JSON.stringify({ name: templateForm.name, discipline: templateForm.discipline, stage: templateForm.stage, questions: templateForm.questions.split("\n") }) });
    Object.assign(templateForm, { name: "", stage: "", questions: "" });
  }, "Checklist saved.");
}

function startInspection() {
  return run(() => apiRequest(`${base}/inspections`, { method: "POST", body: JSON.stringify({ template_id: Number(inspectionForm.template_id), location: inspectionForm.location, inspection_date: inspectionForm.inspection_date }) }), "Inspection started.");
}

function saveAnswers(item: Inspection, complete: boolean) {
  const body: Record<string, unknown> = { answers: answers[item.id].map((answer, index) => ({ index, result: answer.result, note: answer.note })).filter((answer) => answer.result !== "") };
  if (complete) Object.assign(body, signatures[item.id]);
  return run(async () => {
    const result = await apiRequest<Inspection & { raised_defects: string[] }>(`/safety/inspections/${item.id}`, { method: "PUT", body: JSON.stringify(body) });
    if (result.raised_defects.length) notice.value = `Raised ${result.raised_defects.join(", ")} on the punch list.`;
  }, complete ? "Inspection completed." : "Answers saved.");
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <nav class="sales-tabs" aria-label="Safety sections"><button v-for="item in ['Register', 'Incidents', 'Inspections', 'Report'] as const" :key="item" type="button" :class="{ active: view === item }" :aria-pressed="view === item" @click="view = item">{{ item }}</button></nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <template v-if="view === 'Register'">
      <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="saveRecord">
        <div><label for="sr-kind">Record</label><select id="sr-kind" v-model="recordForm.kind"><option value="induction">Induction</option><option value="toolbox_talk">Toolbox talk</option><option value="permit">Permit to work</option></select></div>
        <template v-if="recordForm.kind !== 'permit'"><div><label for="sr-date">Date</label><input id="sr-date" v-model="recordForm.record_date" type="date" required /></div></template>
        <div class="construction-wide"><label for="sr-subject">{{ recordForm.kind === "induction" ? "Worker" : recordForm.kind === "toolbox_talk" ? "Topic" : "Work" }}</label><input id="sr-subject" v-model="recordForm.subject" required maxlength="255" /></div>
        <div v-if="recordForm.kind !== 'toolbox_talk'"><label for="sr-party">{{ recordForm.kind === "induction" ? "Company" : "Issued to" }}</label><input id="sr-party" v-model="recordForm.party" maxlength="180" :required="recordForm.kind === 'permit'" /></div>
        <div v-if="recordForm.kind === 'toolbox_talk'" class="construction-wide"><label for="sr-attendees">Attendees (one per line)</label><textarea id="sr-attendees" v-model="recordForm.attendees" rows="3" /></div>
        <template v-if="recordForm.kind === 'permit'">
          <div><label for="sr-type">Permit type</label><select id="sr-type" v-model="recordForm.permit_type"><option v-for="(label, key) in permitTypeLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="sr-location">Location</label><input id="sr-location" v-model="recordForm.location" required maxlength="180" /></div>
          <div><label for="sr-from">Valid from</label><input id="sr-from" v-model="recordForm.valid_from" type="datetime-local" required /></div>
          <div><label for="sr-until">Valid until</label><input id="sr-until" v-model="recordForm.valid_until" type="datetime-local" required /></div>
        </template>
        <button class="edit-button" type="submit" :disabled="isSaving">Record</button>
      </form>
      <article v-for="record in records" :key="record.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ record.kind.replace("_", " ") }} · {{ record.record_date }} · {{ record.recorded_by }}<template v-if="record.permit_type"> · {{ permitTypeLabels[record.permit_type] }}, {{ record.valid_from?.replace("T", " ") }} – {{ record.valid_until?.replace("T", " ") }}</template></p>
          <h4>{{ record.subject }} <span v-if="record.kind === 'permit'" class="status-pill">{{ record.live ? "live" : record.status }}</span></h4>
          <p class="muted"><template v-if="record.party">{{ record.party }}</template><template v-if="record.location"> · {{ record.location }}</template><template v-if="record.attendees.length"> · {{ record.attendees.join(", ") }}</template><template v-if="record.closing_note"> · {{ record.closing_note }}</template></p>
          <div v-if="canWrite && record.kind === 'permit' && record.status === 'issued'" class="construction-decision"><label :for="`close-${record.id}`">Closing note</label><input :id="`close-${record.id}`" v-model="closeNotes[record.id]" maxlength="500" placeholder="Area left safe, fire watch done" /></div>
        </div>
        <div v-if="canWrite && record.kind === 'permit' && record.status === 'issued'" class="construction-actions">
          <button class="edit-button" type="button" :disabled="isSaving" @click="closePermit(record, 'closed')">Close</button>
          <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="closePermit(record, 'cancelled')">Cancel</button>
        </div>
      </article>
      <p v-if="records.length === 0" class="muted">No inductions, talks or permits yet.</p>
    </template>

    <template v-else-if="view === 'Incidents'">
      <form class="finance-inline-form construction-form" @submit.prevent="reportIncident">
        <div><label for="in-kind">What happened</label><select id="in-kind" v-model="incidentForm.kind" @change="incidentForm.kind === 'near_miss' && (incidentForm.severity = 'none')"><option v-for="(label, key) in incidentKindLabels" :key="key" :value="key">{{ label }}</option></select></div>
        <div><label for="in-severity">Injury</label><select id="in-severity" v-model="incidentForm.severity" :disabled="incidentForm.kind === 'near_miss'"><option v-for="(label, key) in severityLabels" :key="key" :value="key">{{ label }}</option></select></div>
        <div><label for="in-when">When</label><input id="in-when" v-model="incidentForm.occurred_at" type="datetime-local" required /></div>
        <div><label for="in-where">Where</label><input id="in-where" v-model="incidentForm.location" required maxlength="180" /></div>
        <div class="construction-wide"><label for="in-what">Description</label><textarea id="in-what" v-model="incidentForm.description" required rows="2" maxlength="10000" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Report</button>
      </form>
      <article v-for="incident in incidents" :key="incident.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ incident.reference }} · {{ incidentKindLabels[incident.kind] }} · {{ severityLabels[incident.severity] }} · {{ incident.occurred_at.replace("T", " ") }} · {{ incident.location }} · {{ incident.reported_by }}</p>
          <h4>{{ incident.description }} <span class="status-pill">{{ incident.status }}</span></h4>
          <p v-if="incident.root_cause"><strong>Root cause:</strong> {{ incident.root_cause }}<template v-if="incident.findings"> · {{ incident.findings }}</template></p>
          <ul class="detail-list">
            <li v-for="action in incident.actions" :key="action.id" :class="{ 'time-over-text': action.overdue }">{{ action.description }} · {{ action.assignee_email }} · due {{ action.due_date }} · {{ action.status }}<template v-if="action.done_note"> · {{ action.done_note }}</template>
              <span v-if="action.status === 'open'" class="construction-cell-form"><label class="sr-only" :for="`an-${action.id}`">Done note</label><input :id="`an-${action.id}`" v-model="actionNotes[action.id]" placeholder="What was done" /><button class="edit-button" type="button" :disabled="isSaving" @click="completeAction(action.id)">Done</button></span>
            </li>
          </ul>
          <div v-if="canWrite && incident.status !== 'closed'" class="construction-decision">
            <label :for="`rc-${incident.id}`">Root cause</label><input :id="`rc-${incident.id}`" v-model="investigation[incident.id].root_cause" maxlength="5000" />
            <label :for="`fi-${incident.id}`">Findings</label><input :id="`fi-${incident.id}`" v-model="investigation[incident.id].findings" maxlength="10000" />
            <label :for="`ac-${incident.id}`">New corrective action</label><input :id="`ac-${incident.id}`" v-model="investigation[incident.id].action" maxlength="500" />
            <label :for="`as-${incident.id}`">Assigned to</label><select :id="`as-${incident.id}`" v-model="investigation[incident.id].assignee_id"><option value="">Person</option><option v-for="person in people" :key="person.id" :value="String(person.id)">{{ person.email }}</option></select>
            <label :for="`du-${incident.id}`">Due</label><input :id="`du-${incident.id}`" v-model="investigation[incident.id].due_date" type="date" />
          </div>
        </div>
        <div v-if="canWrite && incident.status !== 'closed'" class="construction-actions">
          <button class="edit-button" type="button" :disabled="isSaving" @click="progress(incident, 'investigate')">Save investigation</button>
          <button class="edit-button" type="button" :disabled="isSaving || !investigation[incident.id].action || !investigation[incident.id].assignee_id" @click="progress(incident, 'add_action')">Add action</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="progress(incident, 'close')">Close</button>
        </div>
      </article>
      <p v-if="incidents.length === 0" class="muted">No incidents reported.</p>
    </template>

    <template v-else-if="view === 'Inspections'">
      <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="startInspection">
        <div><label for="ins-template">Checklist</label><select id="ins-template" v-model="inspectionForm.template_id" required><option value="" disabled>Checklist</option><option v-for="template in templates" :key="template.id" :value="String(template.id)">{{ template.discipline }} · {{ template.name }} ({{ template.stage }})</option></select></div>
        <div><label for="ins-location">Location or stage</label><input id="ins-location" v-model="inspectionForm.location" required maxlength="180" /></div>
        <div><label for="ins-date">Date</label><input id="ins-date" v-model="inspectionForm.inspection_date" type="date" required /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Start inspection</button>
      </form>
      <article v-for="item in inspections" :key="item.id" class="construction-record construction-estimate-section">
        <p class="card-kicker">{{ item.discipline }} · {{ item.inspection_date }} · {{ item.location }} · {{ item.inspector }}<template v-if="item.signed_by"> · signed by {{ item.signed_by }}</template></p>
        <h4>{{ item.title }} <span class="status-pill">{{ item.status }}</span> <span v-if="item.failed" class="time-over-text">{{ item.failed }} failed</span></h4>
        <div v-for="(answer, index) in item.answers" :key="index" class="construction-allocation-row">
          <span>{{ answer.question }}</span>
          <span v-if="item.status === 'completed'">{{ answer.result }}<template v-if="answer.note"> · {{ answer.note }}</template></span>
          <span v-else-if="canWrite" class="construction-cell-form">
            <label class="sr-only" :for="`r-${item.id}-${index}`">Result</label><select :id="`r-${item.id}-${index}`" v-model="answers[item.id][index].result"><option value="">—</option><option value="pass">Pass</option><option value="fail">Fail</option><option value="na">N/A</option></select>
            <label class="sr-only" :for="`n-${item.id}-${index}`">Note</label><input :id="`n-${item.id}-${index}`" v-model="answers[item.id][index].note" placeholder="Note" />
          </span>
        </div>
        <div v-if="canWrite && item.status === 'draft'" class="construction-actions">
          <button class="edit-button" type="button" :disabled="isSaving" @click="saveAnswers(item, false)">Save answers</button>
          <div><label :for="`sig-${item.id}`">Signed by</label><input :id="`sig-${item.id}`" v-model="signatures[item.id].signed_by" maxlength="180" /></div>
          <label class="construction-check"><input v-model="signatures[item.id].raise_defects" type="checkbox" /> Raise failed checks as punch items</label>
          <button class="edit-button" type="button" :disabled="isSaving || !signatures[item.id].signed_by" @click="saveAnswers(item, true)">Complete</button>
        </div>
      </article>
      <p v-if="inspections.length === 0" class="muted">No inspections yet.</p>
      <form v-if="isHse" class="construction-stack" @submit.prevent="saveTemplate">
        <h3>New checklist</h3>
        <div class="finance-inline-form construction-form">
          <div><label for="t-name">Name</label><input id="t-name" v-model="templateForm.name" required maxlength="180" /></div>
          <div><label for="t-discipline">Discipline</label><select id="t-discipline" v-model="templateForm.discipline"><option value="quality">Quality</option><option value="safety">Safety</option></select></div>
          <div><label for="t-stage">Work stage</label><input id="t-stage" v-model="templateForm.stage" required maxlength="120" /></div>
          <div class="construction-wide"><label for="t-questions">Questions (one per line)</label><textarea id="t-questions" v-model="templateForm.questions" rows="4" required /></div>
        </div>
        <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving">Save checklist</button></div>
      </form>
    </template>

    <template v-else-if="report">
      <div class="metric-list construction-metrics">
        <div><span>Incidents (open)</span><strong>{{ report.incidents.total }} ({{ report.incidents.open }})</strong></div>
        <div><span>Near misses</span><strong>{{ report.incidents.by_kind.near_miss ?? 0 }}</strong></div>
        <div><span>Lost-time injuries</span><strong>{{ report.incidents.by_severity.lost_time ?? 0 }}</strong></div>
        <div><span>Open actions (overdue)</span><strong :class="{ 'time-over-text': report.corrective_actions.overdue }">{{ report.corrective_actions.open }} ({{ report.corrective_actions.overdue }})</strong></div>
        <div><span>Inspections · failed checks</span><strong>{{ report.inspections.completed }} · {{ report.inspections.failed_checks }}</strong></div>
        <div><span>Inductions · talks · live permits</span><strong>{{ report.inductions }} · {{ report.toolbox_talks }} · {{ report.live_permits }}</strong></div>
      </div>
      <h3>Open defects by responsible party</h3>
      <ul class="detail-list"><li v-for="row in report.open_defects_by_responsible" :key="row.responsible">{{ row.responsible }}: {{ row.open }} open<span v-if="row.overdue" class="time-over-text"> · {{ row.overdue }} overdue</span></li><li v-if="report.open_defects_by_responsible.length === 0" class="muted">No open defects.</li></ul>
    </template>
  </div>
</template>
