import { parseAmount } from "./construction";

/** E-commerce API shapes (GET /api/ecommerce/...). Amounts are decimal strings; totals always come from the API. */

export type ChannelKind = "own_webshop" | "platform" | "marketplace";
export type Channel = { id: number; code: string; name: string; kind: ChannelKind; currency: string; client_id: number; client_title: string; warehouse_id: number; warehouse_code: string; allow_backorders: boolean; prices_include_tax: boolean; revenue_account_id: number | null; active: boolean };
export type Listing = { channel_id: number; product_id: number; sku: string; name: string; price: string; current_price: string; sale: { price: string; from: string | null; until: string | null } | null; published: boolean; safety_stock: number; product_active: boolean; sellable: number; updated_at: string };
export type Fulfilment = "open" | "partially_shipped" | "shipped" | "invoiced" | "cancelled";
export type OnlineOrder = {
  id: number; channel: { id: number; code: string; name: string }; external_order_id: string; sales_order_id: number; order_number: string;
  customer_id: number | null; customer_type: "consumer" | "business"; customer_name: string; customer_email: string; shipping_address: string;
  shipping_country: string | null; billing_address: import("./customers").Address | null; bill_to: string; total: string; totals: OrderTotals | null; currency: string;
  status: "open" | "cancelled"; payment_status: "pending" | "paid"; payment_reference: string | null; paid_at: string | null;
  fulfilment: Fulfilment; waiting_for_stock: boolean; stock_on_payment: boolean; delivered_at: string | null; cancel_reason: string | null; placed_at: string;
};
export type TaxTreatment = "domestic" | "oss" | "reverse_charge" | "ioss" | "export" | "untaxed" | "voucher";
export type OrderTotals = {
  basis: "net" | "gross"; treatment: TaxTreatment; tax_code: string | null; rate_bp: number; note: string; discount: string; discount_code: string | null;
  shipping_net: string; shipping_tax: string; shipping_gross: string; net: string; tax: string; gross: string;
};
export const treatmentLabels: Record<TaxTreatment, string> = { domestic: "Domestic VAT", oss: "One-Stop Shop (destination VAT)", reverse_charge: "Reverse charge", ioss: "Import One-Stop Shop", export: "Export (zero-rated)", untaxed: "No tax", voucher: "Gift cards (no VAT on the sale)" };
export type OrderLine = { product_id: number; sku: string; description: string; quantity: number; unit_price: string; line_total: string; reserved: number; waiting: number };
export type OrderDetail = OnlineOrder & { invoice: { id: number; number: string | null; status: string; total: string } | null; lines: OrderLine[]; events: { id: number; type: string; message: string; actor: string; created_at: string }[] };

export const channelKindLabels: Record<ChannelKind, string> = { own_webshop: "Own webshop", platform: "Shop platform", marketplace: "Marketplace" };
export const fulfilmentLabels: Record<Fulfilment, string> = { open: "Not shipped", partially_shipped: "Partly shipped", shipped: "Shipped", invoiced: "Invoiced", cancelled: "Cancelled" };

/**
 * The one next step that matters most for an order in the queue. An unpaid order whose stock is held back until
 * payment (stock_on_payment) waits for the payment, not for stock.
 */
export function orderState(order: Pick<OnlineOrder, "status" | "payment_status" | "fulfilment" | "waiting_for_stock"> & Partial<Pick<OnlineOrder, "stock_on_payment" | "delivered_at">>): { label: string; tone: "bad" | "warn" | "ok" | "neutral" } {
  if (order.status === "cancelled") return { label: "Cancelled", tone: "neutral" };
  if (order.fulfilment === "shipped" || order.fulfilment === "invoiced") {
    if (order.payment_status !== "paid") return { label: "Shipped, awaiting payment", tone: "warn" };
    return order.delivered_at ? { label: "Delivered", tone: "ok" } : { label: "Shipped, delivery to confirm", tone: "ok" };
  }
  if (order.stock_on_payment && order.payment_status === "pending") return { label: "Awaiting payment", tone: "warn" };
  if (order.waiting_for_stock) return { label: "Waiting for stock", tone: "bad" };
  if (order.payment_status === "pending") return { label: "Awaiting payment", tone: "warn" };
  return { label: order.fulfilment === "partially_shipped" ? "Partly shipped" : "Ready to ship", tone: "ok" };
}

export type ImportRow = { sku: string; quantity: string; unit_price: string };

/** Lines for POST /channels/{id}/orders, or a message naming the first invalid row. A blank price uses the channel price. */
export function importLines(rows: ImportRow[]): { sku: string; quantity: number; unit_price?: string }[] | string {
  const lines: { sku: string; quantity: number; unit_price?: string }[] = [];
  for (const [index, row] of rows.entries()) {
    const sku = row.sku.trim();
    const quantity = Number(row.quantity.trim());
    const price = row.unit_price.trim();
    if (!sku || !/^\d+$/.test(row.quantity.trim()) || quantity < 1 || quantity > 100000) return `Line ${index + 1} needs a SKU and a whole quantity from 1 to 100000.`;
    if (price !== "" && parseAmount(price) === null) return `Line ${index + 1}: the unit price needs at most two decimals.`;
    if (lines.some((line) => line.sku.toLowerCase() === sku.toLowerCase())) return `Line ${index + 1} repeats ${sku}; give each product once.`;
    lines.push(price === "" ? { sku, quantity } : { sku, quantity, unit_price: price });
  }
  return lines.length ? lines : "Add at least one line.";
}

/** Safety stock as typed in the price list: blank is none; otherwise a whole number up to 1000000, or null. */
export function parseSafetyStock(value: string): number | null {
  const text = value.trim();
  if (text === "") return 0;
  if (!/^\d+$/.test(text)) return null;
  const quantity = Number(text);
  return quantity <= 1_000_000 ? quantity : null;
}
