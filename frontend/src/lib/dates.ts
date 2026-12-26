import type { Lang } from "./translations";

/** French day-month order everywhere: this is a Tunisian product. */
const LOCALE: Record<Lang, string> = { en: "en-GB", fr: "fr-FR", ar: "ar-TN" };

export const localeOf = (lang: Lang) => LOCALE[lang];

/** A date → "2026-02-03" in local time. (toISOString() is in UTC: in Tunisia it gives the day before.) */
export const isoDay = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
export const today = () => isoDay(new Date());

/** "2026-02-01" → "février 2026". */
export function monthLabel(iso: string, lang: Lang) {
  const [y, m] = iso.split("-").map(Number);
  return new Date(y, m - 1, 1).toLocaleDateString(LOCALE[lang], { month: "long", year: "numeric" });
}

/** "2026-02-03" → "03/02/2026". */
export function dayLabel(iso: string | null | undefined, lang: Lang) {
  if (!iso) return "—";
  const [y, m, d] = iso.slice(0, 10).split("-").map(Number);
  return new Date(y, m - 1, d).toLocaleDateString(LOCALE[lang]);
}

/** A timestamp → "03/02/2026 14:05", in Tunisian time. */
export function dateTimeLabel(iso: string | null | undefined, lang: Lang) {
  if (!iso) return "—";
  return new Date(iso).toLocaleString(LOCALE[lang], { dateStyle: "short", timeStyle: "short", timeZone: "Africa/Tunis" });
}

/** 9.180000000001 → "9,18 %" in French, "9.18 %" in English. */
export const percentLabel = (n: number, lang: Lang) => `${n.toLocaleString(LOCALE[lang], { maximumFractionDigits: 3 })} %`;
