import { describe, expect, it } from "vitest";
import { amountForPercent, amountTone, claimLines, formatAmount, parseAmount, percentOfItem, subtractAmounts, sumAmounts, workforcePayload } from "./construction";

describe("construction amounts", () => {
  it("parses decimal strings into minor units", () => {
    expect(parseAmount("12")).toBe(1200);
    expect(parseAmount("12.5")).toBe(1250);
    expect(parseAmount(" 0.07 ")).toBe(7);
    expect(parseAmount("-1000.25", true)).toBe(-100025);
    expect(parseAmount("-0", true)).toBe(0);
    expect(parseAmount("10000000000.00")).toBe(1_000_000_000_000);
  });

  it("rejects malformed, negative or oversized amounts", () => {
    expect(parseAmount("-1")).toBeNull();
    expect(parseAmount("1.005")).toBeNull();
    expect(parseAmount("01")).toBeNull();
    expect(parseAmount("1,5")).toBeNull();
    expect(parseAmount("10000000000.01")).toBeNull();
  });

  it("formats signed minor units", () => {
    expect([0, 5, -5, -150, 123456].map(formatAmount)).toEqual(["0.00", "0.05", "-0.05", "-1.50", "1234.56"]);
  });

  it("adds and subtracts without floating-point drift", () => {
    expect(sumAmounts(["0.10", "0.20", "-0.05"])).toBe("0.25");
    expect(sumAmounts(["1", "x"])).toBeNull();
    expect(subtractAmounts("80000.00", "28000.00")).toBe("52000.00");
    expect(subtractAmounts("1", "bad")).toBeNull();
  });
});

describe("progress claims", () => {
  it("turns a percent complete into a cumulative amount, rounding half away from zero", () => {
    expect(amountForPercent("70000.00", "40")).toBe("28000.00");
    expect(amountForPercent("0.10", "5")).toBe("0.01");
    expect(amountForPercent("-1000.00", "37.5")).toBe("-375.00");
    expect(amountForPercent("100.00", "100.01")).toBeNull();
    expect(amountForPercent("100.00", "-5")).toBeNull();
    expect(amountForPercent("bad", "5")).toBeNull();
  });

  it("shows progress as a whole percent of the item", () => {
    expect(percentOfItem("28000.00", "70000.00")).toBe(40);
    expect(percentOfItem("-375.00", "-1000.00")).toBe(38);
    expect(percentOfItem("1.00", "0.00")).toBeNull();
  });

  it("sends only changed, non-blank claims", () => {
    const lines = [{ item_id: 1, previous_certified: "20000.00" }, { item_id: 2, previous_certified: "0.00" }, { item_id: 3, previous_certified: "5.00" }];
    expect(claimLines(lines, { 1: "20000.00", 2: " 1500.00 ", 3: "" })).toEqual([{ item_id: 2, claimed_cumulative: "1500.00" }]);
  });
});

describe("site diary workforce", () => {
  it("drops blank rows and validates headcounts", () => {
    expect(workforcePayload([{ trade: " Concrete ", company: "Co", headcount: "6" }, { trade: "", company: "", headcount: "" }])).toEqual([{ trade: "Concrete", company: "Co", headcount: 6 }]);
    expect(workforcePayload([{ trade: "", company: "Co", headcount: "2" }])).toBe("Each workforce row needs a trade.");
    expect(workforcePayload([{ trade: "Steel", company: "", headcount: "0" }])).toBe("Headcounts are whole numbers from 1 to 9999.");
    expect(workforcePayload([{ trade: "Steel", company: "", headcount: "2.5" }])).toBe("Headcounts are whole numbers from 1 to 9999.");
  });

  it("flags negative amounts", () => {
    expect(amountTone("-10.00")).toBe("bad");
    expect(amountTone("0.00")).toBe("neutral");
  });
});
