import { describe, expect, it } from "vitest";
import { hasProfile, orderSections, sectionLabel, term, type ProfileExperience } from "./modules";
import { planSummary, type ProfilePlan } from "./profiles";

const empty: ProfilePlan = { active: true, modules_on: [], modules_off: [], kept_on: [], settings: [], settings_kept: [] };

describe("business profiles", () => {
  it("describes what switching on changes", () => {
    expect(planSummary({
      ...empty,
      modules_on: [{ key: "construction", label: "Construction" }, { key: "planning", label: "Planning" }],
      settings: [{ module: "time_tracking", name: "missing_time_reminders", label: "Missing time reminders", from: true, to: false }],
      settings_kept: [{ module: "project_operations", name: "budget_warning_percent", label: "Budget warning", value: 70, profile_value: 90 }],
    })).toEqual([
      "Turns on Construction, Planning.",
      'Sets "Missing time reminders" from on to off.',
      'Keeps "Budget warning" at 70, which an administrator chose (the profile suggests 90).',
    ]);
    expect(planSummary(empty)).toEqual(["All of its modules are already on; only the profile is recorded."]);
  });

  it("describes what switching off changes and keeps", () => {
    expect(planSummary({ ...empty, active: false, modules_off: [{ key: "planning", label: "Planning" }], kept_on: [{ key: "projects", label: "Projects" }] })).toEqual([
      "Turns off Planning. Their data is kept.",
      "Keeps Projects on, because something else still uses them or an administrator turned them on.",
    ]);
    expect(planSummary({ ...empty, active: false })).toEqual(["Turns nothing off; only the profile is recorded."]);
  });

  it("treats unknown profile state as off", () => {
    expect(hasProfile("construction", null)).toBe(false);
    expect(hasProfile("construction", ["services", "construction"])).toBe(true);
    expect(hasProfile("wholesale", ["construction"])).toBe(false);
  });
});

describe("profile experience", () => {
  const wholesale: ProfileExperience = { sections: ["Sales", "Inventory", "Construction"], terms: { clients: "Customers", client: "Customer" }, dashboard: { headline: "h", metrics: [] } };

  it("puts the profile sections first, keeping the dashboard first and settings last", () => {
    const visible = ["Dashboard", "Clients", "Projects", "Sales", "Inventory", "Invoices", "Settings"];
    expect(orderSections(visible, wholesale)).toEqual(["Dashboard", "Sales", "Inventory", "Clients", "Projects", "Invoices", "Settings"]);
    expect(orderSections(visible, null)).toEqual(visible);
    expect(orderSections(["Clients"], wholesale)).toEqual(["Clients"]);
  });

  it("uses the profile wording for labels and the default otherwise", () => {
    expect(sectionLabel("Clients", wholesale)).toBe("Customers");
    expect(sectionLabel("Deals", wholesale)).toBe("Deals");
    expect(sectionLabel("Inventory", wholesale)).toBe("Inventory");
    expect(term("client", wholesale)).toBe("Customer");
    expect(term("clients", null)).toBe("Clients");
  });
});
