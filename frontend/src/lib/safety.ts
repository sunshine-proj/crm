/** Safety and quality types and labels; the API decides who may write (can_write). */

export type SafetyRecord = { id: number; kind: "induction" | "toolbox_talk" | "permit"; record_date: string; subject: string; party: string | null; attendees: string[]; permit_type: string | null; location: string | null; valid_from: string | null; valid_until: string | null; status: string; live: boolean; closing_note: string | null; recorded_by: string };
export type CorrectiveAction = { id: number; description: string; assignee_email: string; due_date: string; status: "open" | "done"; overdue: boolean; done_note: string | null; project_id: number };
export type Incident = { id: number; reference: string; kind: string; severity: string; occurred_at: string; location: string; description: string; status: "open" | "investigating" | "closed"; root_cause: string | null; findings: string | null; reported_by: string; actions: CorrectiveAction[] };
export type ChecklistTemplate = { id: number; name: string; discipline: "safety" | "quality"; stage: string; questions: string[]; active: boolean };
export type Inspection = { id: number; title: string; discipline: string; location: string; inspection_date: string; status: "draft" | "completed"; answers: { question: string; result: "pass" | "fail" | "na" | null; note: string }[]; failed: number; signed_by: string | null; inspector: string; actions: CorrectiveAction[] };
export type SafetyReport = { incidents: { total: number; open: number; by_kind: Record<string, number>; by_severity: Record<string, number> }; corrective_actions: { open: number; overdue: number }; inspections: { completed: number; failed_checks: number }; inductions: number; toolbox_talks: number; live_permits: number; open_defects_by_responsible: { responsible: string; open: number; overdue: number }[] };
export type WarrantyClaim = { id: number; reference: string; reported_on: string; reported_by: string; location: string; description: string; responsible: string; status: "open" | "accepted" | "rejected" | "fixed"; resolution: string | null; remedy_cost: string | null; fixed_on: string | null; can_edit: boolean };

export const permitTypeLabels: Record<string, string> = { hot_work: "Hot work", confined_space: "Confined space", work_at_height: "Work at height", excavation: "Excavation", electrical: "Electrical" };
export const incidentKindLabels: Record<string, string> = { incident: "Incident", near_miss: "Near miss", dangerous_occurrence: "Dangerous occurrence" };
export const severityLabels: Record<string, string> = { none: "No injury", first_aid: "First aid", medical: "Medical treatment", lost_time: "Lost time", major: "Major injury" };

/** Attendee names typed one per line or separated by commas; blanks and duplicates removed. */
export function attendeeList(text: string): string[] {
  return [...new Set(text.split(/[\n,]/).map((name) => name.trim()).filter((name) => name !== ""))];
}
