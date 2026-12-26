import { type ReactNode, useMemo, useState } from "react";
import { ChevronLeft, ChevronRight, Search, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";

export type FilterDef = {
  key: string;
  label: string;
  type: "search" | "select" | "date" | "month";
  options?: { value: string; label: string }[];
};
export type FilterValues = Record<string, string>;

/** Search box and criteria above a list, with a reset and the number of results. */
export function FilterBar({ defs, value, onChange, count, children }: {
  defs: FilterDef[];
  value: FilterValues;
  onChange: (v: FilterValues) => void;
  count?: number;
  children?: ReactNode;
}) {
  const { t } = useI18n();
  const active = defs.some((d) => value[d.key]);
  const set = (k: string, v: string) => onChange({ ...value, [k]: v });

  return (
    <div role="search" className="mb-4 flex flex-wrap items-end gap-3">
      {defs.map((d) => (
        <label key={d.key} data-help={d.type === "search" ? "flt.typeHere" : d.type === "select" ? "flt.choose" : "flt.dates"} className={d.type === "search" ? "min-w-[14rem] flex-1 sm:max-w-sm" : "min-w-[9rem]"}>
          <span className="mb-1 block text-xs text-text-3">{d.label}</span>
          {d.type === "select" ? (
            <Select aria-label={d.label} value={value[d.key] ?? ""} onChange={(e) => set(d.key, e.target.value)}>
              <option value="">{t("flt.all")}</option>
              {(d.options ?? []).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          ) : d.type === "search" ? (
            <span className="relative block">
              <Search className="pointer-events-none absolute start-3 top-3 h-4 w-4 text-text-3" />
              <Input aria-label={d.label} type="search" className="ps-9" value={value[d.key] ?? ""} onChange={(e) => set(d.key, e.target.value)} placeholder={t("flt.searchPh")} />
            </span>
          ) : (
            <Input aria-label={d.label} type={d.type} value={value[d.key] ?? ""} onChange={(e) => set(d.key, e.target.value)} />
          )}
        </label>
      ))}
      {active && (
        <Button type="button" variant="ghost" data-help="flt.reset" onClick={() => onChange({})}><X className="h-4 w-4" /> {t("flt.reset")}</Button>
      )}
      {count !== undefined && <span className="pb-2.5 text-xs text-text-3" aria-live="polite">{count} {t(count === 1 ? "flt.result" : "flt.results")}</span>}
      {children && <div className="ms-auto flex flex-wrap gap-2">{children}</div>}
    </div>
  );
}

const plain = (s: unknown) => String(s ?? "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();

/** True when every word typed is found, whatever the accents and case. */
export function matchesText(query: string | undefined, ...fields: unknown[]) {
  const hay = plain(fields.join(" "));
  return plain(query).split(/\s+/).every((w) => hay.includes(w));
}

/**
 * Filters for a list already loaded in full. `tests` holds one test per
 * criterion; an empty criterion is ignored.
 */
export function useListFilter<T>(rows: T[] | undefined, tests: Record<string, (row: T, value: string) => boolean>) {
  const [value, onChange] = useState<FilterValues>({});
  const filtered = useMemo(
    () => (rows ?? []).filter((r) => Object.entries(value).every(([k, v]) => !v || !tests[k] || tests[k](r, v))),
    // `tests` is rebuilt on each render but only reads the row and the value.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [rows, value],
  );
  return { rows: filtered, bar: { value, onChange, count: filtered.length } };
}

/**
 * Ready-made search and choices for a page of cards: `text` is what the search
 * looks in, each pick becomes a list of the values present.
 */
export function useCardFilter<T>(rows: T[] | undefined, text: (r: T) => unknown[], picks: { key: string; label: string; get: (r: T) => string | null | undefined; name?: (v: string) => string }[] = []) {
  const { t } = useI18n();
  const list = useListFilter(rows, { q: (r, v) => matchesText(v, ...text(r)), ...Object.fromEntries(picks.map((p) => [p.key, (r: T, v: string) => p.get(r) === v])) });
  const defs: FilterDef[] = [
    { key: "q", type: "search", label: t("flt.search") },
    ...picks.map((p): FilterDef => ({ key: p.key, type: "select", label: p.label, options: optionsOf(rows, p.get, p.name) })).filter((d) => d.options!.length > 1),
  ];
  const active = Object.values(list.bar.value).some(Boolean);
  const none = active && list.rows.length === 0;
  const bar = rows && (rows.length > 1 || active) ? <><FilterBar {...list.bar} defs={defs} />{none && <p className="p-4 text-sm text-text-3">{t("lst.noMatch")}</p>}</> : null;
  return { rows: list.rows, bar };
}

/** Distinct values of a column as options, sorted. */
export function optionsOf<T>(rows: T[] | undefined, get: (r: T) => string | null | undefined, label: (v: string) => string = (v) => v) {
  return [...new Set((rows ?? []).map(get).filter((v): v is string => !!v))].sort((a, b) => label(a).localeCompare(label(b))).map((v) => ({ value: v, label: label(v) }));
}

/** Previous / next under a list the server sends page by page. */
export function Pager({ page, count, pageSize = 20, onPage }: { page: number; count: number; pageSize?: number; onPage: (p: number) => void }) {
  const { t } = useI18n();
  const pages = Math.max(1, Math.ceil(count / pageSize));
  if (pages <= 1) return null;
  return (
    <nav className="mt-3 flex items-center justify-end gap-3 text-sm text-text-2" aria-label={t("flt.pages")}>
      <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}><ChevronLeft className="h-4 w-4 rtl:rotate-180" /> {t("flt.prev")}</Button>
      <span>{page} / {pages}</span>
      <Button size="sm" variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>{t("flt.next")} <ChevronRight className="h-4 w-4 rtl:rotate-180" /></Button>
    </nav>
  );
}

/** Criteria plus page number for a list filtered by the server. Changing a criterion goes back to page 1. */
export function useServerFilter(initial: FilterValues = {}) {
  const [state, setState] = useState({ value: initial, page: 1 });
  const params = Object.fromEntries(Object.entries({ ...state.value, page: state.page > 1 ? String(state.page) : "" }).filter(([, v]) => v !== ""));
  return {
    params,
    page: state.page,
    setPage: (page: number) => setState((s) => ({ ...s, page })),
    bar: { value: state.value, onChange: (value: FilterValues) => setState({ value, page: 1 }) },
  };
}
