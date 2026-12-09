// Mirrors the PHP DTOs this plugin publishes. Every field here exists because
// a DTO's toArray() emits it — API/DTO/PaymentRowView.php,
// PaymentLedgerPageView.php, FeeScheduleView.php, FeeScheduleRowView.php,
// FeeTypeView.php and FeeAmountView.php. A field here that the server does not
// send is `undefined` at runtime with no type error to warn of it.

/**
 * One line of the payments ledger. The server deliberately omits the printed
 * balance, the trash reason and the recorder's id — see PaymentRowView.php.
 * `amount` is an exact decimal string in USD. Never parse it with a float.
 */
export interface PaymentRow {
  payment_id: string;
  student_id: string;
  fee_type: string;
  school_year: string | null;
  amount: string;
  currency: string;
  method: string;
  reference: string;
  received_at: string;
  status: string;
  record_state: "live" | "trashed" | (string & {});
  recorded_by_name: string;
}

/** API/DTO/PaymentLedgerPageView.php. `has_more` is derived server-side. */
export interface PaymentPage {
  rows: PaymentRow[];
  total: number;
  page: number;
  per_page: number;
  has_more: boolean;
}

/** The filters the server APPLIED (LedgerQuery::fromRequest), echoed back. */
export interface LedgerFilters {
  state: "live" | "trashed";
  status: string;
  from: string | null;
  to: string | null;
  school_year: string;
  q: string;
}

/** Props of component "Fees/Payments" — see FeeFlowController::payments. */
export interface PaymentsProps {
  page: PaymentPage;
  filters: LedgerFilters;
}

/** API/DTO/FeeTypeView.php — one `payment_types` row. */
export interface FeeType {
  label: string;
  billing_cycle: "mensuel" | "unique" | "trimestriel" | (string & {});
  individual: boolean;
  is_default: boolean;
}

/** API/DTO/FeeScheduleRowView.php — one class × fee-type price. */
export interface ScheduleRow {
  class_level: string;
  payment_type: string;
  native_amount: string | null;
  native_currency: string | null;
  amount_usd: string;
  configured: boolean;
  mirror_stale: boolean;
}

/** The rate the USD column was converted at. `provenance` is set | carried_forward | default. */
export interface RateView {
  date: string;
  cdf: string;
  ugx: string;
  provenance: "set" | "carried_forward" | "default" | (string & {});
  source: string | null;
}

/** API/DTO/FeeScheduleView.php. */
export interface Schedule {
  as_of: string;
  rate: RateView;
  fee_types: FeeType[];
  rows: ScheduleRow[];
}

/** Props of component "Fees/Schedule" — see FeeFlowController::schedule. */
export interface SchedulePageProps {
  schedule: Schedule;
}

/** API/DTO/FeeAmountView.php — the answer of GET /api/fees/amount, from the resolver. */
export interface FeeAmount {
  student_id: string;
  class_level: string;
  fee_type: string;
  term: number | null;
  amount: string;
  origin: string;
  origin_label: string;
  billing_cycle: string;
  occurrences_per_year: number;
}

/** The error envelope every controller in this plugin answers with on failure. */
export interface ApiErrorBody {
  code?: string;
  message?: string;
  fields?: Record<string, string | string[]>;
}
