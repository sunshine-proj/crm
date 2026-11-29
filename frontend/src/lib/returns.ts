/** Return (RMA) API shapes and helpers. */

export type ReturnReason = "damaged" | "defective" | "wrong_item" | "not_as_described" | "changed_mind" | "withdrawal" | "other";
export type ReturnStatus = "requested" | "approved" | "received" | "refund_pending" | "refunded" | "exchanged" | "rejected";
export type ReturnLine = { product_id: number; sku: string; description: string; quantity: number; received?: number; condition?: "sellable" | "damaged" };
export type ReturnRequest = {
  id: number; number: string; order_id: number; external_order_id: string; reason: ReturnReason; note: string; resolution: "refund" | "exchange"; refund_shipping: boolean;
  status: ReturnStatus; lines: ReturnLine[]; window_ends_on: string; window_override: string | null; requested_by: string; decided_by: string | null; currency: string;
  refund_due: string | null; refund: { amount: string; status: string | null } | null; credit_note: { id: number; number: string } | null; replacement_order_id: number | null; created_at: string;
};

export const reasonLabels: Record<ReturnReason, string> = { damaged: "Arrived damaged", defective: "Defective", wrong_item: "Wrong item", not_as_described: "Not as described", changed_mind: "Changed mind", withdrawal: "Withdrawal (14 days)", other: "Other" };
export const returnStatusLabels: Record<ReturnStatus, string> = { requested: "Asked for", approved: "Approved, waiting for the parcel", received: "Received", refund_pending: "Refund waits for finance", refunded: "Refunded", exchanged: "Exchanged", rejected: "Rejected" };

/** Days left in the return window on a given day (negative once it has ended). */
export function daysLeft(windowEndsOn: string, today: string): number {
  return Math.round((Date.parse(`${windowEndsOn}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86_400_000);
}

/** Lines for a return request: positive whole quantities within what can still be returned. */
export function returnLines(wanted: Record<number, string>, returnable: Record<string, number>, skus: Record<number, string>): { sku: string; quantity: number }[] | string {
  const lines: { sku: string; quantity: number }[] = [];
  for (const [productId, text] of Object.entries(wanted)) {
    if (text.trim() === "" || text.trim() === "0") continue;
    const quantity = Number(text);
    const limit = returnable[productId] ?? 0;
    if (!/^\d+$/.test(text.trim()) || quantity > limit) return `At most ${limit} × ${skus[Number(productId)] ?? productId} can be returned.`;
    lines.push({ sku: skus[Number(productId)] ?? String(productId), quantity });
  }
  return lines.length ? lines : "Choose what comes back.";
}
