import { describe, expect, it } from "vitest";
import { describePromotion, promotionPayload, type Promotion, type PromotionForm } from "./promotions";

const base: Promotion = { id: 1, code: "WELCOME", name: "Welcome", kind: "percentage", automatic: false, percent: "10.00", amount: null, currency: null, buy_quantity: null, get_quantity: null, minimum_order: null, product_ids: [], channel_id: null, valid_from: null, valid_until: null, usage_limit: null, per_customer_limit: null, times_used: 3, active: true };
const form: PromotionForm = { name: "Welcome", code: "", kind: "percentage", percent: "10", amount: "", currency: "EUR", buy_quantity: "", get_quantity: "", minimum_order: "", product_ids: [], valid_from: "", valid_until: "", usage_limit: "", per_customer_limit: "", active: true };

describe("promotions", () => {
  it("describes the terms in one line", () => {
    expect(describePromotion(base)).toBe("10 % off · 3 used");
    expect(describePromotion({ ...base, kind: "free_shipping", minimum_order: "30.00", currency: "EUR", usage_limit: 100, per_customer_limit: 1, valid_until: "2026-12-31T00:00:00+00:00" })).toBe("free shipping · from 30.00 EUR · 3 of 100 used · 1 per customer · until 2026-12-31");
    expect(describePromotion({ ...base, kind: "buy_x_get_y", buy_quantity: 2, get_quantity: 1 })).toBe("buy 2 get 1 free · 3 used");
  });

  it("builds the request and names problems", () => {
    expect(promotionPayload(form)).toMatchObject({ name: "Welcome", code: null, percent: "10", currency: null, usage_limit: null });
    expect(promotionPayload({ ...form, percent: "150" })).toMatch(/at most 100/);
    expect(promotionPayload({ ...form, kind: "fixed", amount: "5.00" })).toMatchObject({ amount: "5.00", currency: "EUR", percent: null });
    expect(promotionPayload({ ...form, usage_limit: "0" })).toMatch(/positive whole/);
    expect(promotionPayload({ ...form, kind: "buy_x_get_y", buy_quantity: "2", get_quantity: "1" })).toMatch(/products/);
    expect(promotionPayload({ ...form, name: " " })).toBe("Name the promotion.");
  });
});
