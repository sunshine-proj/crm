import { describe, expect, it } from "vitest";
import { amountForPercent, amountTone, bondExpiryText, parseQuantity, pricedLineAmount, pricedLinesPayload, templateLines, claimLines, complianceText, crewRows, daysUntil, hoursToMinutes, formatAmount, parseAmount, percentOfItem, subtractAmounts, sumAmounts, workforcePayload } from "./construction";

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

describe("subcontractor compliance", () => {
  it("counts calendar days and describes each required document", () => {
    expect(daysUntil("2026-12-01", "2026-11-28")).toBe(3);
    expect(daysUntil("2026-11-27", "2026-11-28")).toBe(-1);
    expect(complianceText({ kind: "insurance", reference: null, valid_until: null, valid: false }, "2026-11-28")).toBe("missing");
    expect(complianceText({ kind: "insurance", reference: "P", valid_until: "2026-11-01", valid: false }, "2026-11-28")).toBe("expired 2026-11-01");
    expect(complianceText({ kind: "insurance", reference: "P", valid_until: "2026-12-10", valid: true }, "2026-11-28")).toBe("expires 2026-12-10");
    expect(complianceText({ kind: "insurance", reference: "P", valid_until: "2027-06-30", valid: true }, "2026-11-28")).toBe("valid to 2027-06-30");
  });
});

describe("crew sheet rows", () => {
  it("parses hours as decimals or clock time", () => {
    expect(hoursToMinutes("8")).toBe(480);
    expect(hoursToMinutes("7.5")).toBe(450);
    expect(hoursToMinutes("7,25")).toBe(435);
    expect(hoursToMinutes("7:30")).toBe(450);
    expect(hoursToMinutes("0")).toBeNull();
    expect(hoursToMinutes("25")).toBeNull();
    expect(hoursToMinutes("7:75")).toBeNull();
  });

  it("builds the payload and keeps the row's task choice", () => {
    expect(crewRows([{ user_id: "3", hours: "8", task_id: "" }, { user_id: "", hours: "", task_id: "" }, { user_id: "4", hours: "4", task_id: "none" }, { user_id: "5", hours: "2", task_id: "9" }])).toEqual([
      { user_id: 3, minutes: 480 },
      { user_id: 4, minutes: 240, task_id: null },
      { user_id: 5, minutes: 120, task_id: 9 },
    ]);
    expect(crewRows([{ user_id: "", hours: "8", task_id: "" }])).toBe("Choose the worker for each row.");
    expect(crewRows([{ user_id: "3", hours: "x", task_id: "" }])).toBe("Hours are like 8, 7.5 or 7:30, up to 24.");
    expect(crewRows([])).toBe("Add at least one worker.");
  });
});

describe("contract bonds and cost code templates", () => {
  it("warns about held bonds near or past expiry only", () => {
    expect(bondExpiryText({ status: "held", expires_on: "2026-12-31" }, "2026-11-28")).toEqual({ text: "Expires in 33 days", warn: false });
    expect(bondExpiryText({ status: "held", expires_on: "2026-12-10" }, "2026-11-28")).toEqual({ text: "Expires in 12 days", warn: true });
    expect(bondExpiryText({ status: "held", expires_on: "2026-11-29" }, "2026-11-28")).toEqual({ text: "Expires in 1 day", warn: true });
    expect(bondExpiryText({ status: "held", expires_on: "2026-11-28" }, "2026-11-28")).toEqual({ text: "Expires today", warn: true });
    expect(bondExpiryText({ status: "held", expires_on: "2026-11-27" }, "2026-11-28")).toEqual({ text: "Expired 1 day ago", warn: true });
    expect(bondExpiryText({ status: "returned", expires_on: "2026-11-01" }, "2026-11-28")).toEqual({ text: "", warn: false });
  });

  it("keeps only code and name when saving cost codes as a template", () => {
    expect(templateLines([{ code: "01", name: "Groundworks", budget: "10.00" } as never])).toEqual([{ code: "01", name: "Groundworks" }]);
  });
});

describe("priced change order lines", () => {
  it("parses positive quantities in thousandths", () => {
    expect(parseQuantity("12.5")).toBe(12500);
    expect(parseQuantity("3.333")).toBe(3333);
    expect(parseQuantity("0")).toBeNull();
    expect(parseQuantity("1.2345")).toBeNull();
    expect(parseQuantity("-1")).toBeNull();
  });

  it("previews quantity × rate rounded half up on the magnitude, like the API", () => {
    expect(pricedLineAmount("12.5", "180.00")).toBe("2250.00");
    expect(pricedLineAmount("3.333", "-15.50")).toBe("-51.66");
    expect(pricedLineAmount("0.005", "1.00")).toBe("0.01");
    expect(pricedLineAmount("1000", "9999999.99")).toBe("9999999990.00");
    expect(pricedLineAmount("999999999.999", "9999999999.99")).toBeNull();
    expect(pricedLineAmount("x", "1.00")).toBeNull();
  });

  it("builds the payload or names the first invalid row", () => {
    expect(pricedLinesPayload([{ description: " Footing ", unit: "m3", quantity: "2", rate: "10" }])).toEqual([{ description: "Footing", unit: "m3", quantity: "2", rate: "10" }]);
    expect(pricedLinesPayload([{ description: "A", unit: "m", quantity: "1", rate: "1" }, { description: "B", unit: "", quantity: "1", rate: "1" }])).toMatch(/^Priced line 2 /);
  });
});
