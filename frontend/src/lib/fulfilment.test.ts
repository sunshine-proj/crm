import { describe, expect, it } from "vitest";
import { overPacked, tally } from "./fulfilment";

describe("packing tally", () => {
  const lines = [{ product_id: 1, sku: "MUG", description: "Mug", quantity: 2, barcode: "4006381333931" }, { product_id: 2, sku: "CAP", description: "Cap", quantity: 1, barcode: null }];

  it("counts scans by barcode or SKU", () => {
    const result = tally(lines, ["4006381333931", " MUG ", "CAP"]);
    expect(result.lines.map((line) => line.scanned)).toEqual([2, 1]);
    expect([result.complete, result.units, result.unknown]).toEqual([true, 3, []]);
  });

  it("reports unknown codes, incomplete and over-packed parcels", () => {
    const result = tally(lines, ["MUG", "mug", "MUG", "MUG"]);
    expect(result.unknown).toEqual(["mug"]);
    expect(result.complete).toBe(false);
    expect(overPacked(result)?.sku).toBe("MUG");
    expect(overPacked(tally(lines, ["MUG"]))).toBeNull();
    expect(tally([], []).complete).toBe(false);
  });
});
