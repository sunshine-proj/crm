import { describe, expect, it } from "vitest";
import { importLines, orderState, parseSafetyStock } from "./ecommerce";

describe("online order queue", () => {
  const base = { status: "open" as const, payment_status: "pending" as const, fulfilment: "open" as const, waiting_for_stock: false };

  it("names the next step of an order", () => {
    expect(orderState(base)).toEqual({ label: "Awaiting payment", tone: "warn" });
    expect(orderState({ ...base, payment_status: "paid" })).toEqual({ label: "Ready to ship", tone: "ok" });
    expect(orderState({ ...base, payment_status: "paid", waiting_for_stock: true })).toEqual({ label: "Waiting for stock", tone: "bad" });
    expect(orderState({ ...base, payment_status: "paid", fulfilment: "partially_shipped" }).label).toBe("Partly shipped");
    expect(orderState({ ...base, fulfilment: "shipped" })).toEqual({ label: "Shipped, awaiting payment", tone: "warn" });
    expect(orderState({ ...base, payment_status: "paid", fulfilment: "invoiced" })).toEqual({ label: "Shipped, delivery to confirm", tone: "ok" });
    expect(orderState({ ...base, payment_status: "paid", fulfilment: "shipped", delivered_at: "2026-11-29T09:30:00+01:00" })).toEqual({ label: "Delivered", tone: "ok" });
    expect(orderState({ ...base, status: "cancelled", fulfilment: "cancelled" })).toEqual({ label: "Cancelled", tone: "neutral" });
  });

  it("waits for payment, not stock, while stock is held back until payment", () => {
    expect(orderState({ ...base, waiting_for_stock: true, stock_on_payment: true })).toEqual({ label: "Awaiting payment", tone: "warn" });
    expect(orderState({ ...base, waiting_for_stock: true, stock_on_payment: false })).toEqual({ label: "Waiting for stock", tone: "bad" });
    expect(orderState({ ...base, payment_status: "paid", waiting_for_stock: true, stock_on_payment: true }).label).toBe("Waiting for stock");
  });
});

describe("manual order import", () => {
  it("builds import lines and leaves out blank prices", () => {
    expect(importLines([{ sku: " MUG-1 ", quantity: "3", unit_price: "" }, { sku: "CAP-1", quantity: "1", unit_price: "15.00" }])).toEqual([{ sku: "MUG-1", quantity: 3 }, { sku: "CAP-1", quantity: 1, unit_price: "15.00" }]);
  });

  it("names the first invalid row", () => {
    expect(importLines([])).toBe("Add at least one line.");
    expect(importLines([{ sku: "", quantity: "1", unit_price: "" }])).toMatch(/^Line 1 /);
    expect(importLines([{ sku: "A", quantity: "1.5", unit_price: "" }])).toMatch(/^Line 1 /);
    expect(importLines([{ sku: "A", quantity: "1", unit_price: "1.234" }])).toMatch(/^Line 1: the unit price/);
    expect(importLines([{ sku: "A", quantity: "1", unit_price: "" }, { sku: "a", quantity: "2", unit_price: "" }])).toMatch(/^Line 2 repeats/);
  });
});

describe("safety stock", () => {
  it("reads blank as none and refuses anything but a whole number", () => {
    expect(parseSafetyStock("")).toBe(0);
    expect(parseSafetyStock(" 3 ")).toBe(3);
    expect(parseSafetyStock("1000000")).toBe(1000000);
    expect(parseSafetyStock("1000001")).toBeNull();
    expect(parseSafetyStock("-1")).toBeNull();
    expect(parseSafetyStock("1.5")).toBeNull();
  });
});
