/** Drawing register, transmittal, approval, submittal and site file types. */

export type SiteFile = { id: number; purpose: string; original_name: string; mime_type: string; size_bytes: number; caption: string | null; taken_at: string | null; latitude: string | null; longitude: string | null; uploaded_by: string; download_path: string };
export type Revision = { id: number; revision: string; status: "preliminary" | "for_construction" | "as_built"; issued_on: string; note: string | null; current: boolean; file: SiteFile; created_by: string };
export type Drawing = { id: number; number: string; title: string; discipline: string; current: Revision | null; revisions: Revision[] };
export type Transmittal = { id: number; reference: string; recipient: string; purpose: string; sent_on: string; revisions: { revision_id: number; drawing_number: string; title: string; revision: string; status: string }[]; acknowledged_on: string | null; acknowledged_by: string | null };
export type AuthorityApproval = { id: number; kind: "building_permit" | "inspection" | "other"; title: string; authority: string; reference: string | null; due_date: string; overdue: boolean; status: string; decided_on: string | null; note: string | null };
export type Submittal = { id: number; reference: string; title: string; kind: string; supplier_name: string | null; revision: number; due_date: string; overdue: boolean; status: string; review_comment: string | null; file: SiteFile | null; history: { revision: number; status: string; comment: string | null; reviewed_by: string }[] };

export const revisionStatusLabels: Record<Revision["status"], string> = { preliminary: "Preliminary", for_construction: "For construction", as_built: "As built" };
export const disciplines = ["architectural", "structural", "mechanical", "electrical", "civil", "other"] as const;

/** Human-readable file size. */
export function fileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Outcomes an authority approval can take, by kind. */
export function outcomesFor(kind: AuthorityApproval["kind"]): string[] {
  return kind === "inspection" ? ["passed", "failed", "withdrawn"] : ["granted", "refused", "withdrawn"];
}
