import { describe, expect, it } from "vitest";
import { isHours, machineWarnings, type Machine } from "./equipment";

describe("equipment helpers", () => {
  it("accepts operating hours with one decimal up to a day", () => {
    expect(isHours("7.5")).toBe(true);
    expect(isHours("24")).toBe(true);
    expect(isHours("24.1")).toBe(false);
    expect(isHours("0")).toBe(false);
    expect(isHours("7.25")).toBe(false);
    expect(isHours("1200.5", 1_000_000)).toBe(true);
  });

  it("lists warnings, most urgent first", () => {
    const machine = { inspection_expired: true, inspection_valid_until: "2026-11-01", hire_overrun: true, planned_off_hire_date: "2026-11-20", service_due: true, next_service_date: "2026-11-25" } as Machine;
    expect(machineWarnings(machine)).toEqual(["inspection expired 2026-11-01", "still on hire after 2026-11-20", "service due 2026-11-25"]);
    expect(machineWarnings({ ...machine, inspection_expired: false, hire_overrun: false, service_due: false })).toEqual([]);
  });
});
