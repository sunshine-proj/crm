import { parseAmount } from "./construction";

/** Promotion API shapes (GET /api/promotions) and the description shown in lists. */
export type PromotionKind = "percentage" | "fixed" | "free_shipping" | "buy_x_get_y";
export type Promotion = {
  id: number; code: string | null; name: string; kind: PromotionKind; automatic: boolean; percent: string | null; amount: string | null; currency: string | null;
  buy_quantity: number | null; get_quantity: number | null; minimum_order: string | null; product_ids: number[]; channel_id: number | null;
  valid_from: string | null; valid_until: string | null; usage_limit: number | null; per_customer_limit: number | null; times_used: number; active: boolean;
};

export const promotionKindLabels: Record<PromotionKind, string> = { percentage: "Percentage off", fixed: "Amount off", free_shipping: "Free shipping", buy_x_get_y: "Buy X get Y free" };

/** "10 % off · from 30.00 EUR · 3 of 100 used · until 2026-12-31". */
export function describePromotion(promotion: Promotion): string {
  const parts: string[] = [];
  if (promotion.kind === "percentage") parts.push(`${Number(promotion.percent)} % off`);
  if (promotion.kind === "fixed") parts.push(`${promotion.amount} ${promotion.currency} off`);
  if (promotion.kind === "free_shipping") parts.push("free shipping");
  if (promotion.kind === "buy_x_get_y") parts.push(`buy ${promotion.buy_quantity} get ${promotion.get_quantity} free`);
  if (promotion.minimum_order) parts.push(`from ${promotion.minimum_order} ${promotion.currency}`);
  parts.push(promotion.usage_limit ? `${promotion.times_used} of ${promotion.usage_limit} used` : `${promotion.times_used} used`);
  if (promotion.per_customer_limit) parts.push(`${promotion.per_customer_limit} per customer`);
  if (promotion.valid_until) parts.push(`until ${promotion.valid_until.slice(0, 10)}`);
  return parts.join(" · ");
}

export type PromotionForm = { name: string; code: string; kind: PromotionKind; percent: string; amount: string; currency: string; buy_quantity: string; get_quantity: string; minimum_order: string; product_ids: number[]; valid_from: string; valid_until: string; usage_limit: string; per_customer_limit: string; active: boolean };

/** Request body for POST/PUT /api/promotions, or a message naming the first problem. */
export function promotionPayload(form: PromotionForm): Record<string, unknown> | string {
  const whole = (value: string) => (value.trim() === "" ? null : /^\d+$/.test(value.trim()) && Number(value) > 0 ? Number(value) : undefined);
  if (!form.name.trim()) return "Name the promotion.";
  if (form.kind === "percentage" && (parseAmount(form.percent) === null || Number(form.percent) <= 0 || Number(form.percent) > 100)) return "The percentage is more than 0 and at most 100.";
  if (form.kind === "fixed" && parseAmount(form.amount) === null) return "Give the amount off.";
  if (form.minimum_order.trim() && parseAmount(form.minimum_order) === null) return "The minimum order is an amount.";
  const numbers = { buy_quantity: whole(form.buy_quantity), get_quantity: whole(form.get_quantity), usage_limit: whole(form.usage_limit), per_customer_limit: whole(form.per_customer_limit) };
  if (Object.values(numbers).includes(undefined)) return "Quantities and limits are positive whole numbers.";
  if (form.kind === "buy_x_get_y" && (!numbers.buy_quantity || !numbers.get_quantity || form.product_ids.length === 0)) return "Buy X get Y needs X, Y and the products it applies to.";
  return {
    name: form.name.trim(), code: form.code.trim() || null, kind: form.kind,
    percent: form.kind === "percentage" ? form.percent.trim() : null, amount: form.kind === "fixed" ? form.amount.trim() : null,
    currency: form.kind === "fixed" || form.minimum_order.trim() ? form.currency : null, minimum_order: form.minimum_order.trim() || null,
    product_ids: form.product_ids, valid_from: form.valid_from || null, valid_until: form.valid_until || null, active: form.active, ...numbers,
  };
}
