/**
 * Construction helpers: API types, decimal-safe amount handling for previews and form input, labels, and payload
 * builders. Amounts are integer minor units in the browser (never floats); the API recalculates and is authoritative.
 */

export type ContractItem = { id: number; code: string; description: string; amount: string; cost_code_id: number | null; change_order_id: number | null; is_variation: boolean };
export type Contract = {
  id: number; project_id: number; currency: string; retention_percent: string; tax_code: string | null; client_reference: string | null;
  practical_completion_date: string | null; defects_liability_end_date: string | null; billing_started: boolean;
  advance_amount: string; advance_recovery_percent: string; advance_invoice_id: number | null; advance_invoice_number: string | null;
  original_value: string; approved_variations: string; contract_value: string; items: ContractItem[];
};
export type CostCode = { id: number; code: string; name: string; budget: string; forecast_to_complete: string | null; forecast_updated_by: string | null; forecast_updated_at: string | null };
export type CostRow = {
  cost_code_id: number | null; code: string; name: string; budget_original: string; budget_changes: string; budget: string; committed: string;
  committed_remaining: string; actual_labor: string; actual_expenses: string; actual_subcontract: string; actual_equipment: string; actual: string;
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
  priced_lines: PricedLine[]; signed_copy: { file_name: string; sha256: string; uploaded_by: string; uploaded_at: string } | null;
  author_email: string; decided_by: string | null; decided_at: string | null; decision_comment: string | null; created_at: string;
};
export type ApplicationStatus = "draft" | "submitted" | "certified" | "invoiced";
export type ApplicationLine = { item_id: number; code: string; description: string; item_amount: string; previous_certified: string; claimed_cumulative: string; claimed_this_period: string; certified_cumulative: string | null };
export type PaymentApplication = {
  id: number; reference: string; period_end: string; status: ApplicationStatus; currency: string; retention_percent: string; lines: ApplicationLine[];
  claimed_to_date: string; previous_certified: string; previous_retention: string; certified_to_date: string | null; retention_to_date: string | null; net_due: string | null;
  previous_advance_recovered: string; advance_recovered_to_date: string | null;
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
  compliance_override: string | null; compliance_override_by: string | null; payable_bill_id: number | null; can_bill: boolean; compliant?: boolean;
};
export type DocumentKind = "insurance" | "licence" | "safety_certificate" | "tax_clearance";
export type SubcontractorDocument = { id: number; kind: DocumentKind; reference: string; valid_until: string; valid: boolean; recorded_by: string };
export type ComplianceRow = { kind: DocumentKind; reference: string | null; valid_until: string | null; valid: boolean };
export type BudgetTransfer = {
  id: number; from_cost_code_id: number; from_cost_code: string; to_cost_code_id: number; to_cost_code: string; amount: string; reason: string;
  status: "submitted" | "approved" | "rejected"; requested_by: string; decided_by: string | null; decision_comment: string | null; created_at: string;
};
export type ForecastEntry = { id: number; previous: string | null; forecast_to_complete: string | null; recorded_by: string; recorded_at: string };
export type Subcontract = {
  id: number; reference: string; supplier_id: number; supplier_name: string; cost_code_id: number; cost_code: string; title: string; scope: string;
  value: string; currency: string; retention_percent: string; approved_to_date: string; remaining: string; status: "active" | "closed"; claims?: SubcontractClaim[];
  required_documents: DocumentKind[]; compliance?: ComplianceRow[]; compliant?: boolean;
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
export const documentKindLabels: Record<DocumentKind, string> = { insurance: "Insurance", licence: "Licence", safety_certificate: "Safety certificate", tax_clearance: "Tax clearance" };
export const transferStatusLabels: Record<BudgetTransfer["status"], string> = { submitted: "Awaiting decision", approved: "Approved", rejected: "Rejected" };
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

/** Days from today (YYYY-MM-DD) until a date; negative when it has passed. Calendar days in UTC, no time of day. */
export function daysUntil(date: string, today: string): number {
  return Math.round((Date.parse(`${date}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86_400_000);
}

/** Compliance badge text for a required document row. */
export function complianceText(row: ComplianceRow, today: string, warningDays = 30): string {
  if (!row.valid_until) return "missing";
  const days = daysUntil(row.valid_until, today);
  if (days < 0) return `expired ${row.valid_until}`;
  return days <= warningDays ? `expires ${row.valid_until}` : `valid to ${row.valid_until}`;
}

export type RfiStatus = "open" | "answered" | "closed";
export type Rfi = {
  id: number; reference: string; subject: string; question: string; addressed_to: string; due_date: string; overdue: boolean; status: RfiStatus;
  answer: string | null; answered_by: string | null; answered_on: string | null; raised_by: string; closed_by: string | null; can_edit: boolean; drawing_id: number | null; drawing_number: string | null;
};
export type PunchStatus = "open" | "ready_for_inspection" | "closed";
export type PunchItem = {
  id: number; reference: string; title: string; description: string; location: string; supplier_id: number | null; responsible: string; due_date: string | null;
  overdue: boolean; status: PunchStatus; defects_period: boolean; evidence: string | null; raised_by: string; closed_by: string | null; can_edit: boolean;
  drawing_id: number | null; drawing_number: string | null; pin_x: string | null; pin_y: string | null;
};
export type CrewSheet = { id: number; work_date: string; description: string; rows: { time_entry_id: number; user_id: number; user_email: string; task_id: number | null; minutes: number }[]; total_minutes: number; recorded_by: string };
export type CostSources = {
  cost_code_id: number | null; currency: string;
  time_by_task: { task_id: number | null; task_title: string; minutes: number; cost: string | null }[];
  expenses: { id: number; expense_date: string; description: string; submitter_email: string; amount: string }[];
  subcontracts: { id: number; reference: string; title: string; supplier_name: string; status: string; value: string; approved_to_date: string }[];
};
export type PortfolioRow = {
  project_id: number; project_title: string; client_title: string | null; status: string; currency: string; percent_complete: string | null; margin_warning: boolean;
  open_rfis: number; open_punch_items: number; practical_completion_date: string | null; contract: string; certified: string; backlog: string; forecast_cost: string;
  actual_cost: string; margin: string; retention_receivable: string; retention_payable: string; over_under_billing: string;
};
export type Portfolio = { projects: PortfolioRow[]; totals: (Omit<PortfolioRow, "project_id" | "project_title" | "client_title" | "status" | "percent_complete" | "margin_warning" | "open_rfis" | "open_punch_items" | "practical_completion_date">)[] };

export const rfiStatusLabels: Record<RfiStatus, string> = { open: "Awaiting answer", answered: "Answered", closed: "Closed" };
export const punchStatusLabels: Record<PunchStatus, string> = { open: "Open", ready_for_inspection: "Ready for inspection", closed: "Closed" };

/** Crew sheet rows typed in the form: hours as "8", "7.5" or "7:30"; blank rows dropped. Returns an error text when invalid. */
export function crewRows(rows: { user_id: string; hours: string; task_id: string }[]): { user_id: number; minutes: number; task_id?: number | null }[] | string {
  const result: { user_id: number; minutes: number; task_id?: number | null }[] = [];
  for (const row of rows) {
    if (!row.user_id && row.hours.trim() === "") continue;
    if (!row.user_id) return "Choose the worker for each row.";
    const minutes = hoursToMinutes(row.hours);
    if (minutes === null) return "Hours are like 8, 7.5 or 7:30, up to 24.";
    result.push({ user_id: Number(row.user_id), minutes, ...(row.task_id === "" ? {} : { task_id: row.task_id === "none" ? null : Number(row.task_id) }) });
  }
  return result.length ? result : "Add at least one worker.";
}

export function hoursToMinutes(text: string): number | null {
  const value = text.trim();
  const clock = /^(\d{1,2}):([0-5]\d)$/.exec(value);
  const decimal = /^(\d{1,2})(?:[.,](\d{1,2}))?$/.exec(value);
  let minutes: number | null = null;
  if (clock) minutes = Number(clock[1]) * 60 + Number(clock[2]);
  else if (decimal) minutes = Number(decimal[1]) * 60 + Math.round((Number((decimal[2] ?? "0").padEnd(2, "0")) * 60) / 100);
  return minutes !== null && minutes >= 1 && minutes <= 1440 ? minutes : null;
}

export type BondKind = "bid" | "performance" | "advance_payment" | "retention";
export type BondStatus = "held" | "returned" | "called";
export type ContractBond = { id: number; kind: BondKind; issuer: string; reference: string; amount: string; currency: string; issued_on: string; expires_on: string; status: BondStatus; closed_on: string | null; recorded_by: string };
export type CostCodeTemplate = { id: number; name: string; lines: { code: string; name: string }[]; updated_at: string };

export const bondKindLabels: Record<BondKind, string> = { bid: "Bid bond", performance: "Performance bond", advance_payment: "Advance payment guarantee", retention: "Retention bond" };
export const bondStatusLabels: Record<BondStatus, string> = { held: "Held", returned: "Returned", called: "Called" };

/** Expiry wording for a bond still held by the client; closed bonds have no expiry warning. */
export function bondExpiryText(bond: Pick<ContractBond, "status" | "expires_on">, today: string, warningDays = 30): { text: string; warn: boolean } {
  if (bond.status !== "held") return { text: "", warn: false };
  const days = daysUntil(bond.expires_on, today);
  if (days < 0) return { text: `Expired ${-days} day${days === -1 ? "" : "s"} ago`, warn: true };
  if (days === 0) return { text: "Expires today", warn: true };
  return { text: `Expires in ${days} day${days === 1 ? "" : "s"}`, warn: days <= warningDays };
}

/** Code and name pairs of the project's cost codes, for saving them as a company template. */
export function templateLines(codes: Pick<CostCode, "code" | "name">[]): { code: string; name: string }[] {
  return codes.map((code) => ({ code: code.code, name: code.name }));
}

export type PricedLine = { description: string; unit: string; quantity: string; rate: string; amount: string };
export type PricedLineRow = { description: string; unit: string; quantity: string; rate: string };

/** "12.5" as thousandths (12500); null unless a positive quantity with at most three decimals. */
export function parseQuantity(text: string): number | null {
  const match = /^(0|[1-9]\d{0,8})(?:\.(\d{1,3}))?$/.exec(text.trim());
  if (!match) return null;
  const milli = Number(match[1]) * 1000 + Number((match[2] ?? "").padEnd(3, "0"));
  return milli > 0 ? milli : null;
}

/**
 * Preview of one priced line (quantity × rate, half up on the magnitude, as the API rounds). Display only: the price
 * change of the change order always comes from the API.
 */
export function pricedLineAmount(quantity: string, rate: string): string | null {
  const milli = parseQuantity(quantity);
  const rateMinor = parseAmount(rate, true);
  if (milli === null || rateMinor === null) return null;
  const magnitude = (BigInt(milli) * BigInt(Math.abs(rateMinor)) + 500n) / 1000n;
  if (magnitude > BigInt(MAX_ABS_MINOR)) return null; // the API refuses it as too large
  const minor = Number(magnitude) * (rateMinor < 0 ? -1 : 1);
  return formatAmount(minor);
}

/** Priced line rows as the API payload, or a message naming the first invalid row. */
export function pricedLinesPayload(rows: PricedLineRow[]): PricedLineRow[] | string {
  const payload: PricedLineRow[] = [];
  for (const [index, row] of rows.entries()) {
    const line = { description: row.description.trim(), unit: row.unit.trim(), quantity: row.quantity.trim(), rate: row.rate.trim() };
    if (!line.description || !line.unit || parseQuantity(line.quantity) === null || parseAmount(line.rate, true) === null) {
      return `Priced line ${index + 1} needs a description, a unit, a positive quantity (up to three decimals) and a rate.`;
    }
    payload.push(line);
  }
  return payload;
}
