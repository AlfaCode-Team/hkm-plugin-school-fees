import type { FormEvent, ReactNode } from "react";
import { useState } from "react";
import { router } from "@pageflow/react";
import { AdminLayout, useSetPageHeader } from "@pageflow/admin";
import { Button } from "@ui/button";
import { Input } from "@ui/input";
import { Badge } from "@ui/badge";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@ui/table";
import { ChevronLeft, ChevronRight, Search } from "lucide-react";
import type { LedgerFilters, PaymentRow, PaymentsProps } from "../../lib/types";
import { formatAmount, formatMoment } from "../../lib/format";

/**
 * "Fees/Payments" — the payments ledger.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE URL IS THE STATE
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Filters, the page number and the bin all live in the query string and are
 * applied by the SERVER (FeeFlowController::payments → LedgerQuery). Every
 * change is a `router.get`, so the back button and a shared link both work,
 * and the props on screen are always the server's own answer.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHAT THIS PAGE DOES NOT DO
 * ──────────────────────────────────────────────────────────────────────────
 *
 * It does not total anything. A sum on this screen would be a second
 * arithmetic over the ledger, and the collected total is the server's
 * (`school.fees` collected()). It does not show what a pupil owes — the ledger
 * row carries no balance on purpose.
 *
 * It is read-only. Removing and restoring a payment are JSON movements the
 * plugin already has; a control for them is a separate change, not part of
 * reading the ledger.
 */
export default function FeesPayments({ page, filters }: PaymentsProps) {
  const [search, setSearch] = useState(filters.q);
  const [status, setStatus] = useState(filters.status);
  const [from, setFrom] = useState(filters.from ?? "");
  const [to, setTo] = useState(filters.to ?? "");
  const [schoolYear, setSchoolYear] = useState(filters.school_year);

  const trashed = filters.state === "trashed";

  useSetPageHeader(
    {
      title: trashed ? "Paiements retirés" : "Journal des paiements",
      description: trashed
        ? "Paiements retirés du journal. Rien n’est effacé : un paiement retiré peut être rétabli."
        : "Les paiements reçus, du plus récent au plus ancien. Les montants sont en dollars ; la devise reçue est indiquée à côté.",
    },
    [filters.state],
  );

  /** Navigate with a changed query. Defaults are left OUT of the URL, and paging resets to page 1. */
  function apply(changes: Partial<LedgerFilters> & { page?: number }) {
    const merged: Record<string, string | number | null> = {
      state: filters.state,
      status: filters.status,
      from: filters.from,
      to: filters.to,
      school_year: filters.school_year,
      q: filters.q,
      page: 1,
      ...changes,
    };

    const next: Record<string, string> = {};
    for (const [key, value] of Object.entries(merged)) {
      if (value === null || value === "") continue;
      if (key === "state" && value === "live") continue;
      if (key === "status" && value === "all") continue;
      if (key === "page" && value === 1) continue;
      next[key] = String(value);
    }

    router.get("/fees/payments", next, { preserveScroll: true });
  }

  function onSearch(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    apply({
      q: search.trim(),
      status,
      from: from === "" ? null : from,
      to: to === "" ? null : to,
      school_year: schoolYear.trim(),
    });
  }

  const hasNarrowing =
    filters.q !== "" || filters.status !== "all" || filters.from !== null || filters.to !== null || filters.school_year !== "";

  const start = (page.page - 1) * page.per_page + 1;
  const end = Math.min(page.page * page.per_page, page.total);

  return (
    <div className="space-y-6">
      <form className="grid gap-3 md:grid-cols-[minmax(0,2fr)_repeat(4,minmax(0,1fr))_auto] md:items-end" onSubmit={onSearch}>
        <label className="relative block">
          <span className="sr-only">Rechercher un paiement</span>
          <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            aria-label="Rechercher un paiement"
            placeholder="Reçu, matricule de l’élève ou référence"
            className="pl-9"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
          />
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Statut</span>
          <select
            aria-label="Statut"
            className="h-9 rounded-md border bg-background px-3 text-sm"
            value={status}
            onChange={(event) => setStatus(event.target.value)}
          >
            <option value="all">Tous les statuts</option>
            <option value="active">Actifs</option>
            <option value="archived">Archivés</option>
            <option value="deleted">Supprimés</option>
            <option value="cancelled">Annulés</option>
          </select>
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Du</span>
          <Input type="date" aria-label="Du" value={from} onChange={(event) => setFrom(event.target.value)} />
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Au</span>
          <Input type="date" aria-label="Au" value={to} onChange={(event) => setTo(event.target.value)} />
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Année scolaire</span>
          <Input
            aria-label="Année scolaire"
            placeholder="2026-2027"
            value={schoolYear}
            onChange={(event) => setSchoolYear(event.target.value)}
          />
        </label>

        <div className="flex gap-2">
          <Button type="submit">Appliquer</Button>
          <Button
            type="button"
            variant={trashed ? "default" : "outline"}
            onClick={() => apply({ state: trashed ? "live" : "trashed" })}
          >
            {trashed ? "Journal" : "Retirés"}
          </Button>
        </div>
      </form>

      {hasNarrowing && (
        <p className="text-sm text-muted-foreground">
          Filtres appliqués ·{" "}
          <button type="button" className="underline underline-offset-4" onClick={() => apply({ state: filters.state, q: "", status: "all", from: null, to: null, school_year: "" })}>
            tout afficher
          </button>
        </p>
      )}

      {page.rows.length === 0 ? (
        <p className="rounded-md border border-dashed p-8 text-center text-sm text-muted-foreground">
          {hasNarrowing
            ? "Aucun paiement ne correspond à ces filtres."
            : trashed
              ? "Aucun paiement n’a été retiré du journal."
              : "Aucun paiement enregistré."}
        </p>
      ) : (
        <>
          {/* Cards below md, table from md up: a cashier works on a counter
              tablet as often as a desktop, and a sideways table is unusable with
              one hand. */}
          <ul className="space-y-3 md:hidden">
            {page.rows.map((row) => (
              <li key={row.payment_id} className="rounded-md border p-4">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="font-mono text-sm">{row.payment_id}</p>
                    <p className="truncate font-medium">{row.student_id}</p>
                    <p className="truncate text-sm text-muted-foreground">{row.fee_type}</p>
                  </div>
                  <StatusBadge row={row} />
                </div>
                <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                  <Detail label="Montant" value={`${formatAmount(row.amount)} USD`} />
                  <Detail label="Reçu en" value={row.currency} />
                  <Detail label="Mode" value={METHOD_LABEL[row.method] ?? row.method} />
                  <Detail label="Date" value={formatMoment(row.received_at)} />
                </dl>
              </li>
            ))}
          </ul>

          <div className="hidden md:block">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Reçu</TableHead>
                  <TableHead>Élève</TableHead>
                  <TableHead>Type de frais</TableHead>
                  <TableHead className="text-right">Montant</TableHead>
                  <TableHead>Reçu en</TableHead>
                  <TableHead>Mode</TableHead>
                  <TableHead>Date</TableHead>
                  <TableHead>Statut</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {page.rows.map((row) => (
                  <TableRow key={row.payment_id}>
                    <TableCell className="font-mono text-sm">{row.payment_id}</TableCell>
                    <TableCell>
                      {row.student_id}
                      {row.school_year && (
                        <span className="block text-sm text-muted-foreground">{row.school_year}</span>
                      )}
                    </TableCell>
                    <TableCell>{row.fee_type}</TableCell>
                    <TableCell className="whitespace-nowrap text-right tabular-nums">
                      {formatAmount(row.amount)} USD
                    </TableCell>
                    <TableCell>{row.currency}</TableCell>
                    <TableCell>{METHOD_LABEL[row.method] ?? row.method}</TableCell>
                    <TableCell className="whitespace-nowrap">{formatMoment(row.received_at)}</TableCell>
                    <TableCell>
                      <StatusBadge row={row} />
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        </>
      )}

      <nav className="flex items-center justify-between" aria-label="Pagination">
        <p className="text-sm text-muted-foreground">
          {page.total === 0 ? "Aucun paiement" : `${start}–${end} sur ${page.total}`}
        </p>
        <div className="flex gap-2">
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled={page.page <= 1}
            onClick={() => apply({ page: page.page - 1 })}
          >
            <ChevronLeft className="size-4" />
            Précédent
          </Button>
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled={!page.has_more}
            onClick={() => apply({ page: page.page + 1 })}
          >
            Suivant
            <ChevronRight className="size-4" />
          </Button>
        </div>
      </nav>

      <p className="text-xs text-muted-foreground">
        Les élèves sont identifiés par leur matricule. Les noms et les classes figurent dans le dossier de l’élève.
      </p>
    </div>
  );
}

FeesPayments.layout = (page: ReactNode) => <AdminLayout>{page}</AdminLayout>;

// ── pieces ──────────────────────────────────────────────────────────────────

const METHOD_LABEL: Record<string, string> = {
  cash: "Espèces",
  bank: "Banque",
  mobile: "Mobile money",
  cheque: "Chèque",
  other: "Autre",
};

const STATUS_LABEL: Record<string, string> = {
  active: "Actif",
  archived: "Archivé",
  deleted: "Supprimé",
  cancelled: "Annulé",
};

function StatusBadge({ row }: { row: PaymentRow }) {
  const variant =
    row.status === "active" ? "secondary" : row.status === "cancelled" || row.status === "deleted" ? "destructive" : "outline";

  // An unknown status is shown as the server sent it: the column is a string,
  // and a label map that hides an unfamiliar value hides a real state.
  return <Badge variant={variant}>{STATUS_LABEL[row.status] ?? row.status}</Badge>;
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd>{value}</dd>
    </div>
  );
}
