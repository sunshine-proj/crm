/** Payment API shapes (GET /api/payments/...). Amounts are decimal strings from the API. */

export type PaymentStatus = "requires_payment" | "authorized" | "captured" | "failed" | "cancelled" | "refunded" | "disputed";
export type Refund = { id: number; payment_id: number; order_id: number; external_order_id: string; amount: string; currency: string; reason: string; status: "pending_approval" | "completed" | "failed" | "rejected"; requested_by: string; decided_by: string | null; reference: string | null; failure: string | null; created_at: string; completed_at: string | null };
export type OrderPayment = { id: number; provider: "stripe" | "bank_transfer" | "cash_on_delivery" | "external" | "gift_card"; reference: string; status: PaymentStatus; method: string | null; amount: string; captured: string; refunded: string; fee: string; currency: string; failure: string | null; settled: boolean; captured_at: string | null; refunds: Refund[] };
export type OrderPayments = { order_id: number; methods: string[]; payments: OrderPayment[]; disputes: { id: number; amount: string; reason: string; status: string }[] };
export type Payout = { id: number; reference: string; amount: string; currency: string; arrival_date: string; fees: string; charges: string; refunds: string; chargebacks: string; adjustments: string; matched: boolean; bank_line_id: number | null };

export const providerLabels: Record<OrderPayment["provider"], string> = { stripe: "Card (Stripe)", bank_transfer: "Bank transfer", cash_on_delivery: "Cash on delivery", external: "Paid on the channel", gift_card: "Gift card" };
export const paymentStatusLabels: Record<PaymentStatus, string> = { requires_payment: "Waiting for the customer", authorized: "Authorized, captured on shipment", captured: "Paid", failed: "Failed", cancelled: "Cancelled", refunded: "Refunded", disputed: "Chargeback open" };

/** What can still be refunded on a payment, in minor units, from its decimal strings; null if unreadable. */
export function refundableMinor(payment: Pick<OrderPayment, "captured" | "refunded" | "refunds">): number | null {
  const minor = decimalMinor;
  const captured = minor(payment.captured);
  const refunded = minor(payment.refunded);
  if (captured === null || refunded === null) return null;
  const waiting = payment.refunds.filter((refund) => refund.status === "pending_approval").reduce((sum, refund) => sum + (minor(refund.amount) ?? 0), 0);
  return Math.max(0, captured - refunded - waiting);
}

/** "12.34" or "-0.50" as integer minor units, without floats; null if it is not such a decimal. */
export function decimalMinor(value: string): number | null {
  const match = /^(-?)(\d+)\.(\d{2})$/.exec(value);
  if (!match) return null;
  const minor = Number(match[2]) * 100 + Number(match[3]);
  return match[1] === "-" ? -minor : minor;
}

export type GiftCardStatus = "active" | "disabled" | "expired" | "voided";
export type GiftCardTransaction = { id: number; type: "issue" | "redeem" | "refund" | "expire" | "void"; amount: string; balance_after: string; note: string; actor: string; order_id: number | null; created_at: string };
export type GiftCard = { id: number; last4: string; currency: string; value: string; balance: string; status: GiftCardStatus; origin: "order" | "manual"; reference: string | null; order_id: number | null; external_order_id: string | null; expires_on: string | null; created_by: string; created_at: string; transactions?: GiftCardTransaction[]; code?: string };
export type GiftCardLiability = { currency: string; cards_with_balance: number; outstanding: string; sold_not_invoiced: string; cancelled_not_credited: string; spent_not_settled: string; expected_ledger: string; ledger: string | null; difference: string | null };

export const giftCardStatusLabels: Record<GiftCardStatus, string> = { active: "Active", disabled: "Blocked", expired: "Expired", voided: "Cancelled" };
export const giftCardTransactionLabels: Record<GiftCardTransaction["type"], string> = { issue: "Issued", redeem: "Spent", refund: "Refunded to the card", expire: "Expired", void: "Cancelled" };

/** A gift card code as typed (any case, spaces or dashes) in the API's form ABCD-EFGH-JKLM-NPQR; null if it cannot be one. */
export function giftCardCode(input: string): string | null {
  const plain = input.toUpperCase().replace(/[\s-]+/g, "");
  return /^[2-9A-HJ-NP-Z]{16}$/.test(plain) ? (plain.match(/.{4}/g) ?? []).join("-") : null;
}

export function formatMinor(minor: number): string {
  const sign = minor < 0 ? "-" : "";
  const absolute = Math.abs(minor);
  return `${sign}${Math.floor(absolute / 100)}.${String(absolute % 100).padStart(2, "0")}`;
}
