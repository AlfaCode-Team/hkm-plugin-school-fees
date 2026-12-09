/**
 * Money is shown from its DECIMAL STRING and never converted to a number.
 *
 * `Number("14.28571429")` is a float; formatting that back for display is how a
 * figure gains or loses a centime. This works on the characters: group the
 * whole part, keep at least two decimals, and trim only trailing zeros beyond
 * the second. French separators: a non-breaking space for thousands, a comma
 * for decimals.
 */
export function formatAmount(decimal: string): string {
  const negative = decimal.startsWith("-");
  const unsigned = negative ? decimal.slice(1) : decimal;
  const [whole = "0", fraction = ""] = unsigned.split(".");

  const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, " ");
  const trimmed = fraction.replace(/0+$/, "");
  const shown = trimmed.length >= 2 ? trimmed : trimmed.padEnd(2, "0");

  return `${negative ? "−" : ""}${grouped},${shown}`;
}

/**
 * A stored moment, or an em dash. The server stores `YYYY-MM-DD HH:MM:SS`; the
 * space is made a `T` so every engine parses it the same way.
 */
export function formatMoment(value: string | null): string {
  if (value === null || value === "") return "—";

  const parsed = new Date(value.replace(" ", "T"));
  if (Number.isNaN(parsed.getTime())) return value;

  return parsed.toLocaleString("fr-FR", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}
