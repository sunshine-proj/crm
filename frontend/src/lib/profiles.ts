import { apiRequest } from "./api";

/** Business profiles (GET /api/settings/business-profiles): business-specific configuration switched on and off by administrators. */

export type BusinessProfile = {
  key: string;
  label: string;
  description: string;
  modules: string[];
  settings: { module: string; name: string; label: string; value: number | boolean }[];
  active: boolean;
  added_modules: string[];
  updated_at: string | null;
  updated_by: string | null;
};

type Labelled = { key: string; label: string };
export type ProfilePlan = {
  active: boolean;
  modules_on: Labelled[];
  modules_off: Labelled[];
  kept_on: Labelled[];
  settings: { module: string; name: string; label: string; from: number | boolean; to: number | boolean }[];
  settings_kept: { module: string; name: string; label: string; value: number | boolean; profile_value: number | boolean }[];
};

export function loadProfiles(): Promise<BusinessProfile[]> {
  return apiRequest<BusinessProfile[]>("/settings/business-profiles", {}, "Unable to load the business profiles.");
}

export function previewProfile(key: string, active: boolean): Promise<ProfilePlan> {
  return apiRequest<ProfilePlan>(`/settings/business-profiles/${key}/preview?active=${active}`, {}, "Unable to preview the change.");
}

export function switchProfile(key: string, active: boolean): Promise<{ profile: BusinessProfile; changes: ProfilePlan }> {
  return apiRequest(`/settings/business-profiles/${key}`, { method: "PUT", body: JSON.stringify({ active }) }, "Unable to switch the business profile.");
}

function settingValue(value: number | boolean): string {
  return typeof value === "boolean" ? (value ? "on" : "off") : String(value);
}

/** Sentences describing what a switch will do, for the confirmation before it is applied. */
export function planSummary(plan: ProfilePlan): string[] {
  const names = (items: Labelled[]) => items.map((item) => item.label).join(", ");
  const lines: string[] = [];
  if (plan.modules_on.length) lines.push(`Turns on ${names(plan.modules_on)}.`);
  if (plan.modules_off.length) lines.push(`Turns off ${names(plan.modules_off)}. Their data is kept.`);
  if (!plan.active && plan.kept_on.length) lines.push(`Keeps ${names(plan.kept_on)} on, because something else still uses them or an administrator turned them on.`);
  for (const setting of plan.settings) lines.push(`Sets "${setting.label}" from ${settingValue(setting.from)} to ${settingValue(setting.to)}.`);
  for (const setting of plan.settings_kept) lines.push(`Keeps "${setting.label}" at ${settingValue(setting.value)}, which an administrator chose (the profile suggests ${settingValue(setting.profile_value)}).`);
  if (lines.length === 0) lines.push(plan.active ? "All of its modules are already on; only the profile is recorded." : "Turns nothing off; only the profile is recorded.");
  return lines;
}
