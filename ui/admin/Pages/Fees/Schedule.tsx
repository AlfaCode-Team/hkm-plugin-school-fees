import type { FormEvent, ReactNode } from "react";
import { useState } from "react";
import { AdminLayout, useSetPageHeader } from "@pageflow/admin";
import { Button } from "@ui/button";
import { Input } from "@ui/input";
import { Badge } from "@ui/badge";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@ui/table";
import type { FeeAmount, FeeType, RateView, ScheduleRow, SchedulePageProps } from "../../lib/types";
import { feesApi, FeesApiError } from "../../lib/api";
import { formatAmount } from "../../lib/format";

/** The storage key for "every class". The page words it; the server sends it verbatim. */
const ALL_CLASSES = "__global__";

/**
 * "Fees/Schedule" — the fee configuration, and a price check against the
 * resolver.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHERE THE PRICE COMES FROM
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The USD column is the server's `amount_usd`: the resolver's own figure for
 * that row at the rate shown in the banner. The price check calls
 * `/api/fees/amount`, which is the resolver with a pupil, a term and a class —
 * and it shows the rung that answered, in the server's words.
 *
 * Nothing on this page multiplies, converts or chooses a price. If a figure
 * here disagrees with a receipt, the server is the one to ask.
 *
 * It is read-only: the grid has no write path in this plugin yet.
 */
export default function FeesSchedule({ schedule }: SchedulePageProps) {
  useSetPageHeader(
    {
      title: "Grille des frais",
      description:
        "Les tarifs par classe et par type de frais, et le taux qui sert à les convertir en dollars.",
    },
    [],
  );

  const classes = Array.from(
    new Set(schedule.rows.map((r) => r.class_level).filter((c) => c !== ALL_CLASSES)),
  );

  return (
    <div className="space-y-8">
      <RateBanner rate={schedule.rate} />

      <section aria-label="Types de frais" className="space-y-3">
        <h2 className="text-base font-semibold">Types de frais</h2>
        <ul className="flex flex-wrap gap-2">
          {schedule.fee_types.map((type) => (
            <li key={type.label}>
              <Badge variant={type.is_default ? "default" : "outline"}>
                {type.label}
                <span className="ml-1 text-muted-foreground">· {CYCLE_LABEL[type.billing_cycle] ?? type.billing_cycle}</span>
                {type.individual && <span className="ml-1 text-muted-foreground">· individuel</span>}
              </Badge>
            </li>
          ))}
        </ul>
      </section>

      <section aria-label="Tarifs" className="space-y-3">
        <h2 className="text-base font-semibold">Tarifs par classe</h2>

        {schedule.rows.length === 0 ? (
          <p className="rounded-md border border-dashed p-8 text-center text-sm text-muted-foreground">
            Aucun tarif n’est configuré.
          </p>
        ) : (
          <>
            <ul className="space-y-3 md:hidden">
              {schedule.rows.map((row) => (
                <li key={`${row.class_level}|${row.payment_type}`} className="rounded-md border p-4">
                  <p className="font-medium">{classLabel(row.class_level)}</p>
                  <p className="text-sm text-muted-foreground">{row.payment_type}</p>
                  <p className="mt-2 tabular-nums">{formatAmount(row.amount_usd)} USD</p>
                  <RowNote row={row} />
                </li>
              ))}
            </ul>

            <div className="hidden md:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Classe</TableHead>
                    <TableHead>Type de frais</TableHead>
                    <TableHead>Montant saisi</TableHead>
                    <TableHead className="text-right">En USD au taux du jour</TableHead>
                    <TableHead>État</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {schedule.rows.map((row) => (
                    <TableRow key={`${row.class_level}|${row.payment_type}`}>
                      <TableCell>{classLabel(row.class_level)}</TableCell>
                      <TableCell>{row.payment_type}</TableCell>
                      <TableCell className="tabular-nums">
                        {row.native_amount === null ? "—" : `${formatAmount(row.native_amount)} ${row.native_currency ?? ""}`}
                      </TableCell>
                      <TableCell className="whitespace-nowrap text-right tabular-nums">
                        {formatAmount(row.amount_usd)} USD
                      </TableCell>
                      <TableCell>
                        <RowNote row={row} />
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </>
        )}
      </section>

      <PriceCheck classes={classes} feeTypes={schedule.fee_types} />
    </div>
  );
}

FeesSchedule.layout = (page: ReactNode) => <AdminLayout>{page}</AdminLayout>;

// ── price check ─────────────────────────────────────────────────────────────

function PriceCheck({ classes, feeTypes }: { classes: string[]; feeTypes: FeeType[] }) {
  const [classLevel, setClassLevel] = useState(classes[0] ?? "");
  const [feeType, setFeeType] = useState(feeTypes[0]?.label ?? "");
  const [term, setTerm] = useState("");
  const [studentId, setStudentId] = useState("");
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<FeeAmount | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function onCheck(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    setResult(null);

    try {
      const answer = await feesApi.amount({
        class_level: classLevel.trim(),
        fee_type: feeType,
        student_id: studentId.trim() || undefined,
        term: term === "" ? null : Number(term),
      });
      setResult(answer);
    } catch (caught) {
      setError(
        caught instanceof FeesApiError ? caught.message : "Le serveur des frais n’a pas répondu.",
      );
    } finally {
      setBusy(false);
    }
  }

  return (
    <section aria-label="Vérifier un prix" className="space-y-4 rounded-md border p-5">
      <div>
        <h2 className="text-base font-semibold">Vérifier un prix</h2>
        <p className="text-sm text-muted-foreground">
          Le même calcul que la comptabilité : le tarif de l’élève d’abord, puis le trimestre, la classe, et l’internat.
        </p>
      </div>

      <form className="grid gap-3 md:grid-cols-[minmax(0,1.5fr)_minmax(0,1.5fr)_minmax(0,0.8fr)_minmax(0,1.2fr)_auto] md:items-end" onSubmit={onCheck}>
        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Classe</span>
          <Input list="fees-classes" aria-label="Classe" value={classLevel} onChange={(e) => setClassLevel(e.target.value)} required />
          <datalist id="fees-classes">
            {classes.map((c) => (
              <option key={c} value={c} />
            ))}
          </datalist>
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Type de frais</span>
          <select aria-label="Type de frais" className="h-9 rounded-md border bg-background px-3 text-sm" value={feeType} onChange={(e) => setFeeType(e.target.value)}>
            {feeTypes.map((t) => (
              <option key={t.label} value={t.label}>
                {t.label}
              </option>
            ))}
          </select>
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Trimestre</span>
          <select aria-label="Trimestre" className="h-9 rounded-md border bg-background px-3 text-sm" value={term} onChange={(e) => setTerm(e.target.value)}>
            <option value="">Année entière</option>
            <option value="1">1er trimestre</option>
            <option value="2">2e trimestre</option>
            <option value="3">3e trimestre</option>
          </select>
        </label>

        <label className="grid gap-1 text-sm">
          <span className="text-muted-foreground">Élève (facultatif)</span>
          <Input aria-label="Élève" placeholder="Matricule" value={studentId} onChange={(e) => setStudentId(e.target.value)} />
        </label>

        <Button type="submit" disabled={busy || classLevel.trim() === "" || feeType === ""}>
          {busy ? "Calcul…" : "Calculer"}
        </Button>
      </form>

      <output aria-live="polite" className="block min-h-6 text-sm">
        {error !== null && <span className="text-destructive">{error}</span>}
        {result !== null && (
          <span>
            <span className="text-base font-semibold tabular-nums">{formatAmount(result.amount)} USD</span>
            <span className="ml-2 text-muted-foreground">{result.origin_label}</span>
            <span className="block text-muted-foreground">
              {(CYCLE_LABEL[result.billing_cycle] ?? result.billing_cycle)} · {result.occurrences_per_year} échéance(s) par an
            </span>
          </span>
        )}
      </output>
    </section>
  );
}

// ── pieces ──────────────────────────────────────────────────────────────────

const CYCLE_LABEL: Record<string, string> = {
  mensuel: "mensuel",
  unique: "unique",
  trimestriel: "trimestriel",
};

function classLabel(classLevel: string): string {
  return classLevel === ALL_CLASSES ? "Toutes les classes" : classLevel;
}

const PROVENANCE_LABEL: Record<RateView["provenance"], string> = {
  set: "saisi pour ce jour",
  carried_forward: "reporté du dernier taux saisi",
  default: "taux par défaut : aucun taux n’a été saisi",
};

function RateBanner({ rate }: { rate: RateView }) {
  return (
    <section aria-label="Taux du jour" className="rounded-md border p-4 text-sm">
      <p>
        Taux du <span className="font-medium">{rate.date}</span> : 1 USD = {formatAmount(rate.cdf)} CDF · {formatAmount(rate.ugx)} UGX
      </p>
      <p className="text-muted-foreground">
        {PROVENANCE_LABEL[rate.provenance] ?? rate.provenance}. Les montants en USD sont calculés à ce taux.
      </p>
    </section>
  );
}

/** What a row says about itself, in words. A row with no configured price says so. */
function RowNote({ row }: { row: ScheduleRow }) {
  if (!row.configured) {
    return <Badge variant="outline">Non configuré</Badge>;
  }

  if (row.mirror_stale) {
    // The native amount is what prices the fee; the stored USD mirror is
    // informational. Saying so keeps an accountant from "fixing" the wrong one.
    return (
      <Badge variant="secondary" title="Le montant saisi prévaut ; la valeur USD stockée est ancienne.">
        Valeur USD ancienne
      </Badge>
    );
  }

  return <span className="text-muted-foreground">—</span>;
}
