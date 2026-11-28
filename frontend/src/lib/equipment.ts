/** Equipment types and input helpers; charges and statuses come from the API. */

export type EquipmentStatus = "available" | "on_project" | "off_hired" | "retired";
export type Machine = {
  id: number; code: string; name: string; category: string; serial_number: string | null; ownership: "owned" | "hired"; status: EquipmentStatus; currency: string; charge_rate: string;
  hire_supplier_id: number | null; hire_supplier_name: string | null; hire_rate: string | null; on_hire_date: string | null; planned_off_hire_date: string | null; off_hired_on: string | null; hire_overrun: boolean;
  project_id: number | null; project_title: string | null; meter_hours: string; next_service_date: string | null; service_due: boolean; inspection_valid_until: string | null; inspection_expired: boolean;
  responsible_email: string | null; responsible_id: number | null;
};
export type Usage = { id: number; equipment_code: string; project_id: number; project_title: string; cost_code_id: number | null; work_date: string; hours: string; charge: string; currency: string; note: string; recorded_by: string };
export type MachineCost = { id: number; kind: "fuel" | "repair" | "maintenance" | "hire"; cost_date: string; amount: string; currency: string; description: string; project_title: string | null; recorded_by: string };

export const equipmentStatusLabels: Record<EquipmentStatus, string> = { available: "In the yard", on_project: "On a project", off_hired: "Off-hired", retired: "Retired" };
export const costKindLabels: Record<MachineCost["kind"], string> = { fuel: "Fuel", repair: "Repair", maintenance: "Maintenance", hire: "Hire invoice" };

/** Hours with at most one decimal, more than 0 and at most the maximum (24 for a day's use). */
export function isHours(text: string, max = 24): boolean {
  const match = /^(0|[1-9]\d{0,6})(?:\.(\d))?$/.exec(text.trim());
  if (!match) return false;
  const tenths = Number(match[1]) * 10 + Number(match[2] ?? "0");
  return tenths >= 1 && tenths <= max * 10;
}

/** Warnings to show for a machine, most urgent first. */
export function machineWarnings(machine: Machine): string[] {
  const warnings: string[] = [];
  if (machine.inspection_expired) warnings.push(`inspection expired ${machine.inspection_valid_until}`);
  if (machine.hire_overrun) warnings.push(`still on hire after ${machine.planned_off_hire_date}`);
  if (machine.service_due) warnings.push(`service due ${machine.next_service_date}`);
  return warnings;
}
