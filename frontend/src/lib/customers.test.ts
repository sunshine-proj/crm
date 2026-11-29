import { describe, expect, it } from "vitest";
import { addressPayload, blankAddress, formatAddress } from "./customers";

describe("customer addresses", () => {
  const address = { ...blankAddress(), name: " Ann ", line1: "Rue Neuve 5", postal_code: "1000", city: "Brussels", country: "be" };

  it("builds the API payload without blank optional parts", () => {
    expect(addressPayload(address)).toEqual({ name: "Ann", line1: "Rue Neuve 5", postal_code: "1000", city: "Brussels", country: "BE" });
  });

  it("names the first missing part and checks the country code", () => {
    expect(addressPayload({ ...address, line1: " " })).toBe("The address needs a street.");
    expect(addressPayload({ ...address, country: "Belgium" })).toMatch(/two-letter/);
  });

  it("formats an address like a label", () => {
    expect(formatAddress({ ...address, company: "Acme", region: null })).toBe(" Ann \nAcme\nRue Neuve 5\n1000 Brussels\nbe");
  });
});
