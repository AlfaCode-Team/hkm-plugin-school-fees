import { describe, it, expect, vi, afterEach } from "vitest";
import type { ReactElement } from "react";
import { createElement } from "react";
import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import { PageContext } from "@pageflow/react";
import { AdminLayout } from "@pageflow/admin";
import Page from "../admin/Pages/Fees/Schedule";
import fixture from "../__fixtures__/fees-schedule.json";

/**
 * Component test for `Fees/Schedule`.
 *
 * The grid comes from the DUMPED fixture (the real `FeeService::schedule()`
 * over the migrated schema). The price check is the one interaction: it calls
 * `/api/fees/amount`, which is stubbed here, because the resolver itself is
 * tested server-side against the same rows (ScheduleReadTest).
 */
function renderPage() {
  const child = createElement(Page as never, fixture.props as never);
  const layout = (Page as unknown as { layout?: (node: unknown) => ReactElement }).layout;
  const tree = typeof layout === "function" ? layout(child) : <AdminLayout>{child}</AdminLayout>;

  return render(<PageContext.Provider value={fixture as never}>{tree}</PageContext.Provider>);
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("Fees/Schedule", () => {
  it("states the rate the USD column was converted at, and where it came from", () => {
    renderPage();

    const banner = screen.getByRole("region", { name: /taux du jour/i });
    expect(banner).toHaveTextContent("Taux du 2026-11-15");
    expect(within(banner).getByText(/2 800,00 CDF/)).toBeInTheDocument();
    expect(within(banner).getByText(/saisi pour ce jour/i)).toBeInTheDocument();
  });

  it("shows a franc price as typed and its USD value at the day's rate", () => {
    renderPage();

    expect(screen.getAllByText("40 000,00 CDF").length).toBeGreaterThan(0);
    // The grid's USD figure is in the table and the card, so it is not unique.
    expect(screen.getAllByText("14,28571429 USD").length).toBeGreaterThan(0);
  });

  it("flags a stored USD mirror that has drifted, without changing the figure", () => {
    renderPage();

    // The drift is reported; the figure shown is still the native conversion.
    expect(screen.getAllByText("Valeur USD ancienne").length).toBeGreaterThan(0);
    expect(screen.queryByText("12,90322581 USD")).not.toBeInTheDocument();
  });

  it("words the sentinel class as every class", () => {
    renderPage();

    expect(screen.getAllByText("Toutes les classes").length).toBeGreaterThan(0);
    expect(screen.queryByText("__global__")).not.toBeInTheDocument();
  });

  it("lists the fee types with how each is billed", () => {
    renderPage();

    const types = screen.getByRole("region", { name: /types de frais/i });
    expect(types).toHaveTextContent("Minerval");
    expect(types).toHaveTextContent("mensuel");
    expect(types).toHaveTextContent("unique");
  });

  it("holds no pupil data", () => {
    expect(JSON.stringify(fixture.props)).not.toMatch(/student|pupil|password|pass_hash/i);
  });

  it("price-checks through the resolver's endpoint and shows the rung it reports", async () => {
    const answer = {
      student_id: "", class_level: "5eme B", fee_type: "Minerval", term: null,
      amount: "14.28571429", origin: "class_type", origin_label: "Tarif de cette classe",
      billing_cycle: "mensuel", occurrences_per_year: 10,
    };
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response(JSON.stringify(answer), { status: 200 }));
    vi.stubGlobal("fetch", fetchMock);

    renderPage();
    fireEvent.click(screen.getByRole("button", { name: /calculer/i }));

    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    expect(String(fetchMock.mock.calls[0]?.[0])).toBe("/api/fees/amount?class_level=5eme+B&fee_type=Minerval");

    expect(await screen.findByText("Tarif de cette classe")).toBeInTheDocument();
    // Scoped to the result: the same figure also sits in the grid.
    expect(within(screen.getByRole("status")).getByText("14,28571429 USD")).toBeInTheDocument();
  });

  it("shows the server's refusal instead of a price when the check fails", async () => {
    const refusal = { error: { code: "fees.amount.forbidden", message: "Accès refusé." } };
    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(refusal), { status: 403 })));

    renderPage();
    fireEvent.click(screen.getByRole("button", { name: /calculer/i }));

    expect(await screen.findByText("Accès refusé.")).toBeInTheDocument();
  });
});
