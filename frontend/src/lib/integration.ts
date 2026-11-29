/** Channel integration API shapes (GET /api/ecommerce/channels/{id}/integration, /outbox, /sync-log). */

export type Integration = {
  channel_id: number; allowed_origins: string[]; connector_secret_hint: string | null; connector_url: string; events: string[];
  api_keys: { id: number; label: string; prefix: string; created_at: string; last_used_at: string | null; revoked_at: string | null }[];
  endpoints: { id: number; url: string; events: string[]; active: boolean; secret_hint: string }[];
};
export type OutboxEntry = { id: number; delivery_id: string; endpoint_id: number; event: string; status: "pending" | "failed" | "delivered" | "dead"; attempts: number; next_attempt_at: string; last_status_code: number | null; last_error: string | null; created_at: string; delivered_at: string | null };
export type SyncLogEntry = { id: number; direction: "in" | "out"; kind: string; status: "ok" | "failed" | "refused"; message: string; reference: string | null; created_at: string };

/** One origin per line or comma; blank entries dropped and trailing slashes removed. */
export function parseOrigins(text: string): string[] {
  return [...new Set(text.split(/[\s,]+/).map((origin) => origin.trim().replace(/\/+$/, "").toLowerCase()).filter(Boolean))];
}

/** Text for a delivery's state, e.g. "Retry 3 at 14:05 (HTTP 503)". */
export function deliveryState(entry: OutboxEntry): string {
  if (entry.status === "delivered") return `Delivered${entry.delivered_at ? ` ${entry.delivered_at.slice(0, 16).replace("T", " ")}` : ""}`;
  if (entry.status === "dead") return `Gave up after ${entry.attempts} attempts${entry.last_status_code ? ` (HTTP ${entry.last_status_code})` : ""}`;
  if (entry.attempts === 0) return "Waiting to be sent";
  return `Retry ${entry.attempts + 1} at ${entry.next_attempt_at.slice(11, 16)}${entry.last_status_code ? ` (HTTP ${entry.last_status_code})` : ""}`;
}
