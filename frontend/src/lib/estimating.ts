/** Estimating types and input helpers. Totals always come from the API; the browser only validates input. */

export type ResourceKind = "material" | "labour" | "equipment" | "subcontract";
export type CostResource = { id: number; code: string; name: string; kind: ResourceKind; unit: string; unit_price: string; currency: string; wastage_percent: string; price_date: string; supplier_name: string | null; active: boolean };
export type Markups = { overhead: string; contingency: string; risk: string; profit: string };
export type BuildUpLine = { resource_id: number | null; code: string; name: string; kind: string; unit: string; unit_price: string; wastage_percent: string; quantity_per_unit: string };
export type EstimateItem = { id: number; code: string; description: string; unit: string; quantity: string; cost_code: string; rate_mode: "manual" | "build_up"; unit_rate: string; cost: string; price: string; build_up: BuildUpLine[] };
export type EstimateSection = { id: number; code: string; title: string; own_markups: boolean; markups: Markups; cost: string; overhead: string; contingency: string; risk: string; profit: string; price: string; items: EstimateItem[] };
export type EstimateStatus = "draft" | "final" | "superseded" | "converted";
export type EstimateSummary = { id: number; deal_id: number; deal_title: string; version: number; title: string; currency: string; status: EstimateStatus; markups: Markups; based_on_id: number | null; converted_to_project_id: number | null; created_by: string };
export type Estimate = EstimateSummary & { sections: EstimateSection[]; totals: { cost: string; overhead: string; contingency: string; risk: string; profit: string; price: string } };
export type Tender = { id: number; deal_id: number; deal_title: string; client_title: string; currency: string; submission_deadline: string; bid_bond: string; bid_bond_expiry: string | null; result: "pending" | "won" | "lost" | "withdrawn"; submitted_estimate_id: number | null; submitted_price: string | null; submitted_at: string | null; result_reason: string | null; winning_price: string | null };
export type Comparison = { base_version: number; other_version: number; rows: { key: string; description: string; change: "added" | "removed" | "changed"; quantity_before: string | null; quantity_after: string | null; price_before: string | null; price_after: string | null; price_difference: string }[]; cost_difference: string; price_difference: string };

export const kindLabels: Record<ResourceKind, string> = { material: "Material", labour: "Labour", equipment: "Equipment", subcontract: "Subcontract" };
export const estimateStatusLabels: Record<EstimateStatus, string> = { draft: "Draft", final: "Final", superseded: "Superseded", converted: "Converted to contract" };
export const markupLabels: Record<keyof Markups, string> = { overhead: "Overhead", contingency: "Contingency", risk: "Risk", profit: "Profit" };

/** A quantity with at most three decimals, 0 to 100000. */
export function isQuantity(text: string): boolean {
  const match = /^(0|[1-9]\d{0,5})(?:\.(\d{1,3}))?$/.exec(text.trim());
  return match !== null && Number(match[1]) * 1000 + Number((match[2] ?? "").padEnd(3, "0")) <= 100_000_000;
}

/** A percentage from 0 to 100 with at most two decimals. */
export function isPercent(text: string): boolean {
  const match = /^(0|[1-9]\d{0,2})(?:\.(\d{1,2}))?$/.exec(text.trim());
  return match !== null && Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0")) <= 10_000;
}

/** Build-up rows typed in the item form: chosen resource and quantity per unit; blank rows are dropped. */
export function buildUpPayload(rows: { resource_id: string; quantity_per_unit: string }[]): { resource_id: number; quantity_per_unit: string }[] | string {
  const result: { resource_id: number; quantity_per_unit: string }[] = [];
  for (const row of rows) {
    if (!row.resource_id && row.quantity_per_unit.trim() === "") continue;
    if (!row.resource_id) return "Choose a resource for each build-up line.";
    if (!isQuantity(row.quantity_per_unit) || Number(row.quantity_per_unit) === 0) return "Quantity per unit is a number from 0.001 with at most three decimals.";
    result.push({ resource_id: Number(row.resource_id), quantity_per_unit: row.quantity_per_unit.trim() });
  }
  return result;
}
