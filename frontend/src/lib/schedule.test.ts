import { describe, expect, it } from "vitest";
import { bar, dayIndex, mondayOf } from "./schedule";

describe("planning helpers", () => {
  it("counts calendar days", () => {
    expect(dayIndex("2026-12-10", "2026-12-01")).toBe(9);
    expect(dayIndex("2026-11-30", "2026-12-01")).toBe(-1);
  });

  it("places Gantt bars as a share of the chart", () => {
    expect(bar("2026-12-01", "2026-12-05", "2026-12-01", "2026-12-10")).toEqual({ left: 0, width: 50 });
    expect(bar("2026-12-06", "2026-12-06", "2026-12-01", "2026-12-10")).toEqual({ left: 50, width: 10 });
    expect(bar("2026-11-20", "2026-12-20", "2026-12-01", "2026-12-10")).toEqual({ left: 0, width: 100 });
  });

  it("finds the Monday of a week", () => {
    expect(mondayOf("2026-12-02")).toBe("2026-11-30");
    expect(mondayOf("2026-11-30")).toBe("2026-11-30");
    expect(mondayOf("2026-12-06")).toBe("2026-11-30");
  });
});
