import { describe, expect, it } from "vitest";
import { attributeLabel, parseValues, positiveWhole, skuPart, variantMatrix } from "./catalog";

describe("variant matrix", () => {
  it("builds every combination with SKUs from the prefix and values", () => {
    expect(variantMatrix("tee", { size: ["S", "M"], colour: ["Red", "Sky blue"] })).toEqual([
      { sku: "TEE-S-RED", attributes: { size: "S", colour: "Red" } },
      { sku: "TEE-S-SKYBLUE", attributes: { size: "S", colour: "Sky blue" } },
      { sku: "TEE-M-RED", attributes: { size: "M", colour: "Red" } },
      { sku: "TEE-M-SKYBLUE", attributes: { size: "M", colour: "Sky blue" } },
    ]);
  });

  it("leaves out combinations that exist and explains what is missing", () => {
    expect(variantMatrix("TEE", { size: ["S", "M"] }, [{ size: "s" }])).toEqual([{ sku: "TEE-M", attributes: { size: "M" } }]);
    expect(variantMatrix("TEE", { size: ["S"] }, [{ size: "S" }])).toBe("All these variants exist already.");
    expect(variantMatrix("", { size: ["S"] })).toMatch(/SKU prefix/);
    expect(variantMatrix("TEE", {})).toMatch(/no attributes/);
    expect(variantMatrix("TEE", { size: [] })).toBe("Give at least one value for size.");
    expect(variantMatrix("TEE", { size: ["X-L", "XL"] })).toMatch(/both get SKU TEE-XL/);
    expect(variantMatrix("TEE", { a: Array.from({ length: 15 }, (_, i) => `${i}`), b: Array.from({ length: 15 }, (_, i) => `${i}`) })).toMatch(/225 variants/);
  });

  it("strips accents and symbols from SKU parts", () => {
    expect(skuPart("Crème brûlée")).toBe("CREMEBRULEE");
    expect(skuPart("½ size")).toBe("12SIZE");
  });
});

describe("catalog helpers", () => {
  it("parses comma-separated values without blanks or repeats", () => {
    expect(parseValues(" S, M ,, s, L ")).toEqual(["S", "M", "L"]);
  });

  it("labels attribute values in attribute order", () => {
    expect(attributeLabel({ colour: "Red", size: "S" }, ["size", "colour"])).toBe("S / Red");
  });

  it("reads optional positive whole numbers", () => {
    expect(positiveWhole("")).toBeNull();
    expect(positiveWhole(" 180 ")).toBe(180);
    expect(positiveWhole("0")).toBeUndefined();
    expect(positiveWhole("1.5")).toBeUndefined();
  });
});
