import { describe, expect, it } from "vitest";
import { daysLeft, returnLines } from "./returns";

describe("returns", () => {
  it("counts the days left in the window", () => {
    expect(daysLeft("2026-12-12", "2026-11-29")).toBe(13);
    expect(daysLeft("2026-11-01", "2026-11-29")).toBe(-28);
  });

  it("builds return lines within what can be returned", () => {
    const skus = { 1: "MUG", 2: "CAP" };
    expect(returnLines({ 1: "1", 2: "" }, { 1: 2, 2: 1 }, skus)).toEqual([{ sku: "MUG", quantity: 1 }]);
    expect(returnLines({ 1: "3" }, { 1: 2 }, skus)).toBe("At most 2 × MUG can be returned.");
    expect(returnLines({ 1: "1.5" }, { 1: 2 }, skus)).toMatch(/At most/);
    expect(returnLines({ 1: "0" }, { 1: 2 }, skus)).toBe("Choose what comes back.");
  });
});
