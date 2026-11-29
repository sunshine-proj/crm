/** Fulfilment API shapes and the packing tally shown while scanning. */

export type OpenLine = { product_id: number; sku: string; description: string; quantity: number; barcode?: string | null };
export type QueueEntry = { sales_order_id: number; order_number: string; client: string; online_order_id: number | null; external_order_id: string | null; customer_name: string | null; shipping_address: string | null; placed_at: string; lines: OpenLine[] };
export type PickList = { id: number; warehouse_id: number; warehouse_code: string; status: "open" | "picked" | "closed"; orders: { id: number; order_number: string | null }[]; lines: { product_id: number; sku: string; name: string; barcode: string | null; quantity: number; picked: number }[]; created_by: string; picked_by: string | null; created_at: string };

export type TallyLine = OpenLine & { scanned: number };

/**
 * How far packing has got: the scans counted per line (by barcode or SKU, case-sensitive like the server), codes that
 * match no line, and whether every line is complete.
 */
export function tally(lines: OpenLine[], scans: string[]): { lines: TallyLine[]; unknown: string[]; complete: boolean; units: number } {
  const counted = lines.map((line) => ({ ...line, scanned: 0 }));
  const unknown: string[] = [];
  for (const raw of scans) {
    const code = raw.trim();
    const line = counted.find((item) => item.barcode === code || item.sku === code);
    if (line) line.scanned += 1;
    else unknown.push(code);
  }
  return { lines: counted, unknown, complete: counted.length > 0 && counted.every((line) => line.scanned === line.quantity), units: counted.reduce((sum, line) => sum + line.scanned, 0) };
}

/** A packed parcel may not hold more of a line than is left; returns the first line that is over, or null. */
export function overPacked(result: ReturnType<typeof tally>): TallyLine | null {
  return result.lines.find((line) => line.scanned > line.quantity) ?? null;
}
