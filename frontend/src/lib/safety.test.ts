import { describe, expect, it } from "vitest";
import { attendeeList } from "./safety";

describe("toolbox talk attendees", () => {
  it("splits on lines and commas and drops blanks and duplicates", () => {
    expect(attendeeList("A. Worker, B. Worker\nA. Worker\n\n C. Worker ")).toEqual(["A. Worker", "B. Worker", "C. Worker"]);
    expect(attendeeList("  ")).toEqual([]);
  });
});
