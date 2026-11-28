<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { diarySections, workforcePayload, type DiaryEntry, type DiaryList, type SubcontractClaim } from "../lib/construction";
import { hasModule } from "../lib/modules";
import SitePhotos from "./SitePhotos.vue";

const props = defineProps<{ projectId: number }>();

type SectionKey = (typeof diarySections)[number]["key"];
const diary = ref<DiaryList | null>(null);
const claims = ref<SubcontractClaim[]>([]);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const editingId = ref<number | null>(null);
const today = new Date().toISOString().slice(0, 10);
const emptyForm = () => ({ entry_date: today, weather: "", workforce: [{ trade: "", company: "", headcount: "" }], equipment: "", deliveries: "", work_done: "", delays: "", visitors: "" });
const form = reactive(emptyForm());
const verifications = reactive<Record<number, { amount: string; comment: string }>>({});
const todayRecorded = computed(() => diary.value?.entries.some((entry) => entry.entry_date === form.entry_date && entry.id !== editingId.value) ?? false);

async function load() {
  try {
    diary.value = await apiRequest<DiaryList>(`/construction/projects/${props.projectId}/site-diary`);
    if (hasModule("subcontracting")) {
      claims.value = (await apiRequest<SubcontractClaim[]>("/subcontracts/claims/verification-queue")).filter((claim) => claim.project_id === props.projectId);
      for (const claim of claims.value) verifications[claim.id] ??= { amount: "", comment: "" };
    }
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the site diary.");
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
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

function edit(entry: DiaryEntry) {
  editingId.value = entry.id;
  Object.assign(form, {
    entry_date: entry.entry_date, weather: entry.weather, equipment: entry.equipment, deliveries: entry.deliveries, work_done: entry.work_done, delays: entry.delays, visitors: entry.visitors,
    workforce: entry.workforce.length ? entry.workforce.map((row) => ({ trade: row.trade, company: row.company, headcount: String(row.headcount) })) : [{ trade: "", company: "", headcount: "" }],
  });
}

function reset() {
  editingId.value = null;
  Object.assign(form, emptyForm());
}

function save() {
  const workforce = workforcePayload(form.workforce);
  if (typeof workforce === "string") {
    errorMessage.value = workforce;
    return;
  }
  const body = { ...form, workforce };
  const id = editingId.value;
  return run(async () => {
    await apiRequest(id ? `/construction/site-diary/${id}` : `/construction/projects/${props.projectId}/site-diary`, { method: id ? "PUT" : "POST", body: JSON.stringify(body) });
    reset();
  }, id ? "Diary entry updated." : "Diary entry recorded.");
}

function signOff(entry: DiaryEntry) {
  return run(() => apiRequest(`/construction/site-diary/${entry.id}/sign-off`, { method: "POST", body: "{}" }), `Diary for ${entry.entry_date} signed off; it can no longer change.`);
}

function verify(claim: SubcontractClaim, action: "verify" | "reject") {
  const decision = verifications[claim.id];
  const body = action === "verify" ? { amount: decision.amount.trim() || null, comment: decision.comment.trim() || null } : { comment: decision.comment.trim() || null };
  return run(() => apiRequest(`/subcontracts/claims/${claim.id}/${action}`, { method: "POST", body: JSON.stringify(body) }), action === "verify" ? "Claim verified; a quantity surveyor approves it next." : "Claim rejected.");
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section v-if="claims.length" class="construction-section" aria-labelledby="verify-heading">
      <h3 id="verify-heading">Subcontractor claims to check</h3>
      <article v-for="claim in claims" :key="claim.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ claim.subcontract_reference }} · {{ claim.supplier_name }} · to {{ claim.period_end }}</p>
          <h4>{{ claim.claimed_to_date }} {{ claim.currency }} claimed to date</h4>
          <p>This period {{ claim.claimed_this_period }} · approved before {{ claim.previous_approved }}</p>
          <div class="construction-decision">
            <label :for="`verify-${claim.id}`">Work done to date (default: as claimed)</label><input :id="`verify-${claim.id}`" v-model="verifications[claim.id].amount" inputmode="decimal" :placeholder="claim.claimed_to_date" />
            <label :for="`verify-note-${claim.id}`">Note (required to reject)</label><input :id="`verify-note-${claim.id}`" v-model="verifications[claim.id].comment" maxlength="500" />
          </div>
        </div>
        <div class="construction-actions">
          <button class="edit-button" type="button" :disabled="isSaving" @click="verify(claim, 'verify')">Verify</button>
          <button class="edit-button danger-button" type="button" :disabled="isSaving" @click="verify(claim, 'reject')">Reject</button>
        </div>
      </article>
    </section>

    <section v-if="diary?.can_write" class="construction-section" aria-labelledby="diary-form">
      <h3 id="diary-form">{{ editingId ? "Edit diary entry" : "Record the day" }}</h3>
      <form class="construction-stack" @submit.prevent="save">
        <div class="finance-inline-form construction-form">
          <div><label for="diary-date">Date</label><input id="diary-date" v-model="form.entry_date" type="date" :max="today" required :disabled="editingId !== null" /></div>
          <div class="construction-wide"><label for="diary-weather">Weather</label><input id="diary-weather" v-model="form.weather" maxlength="120" placeholder="Dry, 8°C, wind 20 km/h" /></div>
        </div>
        <p v-if="todayRecorded" class="muted">This day already has an entry; edit it below instead.</p>
        <fieldset class="dms-fieldset">
          <legend>Workforce on site</legend>
          <div v-for="(row, index) in form.workforce" :key="index" class="construction-line">
            <label class="sr-only" :for="`trade-${index}`">Trade</label><input :id="`trade-${index}`" v-model="row.trade" maxlength="80" placeholder="Trade" />
            <label class="sr-only" :for="`company-${index}`">Company</label><input :id="`company-${index}`" v-model="row.company" maxlength="120" placeholder="Company (optional)" />
            <label class="sr-only" :for="`headcount-${index}`">Headcount</label><input :id="`headcount-${index}`" v-model="row.headcount" class="construction-percent" inputmode="numeric" placeholder="People" />
            <button class="edit-button danger-button" type="button" @click="form.workforce.splice(index, 1)">Remove</button>
          </div>
          <button class="edit-button" type="button" @click="form.workforce.push({ trade: '', company: '', headcount: '' })">Add trade</button>
        </fieldset>
        <div class="construction-diary-fields">
          <div v-for="section in diarySections" :key="section.key"><label :for="`diary-${section.key}`">{{ section.label }}</label><textarea :id="`diary-${section.key}`" v-model="form[section.key as SectionKey]" rows="2" maxlength="5000" /></div>
        </div>
        <div class="construction-actions">
          <button class="edit-button" type="submit" :disabled="isSaving || todayRecorded">{{ editingId ? "Save entry" : "Record entry" }}</button>
          <button v-if="editingId" class="edit-button" type="button" @click="reset">Cancel</button>
        </div>
      </form>
    </section>
    <p v-else-if="diary" class="muted">Site managers and the project manager keep this diary; you can read it.</p>

    <section class="construction-section" aria-labelledby="diary-list">
      <h3 id="diary-list">Site diary</h3>
      <p v-if="diary && diary.entries.length === 0" class="muted">No days recorded yet.</p>
      <article v-for="entry in diary?.entries ?? []" :key="entry.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ entry.entry_date }} · {{ entry.author_email }} · {{ entry.headcount }} on site<template v-if="entry.weather"> · {{ entry.weather }}</template></p>
          <h4>{{ entry.work_done || "No work recorded" }} <span v-if="entry.signed_off_at" class="status-pill">signed off by {{ entry.signed_off_by }}</span></h4>
          <p v-if="entry.workforce.length" class="muted">{{ entry.workforce.map((row) => `${row.trade}${row.company ? ` (${row.company})` : ""}: ${row.headcount}`).join(" · ") }}</p>
          <SitePhotos v-if="hasModule('drawings')" :project-id="projectId" subject-type="diary" :subject-id="entry.id" :can-add="diary?.can_write ?? false" />
          <dl class="construction-diary-detail">
            <template v-for="section in diarySections.filter((item) => item.key !== 'work_done' && entry[item.key])" :key="section.key"><dt>{{ section.label }}</dt><dd class="dms-prewrap">{{ entry[section.key] }}</dd></template>
          </dl>
        </div>
        <div v-if="entry.can_edit" class="construction-actions">
          <button class="edit-button" type="button" :disabled="isSaving" @click="edit(entry)">Edit</button>
          <button class="edit-button" type="button" :disabled="isSaving" @click="signOff(entry)">Sign off</button>
        </div>
      </article>
    </section>
  </div>
</template>
