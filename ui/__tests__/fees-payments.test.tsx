import { describe, it, expect } from "vitest";
import type { ReactElement } from "react";
import { createElement } from "react";
import { render, screen, within } from "@testing-library/react";
import { PageContext } from "@pageflow/react";
import { AdminLayout } from "@pageflow/admin";
import Page from "../admin/Pages/Fees/Payments";
import { formatAmount } from "../admin/lib/format";
import fixture from "../__fixtures__/fees-payments.json";
import binFixture from "../__fixtures__/fees-payments-bin.json";

/**
 * Component test for `Fees/Payments`.
 *
 * The props come from `__fixtures__/fees-payments*.json`, DUMPED by running
 * the real `FeeService::ledger()` against the migrated schema after the real
 * `receivePayment()` write path — the same DTOs FeeFlowController renders.
 * Hand-written props would keep passing while the server renamed a field.
 *
 * `PageContext` and the layout are applied, as Pageflow applies them: a bare
 * page would test the body and nothing around it.
 */
function renderPage(data: { props: unknown } & Record<string, unknown> = fixture) {
  const child = createElement(Page as never, data.props as never);
  const layout = (Page as unknown as { layout?: (node: unknown) => ReactElement }).layout;
  const tree = typeof layout === "function" ? layout(child) : <AdminLayout>{child}</AdminLayout>;

  return render(<PageContext.Provider value={data as never}>{tree}</PageContext.Provider>);
}

type Props = {
  page: { rows: Array<Record<string, unknown>>; total: number; page: number; per_page: number; has_more: boolean };
  filters: Record<string, unknown>;
};
const props = fixture.props as Props;

describe("Fees/Payments", () => {
  it("lists every live receipt the server sent, newest first", () => {
    renderPage();

    const ids = props.page.rows.map((r) => r.payment_id as string);
    expect(ids).toEqual(["1000000003", "1000000002", "1000000001"]);

    for (const id of ids) {
      // Each receipt is in the card list and the table, hence getAllByText.
      expect(screen.getAllByText(id).length).toBeGreaterThan(0);
    }
  });

  it("shows the amount from its decimal string, with the currency it was received in", () => {
    renderPage();

    // 14.28571429 is a franc payment's USD value. Shown whole, not rounded.
    expect(screen.getAllByText("14,28571429 USD").length).toBeGreaterThan(0);
    expect(screen.getAllByText("20,00 USD").length).toBeGreaterThan(0);
    expect(screen.getAllByText("CDF").length).toBeGreaterThan(0);
  });

  it("says where the counter stands, and that there is no further page", () => {
    renderPage();

    const nav = screen.getByRole("navigation", { name: /pagination/i });
    expect(within(nav).getByText("1–3 sur 3")).toBeInTheDocument();
    expect(within(nav).getByRole("button", { name: /précédent/i })).toBeDisabled();
    expect(within(nav).getByRole("button", { name: /suivant/i })).toBeDisabled();
  });

  it("opens the bin as its own view and lists only what was removed", () => {
    renderPage(binFixture);

    expect(screen.getAllByText("1000000004").length).toBeGreaterThan(0);
    expect(screen.queryByText("1000000003")).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Journal" })).toBeInTheDocument();
  });

  it("ships nothing the list should not show to a lobby", () => {
    // Props are serialized into the page object and sent to the browser. The
    // ledger row carries no balance a parent could read as a debt, no free-text
    // note, and no recorder login handle.
    const serialized = JSON.stringify(fixture.props);

    for (const absent of ['"printed_balance"', '"trash_reason"', '"recorded_by"', '"family_batch_id"', "password", "pass_hash"]) {
      expect(serialized).not.toContain(absent);
    }
    expect(serialized).toContain('"recorded_by_name"');
  });

  it("says why the list is empty, differently for a filter and for a quiet day", () => {
    const empty = { page: { rows: [], total: 0, page: 1, per_page: 25, has_more: false }, filters: {
      state: "live", status: "all", from: null, to: null, school_year: "", q: "" } };

    renderPage({ ...fixture, props: empty } as never);
    expect(screen.getByText(/aucun paiement enregistré/i)).toBeInTheDocument();
  });

  it("names the filter that emptied the list rather than calling the ledger empty", () => {
    const filtered = { page: { rows: [], total: 0, page: 1, per_page: 25, has_more: false }, filters: {
      state: "live", status: "all", from: null, to: null, school_year: "", q: "nobody" } };

    renderPage({ ...fixture, props: filtered } as never);
    expect(screen.getByText(/aucun paiement ne correspond à ces filtres/i)).toBeInTheDocument();
  });

  it("opens with the filters the URL asked for, not the defaults", () => {
    const filtered = { ...fixture, props: { ...props, filters: { ...props.filters, q: "STU-3", status: "archived" } } };
    renderPage(filtered as never);

    expect(screen.getByRole("textbox", { name: /rechercher un paiement/i })).toHaveValue("STU-3");
    expect(screen.getByRole("combobox", { name: "Statut" })).toHaveValue("archived");
  });
});

describe("formatAmount", () => {
  it("never goes through a float, so the digits survive exactly", () => {
    expect(formatAmount("14.28571429")).toBe("14,28571429");
    expect(formatAmount("0.00000001")).toBe("0,00000001");
    expect(formatAmount("9999999.99999999")).toBe("9 999 999,99999999");
  });

  it("groups thousands and keeps two decimals", () => {
    expect(formatAmount("20.00000000")).toBe("20,00");
    expect(formatAmount("1234.50000000")).toBe("1 234,50");
    expect(formatAmount("40000.0000")).toBe("40 000,00");
  });
});
