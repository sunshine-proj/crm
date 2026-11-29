/** Catalog API shapes (GET /api/ecommerce/catalog/...) and helpers for the catalog screen. Amounts are decimal strings. */

export type ProductKind = "physical" | "digital" | "bundle" | "gift_card";
export type Category = { id: number; code: string; name: string; parent_id: number | null; path: string; position: number };
export type CatalogImage = { id: number; alt_text: string; mime_type: string; size_bytes: number; position: number; sha256: string };
export type Component = { product_id: number; sku: string; name: string; quantity: number };
export type CatalogProduct = {
  id: number; sku: string; name: string; kind: ProductKind; active: boolean; currency: string; unit_price: string;
  barcode: string | null; catalog_item_id: number | null; attributes: Record<string, string>;
  weight_grams: number | null; length_mm: number | null; width_mm: number | null; height_mm: number | null;
  hs_code: string | null; origin_country: string | null; components: Component[];
};
export type CatalogItem = {
  id: number; code: string; name: string; description: string; category: Category | null; attributes: string[]; active: boolean;
  updated_at: string; images: CatalogImage[]; variants: CatalogProduct[];
};

export const kindLabels: Record<ProductKind, string> = { physical: "Physical", digital: "Digital (no stock, no shipping)", bundle: "Bundle (ships its components)", gift_card: "Gift card (sold at its value, without VAT, in an order of its own)" };

/** "S, M , L" → ["S", "M", "L"], without blanks or repeats (case-insensitive). */
export function parseValues(text: string): string[] {
  const values: string[] = [];
  for (const part of text.split(",")) {
    const value = part.trim();
    if (value && !values.some((known) => known.toLowerCase() === value.toLowerCase())) values.push(value);
  }
  return values;
}

/** SKU part of an attribute value: upper case letters and digits, other characters dropped. */
export function skuPart(value: string): string {
  return value.normalize("NFKD").replace(/[^\p{L}\p{N}]/gu, "").toUpperCase().replace(/[^A-Z0-9]/g, "");
}

export type MatrixVariant = { sku: string; attributes: Record<string, string> };

/**
 * Every combination of the attribute values, in attribute order, with SKUs built from the prefix and the values
 * (TEE-S-RED). Combinations that already exist are left out. Returns a message when there is nothing to build.
 */
export function variantMatrix(prefix: string, values: Record<string, string[]>, existing: Record<string, string>[] = []): MatrixVariant[] | string {
  const base = prefix.trim().toUpperCase();
  if (!/^[A-Z0-9][A-Z0-9_-]*$/.test(base)) return "Give a SKU prefix of letters, digits, dashes or underscores.";
  const names = Object.keys(values);
  if (names.length === 0) return "This catalog item has no attributes; add products to it one by one.";
  for (const name of names) if ((values[name] ?? []).length === 0) return `Give at least one value for ${name}.`;
  let combinations: Record<string, string>[] = [{}];
  for (const name of names) combinations = combinations.flatMap((combination) => (values[name] ?? []).map((value) => ({ ...combination, [name]: value })));
  if (combinations.length > 200) return `That makes ${combinations.length} variants; add at most 200 at a time.`;
  const key = (attributes: Record<string, string>) => names.map((name) => (attributes[name] ?? "").toLowerCase()).join("\u0000");
  const taken = new Set(existing.map(key));
  const variants = combinations.filter((combination) => !taken.has(key(combination))).map((attributes) => ({ attributes, sku: [base, ...names.map((name) => skuPart(attributes[name] ?? ""))].filter(Boolean).join("-") }));
  if (variants.length === 0) return "All these variants exist already.";
  const skus = new Set<string>();
  for (const variant of variants) {
    if (variant.sku.length > 64) return `SKU ${variant.sku} is longer than 64 characters; use a shorter prefix.`;
    if (skus.has(variant.sku)) return `Two variants would both get SKU ${variant.sku}; make the values differ in letters or digits.`;
    skus.add(variant.sku);
  }
  return variants;
}

/** Attribute values as one line, for tables: "S / Red". */
export function attributeLabel(attributes: Record<string, string>, names: string[]): string {
  return names.map((name) => attributes[name] ?? "?").join(" / ");
}

/** Whole positive number from a text field, blank → null, otherwise undefined for invalid input. */
export function positiveWhole(value: string): number | null | undefined {
  const text = value.trim();
  if (text === "") return null;
  if (!/^\d{1,9}$/.test(text) || Number(text) < 1) return undefined;
  return Number(text);
}
