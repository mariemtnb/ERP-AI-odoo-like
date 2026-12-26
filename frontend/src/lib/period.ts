import { dayLabel, isoDay, monthLabel } from "./dates";
import type { Lang } from "./translations";

/** How a period is chosen: a month, a quarter, a year, two dates, or everything. */
export type PeriodMode = "month" | "quarter" | "year" | "dates" | "all";

export interface Period {
  mode: PeriodMode;
  /** First and last day, "YYYY-MM-DD". Both empty for "all". */
  from: string;
  to: string;
}

const pad = (n: number) => String(n).padStart(2, "0");
const parse = (iso: string) => {
  const [y, m, d] = iso.split("-").map(Number);
  return new Date(y, m - 1, d);
};
const days = (from: string, to: string) => Math.round((parse(to).getTime() - parse(from).getTime()) / 86400000) + 1;
const shift = (iso: string, n: number) => { const d = parse(iso); d.setDate(d.getDate() + n); return isoDay(d); };

export const monthOf = (year: number, month: number): Period => ({
  mode: "month", from: `${year}-${pad(month)}-01`, to: isoDay(new Date(year, month, 0)),
});
export const quarterOf = (year: number, quarter: number): Period => ({
  mode: "quarter", from: `${year}-${pad(quarter * 3 - 2)}-01`, to: isoDay(new Date(year, quarter * 3, 0)),
});
export const yearOf = (year: number): Period => ({ mode: "year", from: `${year}-01-01`, to: `${year}-12-31` });
export const allTime: Period = { mode: "all", from: "", to: "" };

export const thisMonth = () => { const d = new Date(); return monthOf(d.getFullYear(), d.getMonth() + 1); };
export const thisYear = () => yearOf(new Date().getFullYear());

/** The year, month (1-12) and quarter (1-4) a period starts in; today's for "all". */
export function partsOf(p: Period) {
  const d = p.from ? parse(p.from) : new Date();
  return { year: d.getFullYear(), month: d.getMonth() + 1, quarter: Math.floor(d.getMonth() / 3) + 1 };
}

/** Two dates that are both given and in the right order. */
export const isValid = (p: Period) => p.mode === "all" || (!!p.from && !!p.to && p.from <= p.to);

/** The same kind of period, `n` steps later (or earlier when negative). */
export function step(p: Period, n: number): Period {
  const { year, month, quarter } = partsOf(p);
  if (p.mode === "month") { const d = new Date(year, month - 1 + n, 1); return monthOf(d.getFullYear(), d.getMonth() + 1); }
  if (p.mode === "quarter") { const q = year * 4 + quarter - 1 + n; return quarterOf(Math.floor(q / 4), (q % 4) + 1); }
  if (p.mode === "year") return yearOf(year + n);
  if (p.mode === "dates" && isValid(p)) { const len = days(p.from, p.to); return { ...p, from: shift(p.from, n * len), to: shift(p.to, n * len) }; }
  return p;
}

/**
 * What to compare a period with: the one before. While a period is still
 * running, only as many days as have passed are compared, so that the 5 first
 * days of a month are not set against a whole month.
 */
export function previous(p: Period, today = isoDay(new Date())): Period {
  const before = step(p, -1);
  if (p.from > today || p.to <= today || p.mode === "dates") return before;
  const end = shift(before.from, days(p.from, today) - 1);
  return { ...before, to: end < before.to ? end : before.to };
}

/** Last day of the period, or today while it is still running. */
export const endOf = (p: Period, today = isoDay(new Date())) => (p.to && p.to < today ? p.to : today);

export const paramsOf = (p: Period): { from?: string; to?: string } => (p.mode === "all" ? {} : { from: p.from, to: p.to });

/** "février 2026", "T1 2026", "2026", "03/02/2026 – 10/02/2026". */
export function periodLabel(p: Period, lang: Lang, t: (k: string) => string) {
  const { year, quarter } = partsOf(p);
  if (p.mode === "month") return monthLabel(p.from, lang);
  if (p.mode === "quarter") return `${t(`per.q${quarter}`)} ${year}`;
  if (p.mode === "year") return String(year);
  if (p.mode === "all") return t("per.all");
  return `${dayLabel(p.from, lang)} – ${dayLabel(p.to, lang)}`;
}
