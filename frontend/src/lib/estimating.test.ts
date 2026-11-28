import { describe, expect, it } from "vitest";
import { buildUpPayload, isPercent, isQuantity } from "./estimating";

describe("estimating input", () => {
  it("accepts quantities with three decimals up to 100000", () => {
    expect(isQuantity("12.5")).toBe(true);
    expect(isQuantity("0.001")).toBe(true);
    expect(isQuantity("100000")).toBe(true);
    expect(isQuantity("100000.001")).toBe(false);
    expect(isQuantity("1.0005")).toBe(false);
    expect(isQuantity("-1")).toBe(false);
  });

  it("accepts percentages up to 100 with two decimals", () => {
    expect(isPercent("8")).toBe(true);
    expect(isPercent("12.75")).toBe(true);
    expect(isPercent("100")).toBe(true);
    expect(isPercent("100.01")).toBe(false);
    expect(isPercent("5.125")).toBe(false);
  });

  it("builds the build-up payload and reports incomplete rows", () => {
    expect(buildUpPayload([{ resource_id: "3", quantity_per_unit: "1.5" }, { resource_id: "", quantity_per_unit: "" }])).toEqual([{ resource_id: 3, quantity_per_unit: "1.5" }]);
    expect(buildUpPayload([{ resource_id: "", quantity_per_unit: "2" }])).toBe("Choose a resource for each build-up line.");
    expect(buildUpPayload([{ resource_id: "3", quantity_per_unit: "0" }])).toBe("Quantity per unit is a number from 0.001 with at most three decimals.");
  });
});
