import { describe, expect, it } from "vitest";
import { decimalMinor, formatMinor, giftCardCode, refundableMinor } from "./payments";

describe("payment helpers", () => {
  it("works out what can still be refunded, less refunds waiting for approval", () => {
    expect(refundableMinor({ captured: "80.00", refunded: "20.00", refunds: [] })).toBe(6000);
    expect(refundableMinor({ captured: "80.00", refunded: "20.00", refunds: [{ status: "pending_approval", amount: "50.00" } as never, { status: "completed", amount: "20.00" } as never] })).toBe(1000);
    expect(refundableMinor({ captured: "80.00", refunded: "80.00", refunds: [] })).toBe(0);
    expect(refundableMinor({ captured: "x", refunded: "0.00", refunds: [] })).toBeNull();
  });

  it("formats signed minor units without floats", () => {
    expect(formatMinor(-1730)).toBe("-17.30");
    expect(formatMinor(5)).toBe("0.05");
    expect(formatMinor(123456)).toBe("1234.56");
  });
});

describe("gift card helpers", () => {
  it("reads decimal strings as minor units without floats", () => {
    expect(decimalMinor("0.29")).toBe(29);
    expect(decimalMinor("-17.30")).toBe(-1730);
    expect(decimalMinor("12.3")).toBeNull();
  });

  it("normalises a typed gift card code and rejects impossible ones", () => {
    expect(giftCardCode("abcd efgh-jkmn pqrs")).toBe("ABCD-EFGH-JKMN-PQRS");
    expect(giftCardCode("ABCD-EFGH-JKMN-PQR")).toBeNull();
    expect(giftCardCode("ABCD-EFGH-JKMN-PQRO")).toBeNull();
    expect(giftCardCode("1BCD-EFGH-JKMN-PQRS")).toBeNull();
  });
});
