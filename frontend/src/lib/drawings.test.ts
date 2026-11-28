import { describe, expect, it } from "vitest";
import { fileSize, outcomesFor } from "./drawings";

describe("drawings helpers", () => {
  it("formats file sizes", () => {
    expect([fileSize(512), fileSize(2048), fileSize(3 * 1024 * 1024)]).toEqual(["512 B", "2 KB", "3.0 MB"]);
  });

  it("offers the outcomes that fit the approval", () => {
    expect(outcomesFor("inspection")).toEqual(["passed", "failed", "withdrawn"]);
    expect(outcomesFor("building_permit")).toEqual(["granted", "refused", "withdrawn"]);
  });
});
