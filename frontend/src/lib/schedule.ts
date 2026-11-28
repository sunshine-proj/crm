/** Planning types and the Gantt bar geometry (pure, unit-tested). */

export type ScheduleTask = { task_id: number; title: string; status: string; assignee_email: string | null; planned_start: string | null; planned_finish: string | null; duration_days: number; early_start: string | null; early_finish: string | null; late_start: string | null; late_finish: string | null; float_days: number | null; critical: boolean; actual_start: string | null; actual_finish: string | null; predecessors: number[] };
export type Schedule = { start: string | null; finish: string | null; cycle: boolean; tasks: ScheduleTask[]; milestones: { id: number; title: string; due_date: string | null; status: string }[]; unscheduled: number; can_plan: boolean; baselines: { id: number; name: string; captured_at: string; captured_by: string }[] };
export type VarianceRow = { type: string; id: number; title: string; start: string | null; finish: string | null; current_start: string | null; current_finish: string | null; actual_finish: string | null; start_slip_days: number | null; finish_slip_days: number | null; removed: boolean };
export type LookAhead = { from: string; until: string; weeks: number; tasks: ScheduleTask[]; milestones: { id: number; title: string; due_date: string | null }[]; constraints: { type: string; reference: string; title: string; due_date: string; overdue: boolean }[] };
export type ResourceWeek = { week_start: string; trades: Record<string, { total: number; bookings: { booking_id: number; project_id: number; project_title: string; headcount: number }[] }>; equipment: Record<string, { booking_id: number; project_id: number; project_title: string }[]>; conflicts: string[] };
export type Delay = { id: number; reference: string; title: string; cause: string; start_date: string; end_date: string | null; evidence: string; days_claimed: number; days_granted: number | null; status: string; change_order_reference: string | null; decision_note: string | null };

const DAY = 86_400_000;

export function dayIndex(date: string, origin: string): number {
  return Math.round((Date.parse(`${date}T00:00:00Z`) - Date.parse(`${origin}T00:00:00Z`)) / DAY);
}

/** Bar position in percent of the chart from the first to the last day (inclusive). */
export function bar(start: string, finish: string, origin: string, end: string): { left: number; width: number } {
  const total = Math.max(1, dayIndex(end, origin) + 1);
  const from = Math.max(0, dayIndex(start, origin));
  const to = Math.min(total - 1, dayIndex(finish, origin));
  return { left: (from / total) * 100, width: (Math.max(1, to - from + 1) / total) * 100 };
}

/** Monday of the week containing the date (YYYY-MM-DD, UTC calendar). */
export function mondayOf(date: string): string {
  const day = new Date(`${date}T00:00:00Z`);
  const offset = (day.getUTCDay() + 6) % 7;
  return new Date(day.getTime() - offset * DAY).toISOString().slice(0, 10);
}
