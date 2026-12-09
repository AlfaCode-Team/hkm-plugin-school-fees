// Thin client for the fee resolver's JSON API (`/api/fees/…`).
//
// Only the PRICE CHECK goes through here. The ledger's filters, paging and bin
// are a Pageflow visit (`router.get`), so the page's props are always the
// server's own answer and nothing is fetched twice.
//
// The amount is the resolver's answer. The page must show it and must not
// recompute it — a second place that decides what a pupil owes is the defect
// this module exists to remove.
import type { ApiErrorBody, FeeAmount } from "./types";

export class FeesApiError extends Error {
  readonly status: number;
  readonly code?: string;

  constructor(status: number, body: ApiErrorBody | null) {
    super(body?.message ?? `Request failed (${status}).`);
    this.name = "FeesApiError";
    this.status = status;
    this.code = body?.code;
  }
}

function safeParse(text: string): unknown {
  try {
    return JSON.parse(text) as unknown;
  } catch {
    // An HTML error page from the edge, not from this application.
    return null;
  }
}

export interface AmountQuery {
  class_level: string;
  fee_type: string;
  student_id?: string;
  term?: number | null;
}

export const feesApi = {
  /** GET /api/fees/amount — one resolved fee and the rung that answered it. */
  async amount(query: AmountQuery): Promise<FeeAmount> {
    const params = new URLSearchParams();
    params.set("class_level", query.class_level);
    params.set("fee_type", query.fee_type);
    if (query.student_id) params.set("student_id", query.student_id);
    if (query.term !== undefined && query.term !== null) params.set("term", String(query.term));

    const response = await fetch(`/api/fees/amount?${params.toString()}`, {
      headers: { Accept: "application/json" },
      credentials: "same-origin",
    });

    const text = await response.text();
    const payload: unknown = text === "" ? null : safeParse(text);

    if (!response.ok) {
      const envelope = payload as { error?: ApiErrorBody } | null;
      throw new FeesApiError(response.status, envelope?.error ?? null);
    }

    return payload as FeeAmount;
  },
};
