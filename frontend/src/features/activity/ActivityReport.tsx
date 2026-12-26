import { useState, type ReactNode } from "react";
import { useQuery } from "@tanstack/react-query";
import { FileDown, FileSearch, FileSpreadsheet } from "lucide-react";
import { getActivity, reportUrl, saveActivity, type ActivityReport as Report, type Cell, type ReportKind } from "@/api/activity";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, matchesText, optionsOf, useListFilter, type FilterDef } from "@/components/ui/filter-bar";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { amount } from "@/lib/tnLabels";

const WORDS = ["wo_status", "subject", "kind", "how", "direction", "state", "kpi", "verdict"];
const NUMBERS = ["money", "int", "qty", "percent", "change", "mixed"];
const TONES: Record<string, string> = { better: "green", worse: "red", same: "neutral", make: "violet", buy: "sky", done: "green", in_progress: "amber", cancelled: "red", late: "red", in: "sky", out: "green" };
type Row = Record<string, Cell>;

/** One value of a report, in the language of the screen. */
export function useCell() {
  const { t, lang } = useI18n();
  return (v: Cell, type: string, row: Row = {}): string => {
    if (type === "mixed") type = String(row.type);
    if (v === null || v === "") return "—";
    const n = (digits: number) => Number(v).toLocaleString(lang === "en" ? "en-GB" : "fr-FR", { maximumFractionDigits: digits });
    if (type === "money") return amount(v);
    if (type === "int") return n(0);
    if (type === "qty") return n(3);
    if (type === "percent") return `${n(1)} %`;
    if (type === "change") return `${Number(v) > 0 ? "+" : ""}${n(1)} ${row.type === "percent" ? t("act.points") : "%"}`;
    if (type === "date") return dayLabel(String(v), lang);
    return WORDS.includes(type) ? t(`act.${type}.${v}`) : String(v);
  };
}

/**
 * Any activity report: headline figures, a list to search, and its PDF and
 * spreadsheet. `cell` lets a page draw one column its own way, `first` adds a
 * column in front.
 */
export function ActivityReport({ kind, params, from = "reports", enabled = true, tools, first, cell, children }: {
  kind: ReportKind; params: Record<string, unknown>; from?: "reports" | "supply" | "workshop"; enabled?: boolean; tools?: ReactNode;
  first?: { head: string; cell: (r: Row) => ReactNode }; cell?: (key: string, r: Row) => ReactNode | undefined; children?: (d: Report) => ReactNode;
}) {
  const { t } = useI18n();
  const show = useCell();
  const url = reportUrl(kind, from);
  const [error, setError] = useState("");
  const q = useQuery({ queryKey: ["activity", url, params], queryFn: () => getActivity(url, params), enabled });
  const d = q.data;
  const texts = d?.columns.filter((c) => c.type === "text" || c.type === "kpi") ?? [];
  const words = d?.columns.filter((c) => WORDS.includes(c.type) && c.type !== "kpi") ?? [];
  const list = useListFilter(d?.rows, {
    q: (r, v) => matchesText(v, ...texts.map((c) => show(r[c.key], c.type))),
    ...Object.fromEntries(["wo_status", "subject", "kind", "how", "direction", "state", "verdict"].map((type) => [type, (r: Row, v: string) => words.some((c) => c.type === type && String(r[c.key]) === v)])),
  });
  const save = (type: "pdf" | "csv") => saveActivity(url, kind, params, type).then(() => setError("")).catch((e) => setError(e.message || t("common.requestFailed")));
  const defs: FilterDef[] = [
    ...(texts.length ? [{ key: "q", type: "search" as const, label: t("flt.search") }] : []),
    ...words.map((c) => ({ key: c.type, type: "select" as const, label: t(`act.col.${c.key}`), options: optionsOf(d?.rows, (r) => r[c.key] as string, (v) => t(`act.${c.type}.${v}`)) })).filter((x) => x.options.length > 1),
  ];
  const end = (type: string) => (NUMBERS.includes(type) ? "whitespace-nowrap text-end" : ["date", "state", "wo_status"].includes(type) ? "whitespace-nowrap" : "");

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-wrap items-end gap-3">{tools}</div>
        <div className="flex flex-wrap items-center gap-2">
          <PrintLangSelect />
          <Button variant="outline" disabled={!enabled} onClick={() => save("csv")}><FileSpreadsheet className="h-4 w-4" /> {t("act.csv")}</Button>
          <Button disabled={!enabled} onClick={() => save("pdf")}><FileDown className="h-4 w-4" /> {t("act.pdf")}</Button>
        </div>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {q.error ? <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p> : !d ? <TableSkeleton rows={5} /> : (
        <>
          {d.cards.length > 0 && (
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
              {d.cards.map(([key, value, type]) => (
                <div key={key} className="rounded-xl bg-surface p-4 shadow-2 ring-1 ring-inset ring-white/[0.045]">
                  <p className="text-xs text-text-3">{t(`act.card.${key}`)}</p><p className="tnum mt-1 text-xl font-semibold">{show(value, type)}</p>
                </div>
              ))}
            </div>
          )}
          {children?.(d)}
          {d.rows.length === 0 ? <EmptyState icon={FileSearch} title={t("act.none")} /> : (
            <>
              {d.rows.length > 1 && <FilterBar {...list.bar} defs={defs} />}
              <Table filter={false}>
                <THead><tr>{first && <Th>{first.head}</Th>}{d.columns.map((c) => <Th key={c.key} className={end(c.type)}>{t(`act.col.${c.key}`)}</Th>)}</tr></THead>
                <TBody>
                  {list.rows.map((r, i) => (
                    <tr key={String(r.id ?? i)}>
                      {first && <Td>{first.cell(r)}</Td>}
                      {d.columns.map((c, j) => (
                        <Td key={c.key} className={`${end(c.type)} ${j === 0 ? "font-medium" : ""} ${["number", "sku", "code"].includes(c.key) ? "whitespace-nowrap" : ""}`}>
                          {cell?.(c.key, r) ?? (r[c.key] !== null && ["verdict", "how", "wo_status", "direction"].includes(c.type) ? <Badge tone={TONES[String(r[c.key])] ?? "neutral"}>{show(r[c.key], c.type)}</Badge> : show(r[c.key], c.type, r))}
                        </Td>
                      ))}
                    </tr>
                  ))}
                  {Object.keys(d.totals).length > 0 && list.rows.length === d.rows.length && (
                    <tr className="font-semibold">{first && <Td />}{d.columns.map((c, j) => <Td key={c.key} className={end(c.type)}>{j === 0 ? t("common.total") : c.key in d.totals ? show(d.totals[c.key], c.type) : ""}</Td>)}</tr>
                  )}
                </TBody>
              </Table>
            </>
          )}
        </>
      )}
    </div>
  );
}
