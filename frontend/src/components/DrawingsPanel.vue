<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, apiUpload, downloadFile, errorText, previewFile } from "../lib/api";
import { disciplines, fileSize, outcomesFor, revisionStatusLabels, type AuthorityApproval, type Drawing, type Submittal, type Transmittal } from "../lib/drawings";

/** Drawing register, transmittals, authority approvals, submittals and the handover package of one project. */
const props = defineProps<{ projectId: number }>();
const view = ref<"Drawings" | "Transmittals" | "Authorities" | "Submittals">("Drawings");
const drawings = ref<Drawing[]>([]);
const transmittals = ref<Transmittal[]>([]);
const approvals = ref<AuthorityApproval[]>([]);
const submittals = ref<Submittal[]>([]);
const canWrite = ref(false);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const today = new Date().toISOString().slice(0, 10);
const base = `/construction/projects/${props.projectId}`;
const drawingForm = reactive({ number: "", title: "", discipline: "architectural" });
const revisionForm = reactive<Record<number, { revision: string; status: string; issued_on: string; note: string; file: File | null }>>({});
const transmittalForm = reactive({ recipient: "", purpose: "for_construction", sent_on: today, revision_ids: [] as number[] });
const acks = reactive<Record<number, { on: string; by: string }>>({});
const approvalForm = reactive({ kind: "building_permit" as AuthorityApproval["kind"], title: "", authority: "", reference: "", due_date: today });
const outcomes = reactive<Record<number, { outcome: string; on: string; note: string }>>({});
const submittalForm = reactive({ title: "", kind: "shop_drawing", due_date: today });
const reviews = reactive<Record<number, { status: string; comment: string; due_date: string }>>({});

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
    const [loadedDrawings, loadedTransmittals, loadedApprovals, loadedSubmittals] = await Promise.all([
      apiRequest<{ can_write: boolean; items: Drawing[] }>(`${base}/drawings?all_revisions=1`),
      apiRequest<Transmittal[]>(`${base}/transmittals`),
      apiRequest<AuthorityApproval[]>(`${base}/authority-approvals`),
      apiRequest<Submittal[]>(`${base}/submittals`),
    ]);
    canWrite.value = loadedDrawings.can_write;
    drawings.value = loadedDrawings.items;
    transmittals.value = loadedTransmittals;
    approvals.value = loadedApprovals;
    submittals.value = loadedSubmittals;
    for (const drawing of drawings.value) revisionForm[drawing.id] ??= { revision: "", status: "for_construction", issued_on: today, note: "", file: null };
    for (const item of transmittals.value) acks[item.id] ??= { on: today, by: "" };
    for (const item of approvals.value) outcomes[item.id] ??= { outcome: outcomesFor(item.kind)[0], on: today, note: "" };
    for (const item of submittals.value) reviews[item.id] ??= { status: "approved", comment: "", due_date: today };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load drawings.");
  }
}

function pick(event: Event): File | null {
  return (event.target as HTMLInputElement).files?.[0] ?? null;
}

function addDrawing() {
  return run(async () => {
    await apiRequest(`${base}/drawings`, { method: "POST", body: JSON.stringify(drawingForm) });
    Object.assign(drawingForm, { number: "", title: "" });
  }, "Drawing added to the register.");
}

function addRevision(drawing: Drawing) {
  const values = revisionForm[drawing.id];
  if (!values.file) {
    errorMessage.value = "Choose the drawing file (PDF, JPEG or PNG).";
    return;
  }
  const form = new FormData();
  form.append("file", values.file);
  for (const key of ["revision", "status", "issued_on", "note"] as const) form.append(key, values[key]);
  return run(() => apiUpload(`/construction/drawings/${drawing.id}/revisions`, form), `Revision ${values.revision} of ${drawing.number} is now current.`);
}

function open(path: string) {
  previewFile(path).catch((error: unknown) => (errorMessage.value = errorText(error, "Unable to open the file.")));
}

function sendTransmittal() {
  return run(async () => {
    await apiRequest(`${base}/transmittals`, { method: "POST", body: JSON.stringify(transmittalForm) });
    Object.assign(transmittalForm, { recipient: "", revision_ids: [] });
  }, "Transmittal recorded.");
}

function acknowledge(item: Transmittal) {
  return run(() => apiRequest(`/construction/transmittals/${item.id}/acknowledge`, { method: "POST", body: JSON.stringify({ acknowledged_on: acks[item.id].on, acknowledged_by: acks[item.id].by }) }), `${item.reference} acknowledged.`);
}

function recordApproval() {
  return run(async () => {
    await apiRequest(`${base}/authority-approvals`, { method: "POST", body: JSON.stringify({ ...approvalForm, reference: approvalForm.reference || null }) });
    Object.assign(approvalForm, { title: "", authority: "", reference: "" });
  }, "Recorded; you will be reminded before the due date.");
}

function decide(item: AuthorityApproval) {
  const values = outcomes[item.id];
  return run(() => apiRequest(`/construction/authority-approvals/${item.id}/decision`, { method: "POST", body: JSON.stringify({ outcome: values.outcome, decided_on: values.on, note: values.note }) }), "Outcome recorded.");
}

function addSubmittal() {
  return run(async () => {
    await apiRequest(`${base}/submittals`, { method: "POST", body: JSON.stringify(submittalForm) });
    submittalForm.title = "";
  }, "Submittal recorded.");
}

function attach(item: Submittal, event: Event) {
  const file = pick(event);
  if (!file) return;
  const form = new FormData();
  form.append("file", file);
  return run(() => apiUpload(`/construction/submittals/${item.id}/file`, form), "File attached.");
}

function review(item: Submittal, action: "review" | "resubmit") {
  const values = reviews[item.id];
  const body = action === "review" ? { action, status: values.status, comment: values.comment } : { action, due_date: values.due_date };
  return run(() => apiRequest(`/construction/submittals/${item.id}/actions`, { method: "POST", body: JSON.stringify(body) }), action === "review" ? "Review recorded." : "Resubmitted as a new revision.");
}

function handover() {
  downloadFile(`${base}/handover-package`, `handover-${props.projectId}.zip`, "Unable to build the handover package.").catch((error: unknown) => (errorMessage.value = errorText(error, "Unable to build the handover package.")));
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <div class="construction-actions">
      <nav class="sales-tabs" aria-label="Drawing sections"><button v-for="item in ['Drawings', 'Transmittals', 'Authorities', 'Submittals'] as const" :key="item" type="button" :class="{ active: view === item }" :aria-pressed="view === item" @click="view = item">{{ item }}</button></nav>
      <button class="edit-button" type="button" @click="handover">Handover package (ZIP)</button>
    </div>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <template v-if="view === 'Drawings'">
      <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="addDrawing">
        <div><label for="d-number">Drawing number</label><input id="d-number" v-model="drawingForm.number" required maxlength="40" /></div>
        <div class="construction-wide"><label for="d-title">Title</label><input id="d-title" v-model="drawingForm.title" required maxlength="255" /></div>
        <div><label for="d-discipline">Discipline</label><select id="d-discipline" v-model="drawingForm.discipline"><option v-for="discipline in disciplines" :key="discipline" :value="discipline">{{ discipline }}</option></select></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Add drawing</button>
      </form>
      <article v-for="drawing in drawings" :key="drawing.id" class="construction-record construction-estimate-section">
        <p class="card-kicker">{{ drawing.discipline }}</p>
        <h4>{{ drawing.number }} {{ drawing.title }} <span v-if="drawing.current" class="status-pill">rev {{ drawing.current.revision }} · {{ revisionStatusLabels[drawing.current.status] }}</span><span v-else class="muted"> · no revision yet</span></h4>
        <p v-if="drawing.current"><button class="construction-link" type="button" @click="open(drawing.current.file.download_path)">Open current revision</button> <span class="muted">{{ drawing.current.file.original_name }} · {{ fileSize(drawing.current.file.size_bytes) }} · issued {{ drawing.current.issued_on }}</span></p>
        <details v-if="drawing.revisions.length > 1"><summary>Earlier revisions (superseded)</summary>
          <ul class="detail-list"><li v-for="revision in drawing.revisions.filter((item) => !item.current)" :key="revision.id"><button class="construction-link" type="button" @click="open(revision.file.download_path)">rev {{ revision.revision }}</button> · {{ revisionStatusLabels[revision.status] }} · {{ revision.issued_on }}<template v-if="revision.note"> · {{ revision.note }}</template></li></ul>
        </details>
        <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="addRevision(drawing)">
          <div><label :for="`rev-${drawing.id}`">New revision</label><input :id="`rev-${drawing.id}`" v-model="revisionForm[drawing.id].revision" required maxlength="8" /></div>
          <div><label :for="`rs-${drawing.id}`">Status</label><select :id="`rs-${drawing.id}`" v-model="revisionForm[drawing.id].status"><option v-for="(label, key) in revisionStatusLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label :for="`ri-${drawing.id}`">Issued on</label><input :id="`ri-${drawing.id}`" v-model="revisionForm[drawing.id].issued_on" type="date" required /></div>
          <div><label :for="`rf-${drawing.id}`">File</label><input :id="`rf-${drawing.id}`" type="file" accept="application/pdf,image/png,image/jpeg" required @change="revisionForm[drawing.id].file = pick($event)" /></div>
          <div class="construction-wide"><label :for="`rn-${drawing.id}`">Note</label><input :id="`rn-${drawing.id}`" v-model="revisionForm[drawing.id].note" maxlength="500" /></div>
          <button class="edit-button" type="submit" :disabled="isSaving">Issue revision</button>
        </form>
      </article>
      <p v-if="drawings.length === 0" class="muted">No drawings registered.</p>
    </template>

    <template v-else-if="view === 'Transmittals'">
      <form v-if="canWrite" class="construction-stack" @submit.prevent="sendTransmittal">
        <div class="finance-inline-form construction-form">
          <div><label for="t-to">Recipient</label><input id="t-to" v-model="transmittalForm.recipient" required maxlength="180" /></div>
          <div><label for="t-purpose">Purpose</label><select id="t-purpose" v-model="transmittalForm.purpose"><option value="for_information">For information</option><option value="for_approval">For approval</option><option value="for_construction">For construction</option><option value="as_built">As built</option></select></div>
          <div><label for="t-sent">Sent on</label><input id="t-sent" v-model="transmittalForm.sent_on" type="date" required /></div>
        </div>
        <fieldset class="dms-fieldset"><legend>Current revisions to send</legend>
          <label v-for="drawing in drawings.filter((item) => item.current)" :key="drawing.id" class="construction-check"><input v-model="transmittalForm.revision_ids" type="checkbox" :value="drawing.current?.id" /> {{ drawing.number }} rev {{ drawing.current?.revision }}</label>
        </fieldset>
        <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving || transmittalForm.revision_ids.length === 0">Record transmittal</button></div>
      </form>
      <article v-for="item in transmittals" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ item.reference }} · {{ item.sent_on }} · {{ item.purpose.replaceAll("_", " ") }}</p>
          <h4>To {{ item.recipient }} <span class="status-pill">{{ item.acknowledged_on ? `acknowledged ${item.acknowledged_on}` : "awaiting acknowledgement" }}</span></h4>
          <p class="muted">{{ item.revisions.map((row) => `${row.drawing_number} rev ${row.revision}`).join(", ") }}<template v-if="item.acknowledged_by"> · by {{ item.acknowledged_by }}</template></p>
          <div v-if="canWrite && !item.acknowledged_on" class="construction-decision"><label :for="`ab-${item.id}`">Acknowledged by</label><input :id="`ab-${item.id}`" v-model="acks[item.id].by" maxlength="180" /><label :for="`ao-${item.id}`">On</label><input :id="`ao-${item.id}`" v-model="acks[item.id].on" type="date" /></div>
        </div>
        <div v-if="canWrite && !item.acknowledged_on" class="construction-actions"><button class="edit-button" type="button" :disabled="isSaving || !acks[item.id].by" @click="acknowledge(item)">Record acknowledgement</button></div>
      </article>
      <p v-if="transmittals.length === 0" class="muted">No transmittals.</p>
    </template>

    <template v-else-if="view === 'Authorities'">
      <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="recordApproval">
        <div><label for="a-kind">Kind</label><select id="a-kind" v-model="approvalForm.kind"><option value="building_permit">Building permit</option><option value="inspection">Authority inspection</option><option value="other">Other approval</option></select></div>
        <div class="construction-wide"><label for="a-title">What</label><input id="a-title" v-model="approvalForm.title" required maxlength="255" /></div>
        <div><label for="a-authority">Authority</label><input id="a-authority" v-model="approvalForm.authority" required maxlength="180" /></div>
        <div><label for="a-ref">Reference</label><input id="a-ref" v-model="approvalForm.reference" maxlength="80" /></div>
        <div><label for="a-due">Decision or inspection due</label><input id="a-due" v-model="approvalForm.due_date" type="date" required /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Record</button>
      </form>
      <article v-for="item in approvals" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ item.kind.replace("_", " ") }} · {{ item.authority }}<template v-if="item.reference"> · {{ item.reference }}</template> · due {{ item.due_date }}</p>
          <h4>{{ item.title }} <span class="status-pill">{{ item.status }}</span> <span v-if="item.overdue" class="time-over-text">overdue</span></h4>
          <p v-if="item.note" class="muted">{{ item.decided_on }} · {{ item.note }}</p>
          <div v-if="canWrite && item.status === 'pending'" class="construction-decision">
            <label :for="`o-${item.id}`">Outcome</label><select :id="`o-${item.id}`" v-model="outcomes[item.id].outcome"><option v-for="outcome in outcomesFor(item.kind)" :key="outcome" :value="outcome">{{ outcome }}</option></select>
            <label :for="`oo-${item.id}`">On</label><input :id="`oo-${item.id}`" v-model="outcomes[item.id].on" type="date" />
            <label :for="`on-${item.id}`">Note (required when refused or failed)</label><input :id="`on-${item.id}`" v-model="outcomes[item.id].note" maxlength="1000" />
          </div>
        </div>
        <div v-if="canWrite && item.status === 'pending'" class="construction-actions"><button class="edit-button" type="button" :disabled="isSaving" @click="decide(item)">Record outcome</button></div>
      </article>
      <p v-if="approvals.length === 0" class="muted">No permits or authority inspections recorded.</p>
    </template>

    <template v-else>
      <form v-if="canWrite" class="finance-inline-form construction-form" @submit.prevent="addSubmittal">
        <div class="construction-wide"><label for="s-title">Title</label><input id="s-title" v-model="submittalForm.title" required maxlength="255" /></div>
        <div><label for="s-kind">Kind</label><select id="s-kind" v-model="submittalForm.kind"><option value="shop_drawing">Shop drawing</option><option value="material_sample">Material sample</option><option value="product_data">Product data</option><option value="method_statement">Method statement</option></select></div>
        <div><label for="s-due">Review due</label><input id="s-due" v-model="submittalForm.due_date" type="date" required /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Record submittal</button>
      </form>
      <article v-for="item in submittals" :key="item.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ item.reference }} rev {{ item.revision }} · {{ item.kind.replace("_", " ") }} · review due {{ item.due_date }}</p>
          <h4>{{ item.title }} <span class="status-pill">{{ item.status.replaceAll("_", " ") }}</span> <span v-if="item.overdue" class="time-over-text">overdue</span></h4>
          <p v-if="item.file"><button class="construction-link" type="button" @click="open(item.file.download_path)">{{ item.file.original_name }}</button></p>
          <p v-if="item.review_comment" class="muted">{{ item.review_comment }}</p>
          <ul v-if="item.history.length" class="detail-list"><li v-for="entry in item.history" :key="entry.revision + entry.status">rev {{ entry.revision }}: {{ entry.status.replaceAll("_", " ") }} by {{ entry.reviewed_by }}<template v-if="entry.comment"> · {{ entry.comment }}</template></li></ul>
          <div v-if="canWrite && item.status === 'submitted'" class="construction-decision">
            <label :for="`sf-${item.id}`">Attach file</label><input :id="`sf-${item.id}`" type="file" @change="attach(item, $event)" />
            <label :for="`sr-${item.id}`">Review</label><select :id="`sr-${item.id}`" v-model="reviews[item.id].status"><option value="approved">Approved</option><option value="approved_as_noted">Approved as noted</option><option value="revise_resubmit">Revise and resubmit</option><option value="rejected">Rejected</option></select>
            <label :for="`sc-${item.id}`">Comments (required unless approved)</label><input :id="`sc-${item.id}`" v-model="reviews[item.id].comment" maxlength="2000" />
          </div>
          <div v-if="canWrite && item.status === 'revise_resubmit'" class="construction-decision"><label :for="`sd-${item.id}`">New review due</label><input :id="`sd-${item.id}`" v-model="reviews[item.id].due_date" type="date" /></div>
        </div>
        <div v-if="canWrite" class="construction-actions">
          <button v-if="item.status === 'submitted'" class="edit-button" type="button" :disabled="isSaving" @click="review(item, 'review')">Record review</button>
          <button v-if="item.status === 'revise_resubmit'" class="edit-button" type="button" :disabled="isSaving" @click="review(item, 'resubmit')">Resubmit</button>
        </div>
      </article>
      <p v-if="submittals.length === 0" class="muted">No submittals.</p>
    </template>
  </div>
</template>
