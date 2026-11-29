import { describe, expect, it } from "vitest";
import { deliveryState, parseOrigins, type OutboxEntry } from "./integration";

describe("channel integration helpers", () => {
  it("parses origins from lines or commas", () => {
    expect(parseOrigins("https://Shop.example.com/\nhttps://shop.example.com, http://localhost:5173 ")).toEqual(["https://shop.example.com", "http://localhost:5173"]);
    expect(parseOrigins("  ")).toEqual([]);
  });

  it("describes a delivery", () => {
    const base: OutboxEntry = { id: 1, delivery_id: "d", endpoint_id: 1, event: "order.paid", status: "pending", attempts: 0, next_attempt_at: "2026-11-29T14:05:00+00:00", last_status_code: null, last_error: null, created_at: "", delivered_at: null };
    expect(deliveryState(base)).toBe("Waiting to be sent");
    expect(deliveryState({ ...base, status: "failed", attempts: 2, last_status_code: 503 })).toBe("Retry 3 at 14:05 (HTTP 503)");
    expect(deliveryState({ ...base, status: "dead", attempts: 8 })).toBe("Gave up after 8 attempts");
    expect(deliveryState({ ...base, status: "delivered", attempts: 1, delivered_at: "2026-11-29T14:06:00+00:00" })).toBe("Delivered 2026-11-29 14:06");
  });
});
