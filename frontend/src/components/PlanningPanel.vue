<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { hasModule } from "../lib/modules";
import { bar, mondayOf, type Delay, type LookAhead, type ResourceWeek, type Schedule, type VarianceRow } from "../lib/schedule";
import { isQuantitySurveyorToken } from "../lib/session";

/** Planning of one project: Gantt with critical path, baselines, look-ahead, resources across projects and delays. */
const props = defineProps<{ projectId: number }>();
const view = ref<"Gantt" | "Baselines" | "Look-ahead" | "Resources" | "Delays">("Gantt");
const schedule = ref<Schedule | null>(null);
const variance = ref<VarianceRow[] | null>(null);
const lookAhead = ref<LookAhead | null>(null);
const weeksAhead = ref(3);
const resources = ref<ResourceWeek[]>([]);
const delays = ref<Delay[]>([]);
const machines = ref<{ id: number; code: string; name: string }[]>([]);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);
const isSurveyor = isQuantitySurveyorToken(localStorage.getItem("crm_token"));
const today = new Date().toISOString().slice(0, 10);
const base = `/planning/projects/${props.projectId}`;
const baselineName = ref("");
const bookingForm = reactive({ week_start: mondayOf(today), kind: "crew", trade: "", headcount: "", equipment_id: "", note: "" });
const delayForm = reactive({ title: "", cause: "weather", start_date: today, evidence: "" });
const delayActions = reactive<Record<number, { end_date: string; days_claimed: string; days_granted: string; note: string }>>({});
const chartEnd = computed(() => schedule.value?.finish ?? schedule.value?.start ?? today);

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
    const [loadedSchedule, loadedAhead, loadedResources, loadedDelays] = await Promise.all([
      apiRequest<Schedule>(`${base}/schedule`),
      apiRequest<LookAhead>(`${base}/look-ahead?weeks=${weeksAhead.value}`),
      apiRequest<{ weeks: ResourceWeek[] }>(`/planning/resources?from=${today}&weeks=6`),
      apiRequest<Delay[]>(`${base}/delays`),
    ]);
    schedule.value = loadedSchedule;
    lookAhead.value = loadedAhead;
    resources.value = loadedResources.weeks;
    delays.value = loadedDelays;
    for (const delay of delays.value) delayActions[delay.id] ??= { end_date: today, days_claimed: "", days_granted: "", note: "" };
    if (hasModule("equipment") && machines.value.length === 0) machines.value = await apiRequest<{ id: number; code: string; name: string }[]>("/equipment").catch(() => []);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the plan.");
  }
}

async function showVariance(id: number) {
  variance.value = await apiRequest<VarianceRow[]>(`/planning/baselines/${id}/variance`).catch((error: unknown) => {
    errorMessage.value = errorText(error, "Unable to compare with the baseline.");
    return null;
  });
}

function capture() {
  return run(async () => {
    await apiRequest(`${base}/baselines`, { method: "POST", body: JSON.stringify({ name: baselineName.value }) });
    baselineName.value = "";
  }, "Baseline captured.");
}

function book() {
  const body = bookingForm.kind === "crew" ? { week_start: bookingForm.week_start, trade: bookingForm.trade, headcount: Number(bookingForm.headcount), note: bookingForm.note } : { week_start: bookingForm.week_start, equipment_id: Number(bookingForm.equipment_id), note: bookingForm.note };
  return run(() => apiRequest(`${base}/bookings`, { method: "POST", body: JSON.stringify(body) }), "Booked.");
}

function cancelBooking(id: number) {
  return run(() => apiRequest(`/planning/bookings/${id}`, { method: "DELETE" }), "Booking removed.");
}

function recordDelay() {
  return run(async () => {
    await apiRequest(`${base}/delays`, { method: "POST", body: JSON.stringify(delayForm) });
    Object.assign(delayForm, { title: "", evidence: "" });
  }, "Delay recorded.");
}

function progressDelay(delay: Delay, action: "claim" | "decide") {
  const values = delayActions[delay.id];
  const body = action === "claim" ? { action, end_date: values.end_date, days_claimed: Number(values.days_claimed) } : { action, days_granted: Number(values.days_granted), note: values.note };
  return run(() => apiRequest(`/planning/delays/${delay.id}/actions`, { method: "POST", body: JSON.stringify(body) }), action === "claim" ? "Extension of time claimed." : "Decision recorded.");
}

onMounted(load);
</script>

<template>
  <div class="construction-tab">
    <nav class="sales-tabs" aria-label="Planning sections"><button v-for="item in ['Gantt', 'Baselines', 'Look-ahead', 'Resources', 'Delays'] as const" :key="item" type="button" :class="{ active: view === item }" :aria-pressed="view === item" @click="view = item">{{ item }}</button></nav>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <template v-if="view === 'Gantt' && schedule">
      <p class="muted">{{ schedule.start ?? "No dates" }} – {{ schedule.finish ?? "—" }} · critical tasks in red · {{ schedule.unscheduled }} task{{ schedule.unscheduled === 1 ? "" : "s" }} without dates<template v-if="schedule.cycle"> · <span class="error">the task dependencies form a loop, so no critical path</span></template></p>
      <div v-if="schedule.start" class="construction-gantt" role="table" aria-label="Gantt chart">
        <div v-for="task in schedule.tasks" :key="task.task_id" class="construction-gantt-row" role="row">
          <span role="rowheader" class="construction-gantt-label">{{ task.title }}<span class="muted"> · {{ task.duration_days }} d<template v-if="task.float_days !== null"> · float {{ task.float_days }}</template></span></span>
          <span role="cell" class="construction-gantt-track">
            <span v-if="task.planned_start && task.planned_finish" class="construction-gantt-bar" :class="{ critical: task.critical, done: task.status === 'done' }" :style="{ left: `${bar(task.planned_start, task.planned_finish, schedule.start, chartEnd).left}%`, width: `${bar(task.planned_start, task.planned_finish, schedule.start, chartEnd).width}%` }" :title="`${task.planned_start} – ${task.planned_finish}${task.actual_start ? ` · actual from ${task.actual_start}` : ''}${task.actual_finish ? ` to ${task.actual_finish}` : ''}`"></span>
          </span>
        </div>
      </div>
      <h4>Milestones</h4>
      <ul class="detail-list"><li v-for="milestone in schedule.milestones" :key="milestone.id">{{ milestone.due_date ?? "no date" }} · {{ milestone.title }} <span class="status-pill">{{ milestone.status }}</span></li></ul>
    </template>

    <template v-else-if="view === 'Baselines' && schedule">
      <form v-if="schedule.can_plan" class="finance-inline-form construction-form" @submit.prevent="capture">
        <div class="construction-wide"><label for="bl-name">Baseline name</label><input id="bl-name" v-model="baselineName" required maxlength="120" placeholder="Contract programme" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Capture baseline</button>
      </form>
      <ul class="detail-list"><li v-for="baseline in schedule.baselines" :key="baseline.id"><button class="construction-link" type="button" @click="showVariance(baseline.id)">{{ baseline.name }}</button> <span class="muted">· {{ baseline.captured_at.slice(0, 10) }} · {{ baseline.captured_by }}</span></li><li v-if="schedule.baselines.length === 0" class="muted">No baselines yet.</li></ul>
      <div v-if="variance" class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Item</th><th scope="col">Baseline</th><th scope="col">Now</th><th scope="col">Start slip</th><th scope="col">Finish slip</th></tr></thead>
          <tbody><tr v-for="row in variance" :key="`${row.type}-${row.id}`"><th scope="row">{{ row.title }}<span class="muted"> · {{ row.type }}</span></th><td>{{ row.start ?? "—" }} – {{ row.finish ?? "—" }}</td><td>{{ row.removed ? "removed" : `${row.current_start ?? "—"} – ${row.actual_finish ?? row.current_finish ?? "—"}` }}</td><td :class="{ 'time-over-text': (row.start_slip_days ?? 0) > 0 }">{{ row.start_slip_days ?? "—" }}</td><td :class="{ 'time-over-text': (row.finish_slip_days ?? 0) > 0 }">{{ row.finish_slip_days ?? "—" }}</td></tr></tbody>
        </table>
      </div>
    </template>

    <template v-else-if="view === 'Look-ahead' && lookAhead">
      <div class="construction-actions"><div><label for="la-weeks">Weeks</label><select id="la-weeks" v-model.number="weeksAhead" @change="load"><option v-for="weeks in [2, 3, 4, 5, 6]" :key="weeks" :value="weeks">{{ weeks }}</option></select></div><p class="muted">{{ lookAhead.from }} – {{ lookAhead.until }}</p></div>
      <h4>Work starting or finishing</h4>
      <ul class="detail-list"><li v-for="task in lookAhead.tasks" :key="task.task_id" :class="{ 'time-over-text': task.critical }">{{ task.planned_start }} – {{ task.planned_finish }} · {{ task.title }} · {{ task.assignee_email ?? "unassigned" }}<template v-if="task.critical"> · critical</template></li><li v-if="lookAhead.tasks.length === 0" class="muted">Nothing in this window.</li></ul>
      <h4>Milestones</h4>
      <ul class="detail-list"><li v-for="milestone in lookAhead.milestones" :key="milestone.id">{{ milestone.due_date }} · {{ milestone.title }}</li><li v-if="lookAhead.milestones.length === 0" class="muted">None due.</li></ul>
      <h4>Constraints to clear</h4>
      <ul class="detail-list"><li v-for="item in lookAhead.constraints" :key="item.type + item.reference" :class="{ 'time-over-text': item.overdue }">{{ item.type }} {{ item.reference }} · {{ item.title }} · due {{ item.due_date }}</li><li v-if="lookAhead.constraints.length === 0" class="muted">No open RFIs, submittals or authority decisions.</li></ul>
    </template>

    <template v-else-if="view === 'Resources'">
      <form v-if="schedule?.can_plan" class="finance-inline-form construction-form" @submit.prevent="book">
        <div><label for="bk-week">Week of</label><input id="bk-week" v-model="bookingForm.week_start" type="date" required @change="bookingForm.week_start = mondayOf(bookingForm.week_start)" /></div>
        <div><label for="bk-kind">Resource</label><select id="bk-kind" v-model="bookingForm.kind"><option value="crew">Crew</option><option v-if="machines.length" value="machine">Machine</option></select></div>
        <template v-if="bookingForm.kind === 'crew'"><div><label for="bk-trade">Trade</label><input id="bk-trade" v-model="bookingForm.trade" required maxlength="80" /></div><div><label for="bk-count">People</label><input id="bk-count" v-model="bookingForm.headcount" required inputmode="numeric" /></div></template>
        <div v-else><label for="bk-machine">Machine</label><select id="bk-machine" v-model="bookingForm.equipment_id" required><option value="" disabled>Machine</option><option v-for="machine in machines" :key="machine.id" :value="String(machine.id)">{{ machine.code }} {{ machine.name }}</option></select></div>
        <div><label for="bk-note">Note</label><input id="bk-note" v-model="bookingForm.note" maxlength="255" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Book</button>
      </form>
      <article v-for="week in resources" :key="week.week_start" class="construction-record construction-estimate-section">
        <p class="card-kicker">Week of {{ week.week_start }}<span v-if="week.conflicts.length" class="time-over-text"> · double-booked: {{ week.conflicts.join(", ") }}</span></p>
        <ul class="detail-list">
          <li v-for="(trade, name) in week.trades" :key="name">{{ name }}: <strong>{{ trade.total }}</strong> <span class="muted">({{ trade.bookings.map((booking) => `${booking.project_title} ${booking.headcount}`).join(", ") }})</span>
            <template v-for="booking in trade.bookings" :key="booking.booking_id"><button v-if="booking.project_id === projectId && schedule?.can_plan" class="edit-button danger-button" type="button" @click="cancelBooking(booking.booking_id)">Remove {{ booking.headcount }}</button></template>
          </li>
          <li v-for="(bookings, code) in week.equipment" :key="code">{{ code }}: {{ bookings.map((booking) => booking.project_title).join(", ") }}
            <template v-for="booking in bookings" :key="booking.booking_id"><button v-if="booking.project_id === projectId && schedule?.can_plan" class="edit-button danger-button" type="button" @click="cancelBooking(booking.booking_id)">Remove</button></template>
          </li>
          <li v-if="Object.keys(week.trades).length + Object.keys(week.equipment).length === 0" class="muted">Nothing booked.</li>
        </ul>
      </article>
    </template>

    <template v-else-if="view === 'Delays'">
      <form v-if="schedule?.can_plan" class="finance-inline-form construction-form" @submit.prevent="recordDelay">
        <div class="construction-wide"><label for="dl-title">Delay</label><input id="dl-title" v-model="delayForm.title" required maxlength="255" /></div>
        <div><label for="dl-cause">Cause</label><select id="dl-cause" v-model="delayForm.cause"><option v-for="cause in ['client', 'design', 'weather', 'subcontractor', 'authority', 'supply', 'other']" :key="cause" :value="cause">{{ cause }}</option></select></div>
        <div><label for="dl-start">Started</label><input id="dl-start" v-model="delayForm.start_date" type="date" required /></div>
        <div class="construction-wide"><label for="dl-evidence">Evidence (notices, diary days, RFIs, photos)</label><textarea id="dl-evidence" v-model="delayForm.evidence" required rows="2" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Record delay</button>
      </form>
      <article v-for="delay in delays" :key="delay.id" class="construction-record">
        <div>
          <p class="card-kicker">{{ delay.reference }} · {{ delay.cause }} · from {{ delay.start_date }}<template v-if="delay.end_date"> to {{ delay.end_date }}</template></p>
          <h4>{{ delay.title }} <span class="status-pill">{{ delay.status }}</span></h4>
          <p class="muted dms-prewrap">{{ delay.evidence }}</p>
          <p v-if="delay.status !== 'open'">Claimed {{ delay.days_claimed }} days<template v-if="delay.days_granted !== null">, granted {{ delay.days_granted }}</template><template v-if="delay.change_order_reference"> · {{ delay.change_order_reference }}</template><template v-if="delay.decision_note"> · {{ delay.decision_note }}</template></p>
          <div v-if="delay.status === 'open' && schedule?.can_plan" class="construction-decision"><label :for="`de-${delay.id}`">Ended on</label><input :id="`de-${delay.id}`" v-model="delayActions[delay.id].end_date" type="date" /><label :for="`dc-${delay.id}`">Days claimed</label><input :id="`dc-${delay.id}`" v-model="delayActions[delay.id].days_claimed" inputmode="numeric" /></div>
          <div v-if="delay.status === 'claimed' && isSurveyor" class="construction-decision"><label :for="`dg-${delay.id}`">Days granted</label><input :id="`dg-${delay.id}`" v-model="delayActions[delay.id].days_granted" inputmode="numeric" /><label :for="`dn-${delay.id}`">Note (required when fewer)</label><input :id="`dn-${delay.id}`" v-model="delayActions[delay.id].note" maxlength="1000" /></div>
        </div>
        <div class="construction-actions">
          <button v-if="delay.status === 'open' && schedule?.can_plan" class="edit-button" type="button" :disabled="isSaving" @click="progressDelay(delay, 'claim')">Claim extension</button>
          <button v-if="delay.status === 'claimed' && isSurveyor" class="edit-button" type="button" :disabled="isSaving" @click="progressDelay(delay, 'decide')">Record decision</button>
        </div>
      </article>
      <p v-if="delays.length === 0" class="muted">No delays recorded.</p>
    </template>
  </div>
</template>
