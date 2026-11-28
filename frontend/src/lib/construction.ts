/**
 * Construction helpers: API types, decimal-safe amount handling for previews and form input, labels, and payload
 * builders. Amounts are integer minor units in the browser (never floats); the API recalculates and is authoritative.
 */

export type ContractItem = { id: number; code: string; description: string; amount: string; cost_code_id: number | null; change_order_id: number | null; is_variation: boolean };
export type Contract = {
  id: number; project_id: number; currency: string; retention_percent: string; tax_code: string | null; client_reference: string | null;
  practical_completion_date: string | null; defects_liability_end_date: string | null; billing_started: boolean;
  original_value: string; approved_variations: string; contract_value: string; items: ContractItem[];
};
export type CostCode = { id: number; code: string; name: string; budget: string; forecast_to_complete: string | null; forecast_updated_by: string | null; forecast_updated_at: string | null };
export type CostRow = {
  cost_code_id: number | null; code: string; name: string; budget_original: string; budget_changes: string; budget: string; committed: string;
  committed_remaining: string; actual_labor: string; actual_expenses: string; actual_subcontract: string; actual: string;
  forecast_to_complete: string; forecast_is_default: boolean; forecast_at_completion: string; variance: string; over_budget: boolean;
};
export type CostReport = {
  currency: string; rows: CostRow[]; totals: CostRow; basis: string;
  revenue: { contract_original: string; approved_variations: string; contract_value: string; pending_variations: string; percent_complete: string | null; earned_revenue: string; certified_to_date: string; over_under_billing: string; forecast_margin: string; margin_warning: boolean; margin_warning_percent: number };
  excluded: { time_entries_other_currency: number; time_entries_without_cost_rate: number; expenses_other_currency: number };
};
export type Allocations = {
  tasks: { id: number; title: string; status: string; cost_code_id: number | null }[];
  expenses: { id: number; description: string; expense_date: string; amount: string; currency: string; status: string; cost_code_id: number | null }[];
};
export type ChangeOrderStatus = "draft" | "submitted" | "approved" | "rejected" | "withdrawn";
export type ChangeOrder = {
  id: number; reference: string; title: string; description: string; origin: "client_instruction" | "contractor_claim"; status: ChangeOrderStatus;
  revenue: string; cost_lines: { cost_code_id: number; amount: string }[]; cost_total: string; time_impact_days: number; client_reference: string | null;
  author_email: string; decided_by: string | null; decided_at: string | null; decision_comment: string | null; created_at: string;
};
export type ApplicationStatus = "draft" | "submitted" | "certified" | "invoiced";
export type ApplicationLine = { item_id: number; code: string; description: string; item_amount: string; previous_certified: string; claimed_cumulative: string; claimed_this_period: string; certified_cumulative: string | null };
export type PaymentApplication = {
  id: number; reference: string; period_end: string; status: ApplicationStatus; currency: string; retention_percent: string; lines: ApplicationLine[];
  claimed_to_date: string; previous_certified: string; previous_retention: string; certified_to_date: string | null; retention_to_date: string | null; net_due: string | null;
  certificate_reference: string | null; certifier_name: string | null; certified_on: string | null; invoice_id: number | null; invoice_number: string | null; can_invoice: boolean;
};
export type Retention = {
  currency: string; retention_percent: string; withheld_to_date: string; released: string; held: string; can_release: boolean; practical_completion_date: string | null;
  releases: { id: number; amount: string; reason: string; invoice_id: number; invoice_number: string | null; invoice_status: string; created_at: string }[];
};
export type ClaimStatus = "submitted" | "verified" | "approved" | "rejected";
export type SubcontractClaim = {
  id: number; subcontract_id: number; subcontract_reference: string; subcontract_title: string; supplier_name: string; project_id: number; project_title: string;
  number: number; period_end: string; supplier_reference: string | null; status: ClaimStatus; currency: string; claimed_to_date: string; previous_approved: string;
  claimed_this_period: string; verified_to_date: string | null; approved_to_date: string | null; retention_to_date: string | null; net_payable: string | null;
  verified_by: string | null; decided_by: string | null; comment: string | null;
};
export type Subcontract = {
  id: number; reference: string; supplier_id: number; supplier_name: string; cost_code_id: number; cost_code: string; title: string; scope: string;
  value: string; currency: string; retention_percent: string; approved_to_date: string; remaining: string; status: "active" | "closed"; claims?: SubcontractClaim[];
};
export type WorkforceRow = { trade: string; company: string; headcount: number };
export type DiaryEntry = {
  id: number; entry_date: string; weather: string; workforce: WorkforceRow[]; headcount: number; equipment: string; deliveries: string; work_done: string;
  delays: string; visitors: string; author_email: string; signed_off_by: string | null; signed_off_at: string | null; can_edit: boolean;
};
export type DiaryList = { can_write: boolean; entries: DiaryEntry[] };

export const changeOrderStatusLabels: Record<ChangeOrderStatus, string> = { draft: "Draft", submitted: "Awaiting decision", approved: "Approved", rejected: "Rejected", withdrawn: "Withdrawn" };
export const applicationStatusLabels: Record<ApplicationStatus, string> = { draft: "Draft", submitted: "Submitted to client", certified: "Certified", invoiced: "Invoiced" };
export const claimStatusLabels: Record<ClaimStatus, string> = { submitted: "Awaiting site check", verified: "Verified on site", approved: "Approved", rejected: "Rejected" };
export const originLabels = { client_instruction: "Client instruction", contractor_claim: "Contractor claim" } as const;
export const diarySections = [
  { key: "work_done", label: "Work done" },
  { key: "delays", label: "Delays and issues" },
  { key: "deliveries", label: "Deliveries" },
  { key: "equipment", label: "Equipment on site" },
  { key: "visitors", label: "Visitors and inspections" },
] as const;

const MAX_ABS_MINOR = 1_000_000_000_000;

/** "1234.5" → 123450 minor units; null when not a decimal with at most two places (or negative when not allowed). */
export function parseAmount(text: string, allowNegative = false): number | null {
  const match = /^(-)?(0|[1-9]\d{0,10})(?:\.(\d{1,2}))?$/.exec(text.trim());
  if (!match || (match[1] && !allowNegative)) return null;
  const minor = Number(match[2]) * 100 + Number((match[3] ?? "").padEnd(2, "0"));
  if (minor > MAX_ABS_MINOR) return null;
  return match[1] && minor !== 0 ? -minor : minor;
}

export function formatAmount(minor: number): string {
  const absolute = Math.abs(minor);
  return `${minor < 0 ? "-" : ""}${Math.trunc(absolute / 100)}.${String(absolute % 100).padStart(2, "0")}`;
}

/** Adds decimal strings exactly; null when any value is invalid. */
export function sumAmounts(values: string[]): string | null {
  let total = 0;
  for (const value of values) {
    const minor = parseAmount(value, true);
    if (minor === null) return null;
    total += minor;
  }
  return formatAmount(total);
}

/** Difference a − b of two API amounts. */
export function subtractAmounts(a: string, b: string): string | null {
  const left = parseAmount(a, true);
  const right = parseAmount(b, true);
  return left === null || right === null ? null : formatAmount(left - right);
}

/**
 * Cumulative amount for a percent complete of an item ("40" or "37.5" percent), rounded half away from zero in minor
 * units with integer arithmetic. Null when the percentage is not between 0 and 100 with at most two decimals.
 */
export function amountForPercent(itemAmount: string, percent: string): string | null {
  const item = parseAmount(itemAmount, true);
  const match = /^(0|[1-9]\d{0,2})(?:\.(\d{1,2}))?$/.exec(percent.trim());
  if (item === null || !match) return null;
  const basisPoints = Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0"));
  if (basisPoints > 10_000) return null;
  const absolute = Math.floor((Math.abs(item) * basisPoints + 5_000) / 10_000);
  return formatAmount(item < 0 ? -absolute : absolute);
}

/** Share of the item amount a cumulative amount represents, as a whole percent for display; null for empty items. */
export function percentOfItem(cumulative: string, itemAmount: string): number | null {
  const part = parseAmount(cumulative, true);
  const whole = parseAmount(itemAmount, true);
  if (part === null || whole === null || whole === 0) return null;
  return Math.round((part * 100) / whole);
}

/** Lines of a payment application claim: only items whose value differs from what was certified before. */
export function claimLines(lines: { item_id: number; previous_certified: string }[], claimed: Record<number, string>): { item_id: number; claimed_cumulative: string }[] {
  return lines
    .filter((line) => (claimed[line.item_id] ?? "").trim() !== "" && claimed[line.item_id].trim() !== line.previous_certified)
    .map((line) => ({ item_id: line.item_id, claimed_cumulative: claimed[line.item_id].trim() }));
}

/** Workforce rows typed in the diary form; blank rows are dropped, headcounts must be whole numbers from 1. */
export function workforcePayload(rows: { trade: string; company: string; headcount: string }[]): WorkforceRow[] | string {
  const result: WorkforceRow[] = [];
  for (const row of rows) {
    if (row.trade.trim() === "" && row.company.trim() === "" && row.headcount.trim() === "") continue;
    if (row.trade.trim() === "") return "Each workforce row needs a trade.";
    if (!/^[1-9]\d{0,3}$/.test(row.headcount.trim())) return "Headcounts are whole numbers from 1 to 9999.";
    result.push({ trade: row.trade.trim(), company: row.company.trim(), headcount: Number(row.headcount.trim()) });
  }
  return result;
}

/** Tone for an amount that should not be negative (variance, margin): "bad" below zero. */
export function amountTone(value: string): "bad" | "neutral" {
  return (parseAmount(value, true) ?? 0) < 0 ? "bad" : "neutral";
}
