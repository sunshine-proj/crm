/** Online customer API shapes (GET /api/ecommerce/customers/...). */

export type Address = { name: string; company: string | null; line1: string; line2: string | null; postal_code: string; city: string; region: string | null; country: string };
export type CustomerAddress = Address & { id: number; kind: "shipping" | "billing"; is_default: boolean };
export type CustomerSummary = {
  id: number; name: string; email: string; phone: string | null; type: "consumer" | "business"; client_id: number | null; client_title: string | null;
  guest: boolean; marketing_consent: boolean; erased_at: string | null; orders: number;
};
export type CustomerDetail = CustomerSummary & {
  consent_changed_at: string | null; consent_source: string | null; addresses: CustomerAddress[];
  consent_history: { granted: boolean; source: string; actor: string; recorded_at: string }[];
};

export const blankAddress = (): Address => ({ name: "", company: "", line1: "", line2: "", postal_code: "", city: "", region: "", country: "" });

/** The address as one block of lines, like a shipping label. */
export function formatAddress(address: Address): string {
  return [address.name, address.company, address.line1, address.line2, `${address.postal_code} ${address.city}`.trim(), address.region, address.country].filter((line) => line && line.trim()).join("\n");
}

/** Address for the API (blank optional parts left out), or a message naming the first missing part. */
export function addressPayload(address: Address): Record<string, string> | string {
  const required: [keyof Address, string][] = [["name", "name"], ["line1", "street"], ["postal_code", "postal code"], ["city", "city"], ["country", "country"]];
  for (const [key, label] of required) if (!(address[key] ?? "").trim()) return `The address needs a ${label}.`;
  if (!/^[A-Za-z]{2}$/.test(address.country.trim())) return "The country is a two-letter code (for example BE, DE, FR).";
  const payload: Record<string, string> = {};
  for (const [key, value] of Object.entries(address)) if (value && value.trim()) payload[key] = key === "country" ? value.trim().toUpperCase() : value.trim();
  return payload;
}
