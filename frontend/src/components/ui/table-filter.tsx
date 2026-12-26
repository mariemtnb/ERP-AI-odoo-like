import { Fragment, isValidElement, useMemo, useState, type ReactElement, type ReactNode } from "react";
import { FilterBar, matchesText, type FilterDef, type FilterValues } from "./filter-bar";
import { Select } from "./select";
import { useI18n } from "@/lib/i18n";

/*
 * Search and criteria for any table, worked out from what its rows show:
 *  - a search box over every column,
 *  - a list for each column that repeats a few values (status, type, customer…),
 *  - a from/to pair for a date column.
 * Only rows written with .map() are filtered; a fixed row such as a total always stays.
 */

type El = ReactElement<any>;
const isEl = (n: ReactNode): n is El => isValidElement(n);

/** The text a piece of the page shows, read from its elements without drawing it. */
export function textOf(node: ReactNode): string {
  if (typeof node === "string" || typeof node === "number") return String(node);
  if (Array.isArray(node)) return node.map(textOf).filter(Boolean).join(" ");
  if (!isEl(node)) return "";
  const p = node.props;
  if (p.children !== undefined && typeof p.children !== "function") return textOf(p.children);
  return [p.label, p.title].filter((v) => typeof v === "string").join(" ");
}

/** True when the row is being filled in or ticked; a choice such as a role does not count. */
const hasInput = (node: ReactNode): boolean =>
  Array.isArray(node) ? node.some(hasInput) : isEl(node) && ((!!node.props.onChange && node.type !== Select && node.type !== "select") || hasInput(node.props.children));

const flat = (node: ReactNode): ReactNode[] => (Array.isArray(node) ? node.flatMap(flat) : isEl(node) && node.type === Fragment ? flat(node.props.children) : node === null || node === undefined || typeof node === "boolean" ? [] : [node]);

/** The cells of a mapped row; a fragment counts by its first <tr>. */
const cellsOf = (row: ReactNode): ReactNode[] => {
  const tr = flat(row).find((n) => isEl(n) && n.type === "tr") as El | undefined;
  return tr ? flat(tr.props.children) : [];
};

/** The list(s) produced by .map() directly inside the body. */
function mappedLists(children: ReactNode): ReactNode[][] {
  if (!Array.isArray(children)) return [];
  const nested = children.filter(Array.isArray) as ReactNode[][];
  if (nested.length) return nested;
  return children.length && children.every((c) => isEl(c) && c.key !== null) ? [children] : [];
}

const DATE = /^(\d{4})-(\d{2})-(\d{2})|^(\d{2})\/(\d{2})\/(\d{4})/;
const isoOf = (s: string) => { const m = DATE.exec(s.trim()); return m ? (m[1] ? `${m[1]}-${m[2]}-${m[3]}` : `${m[6]}-${m[5]}-${m[4]}`) : ""; };
const NUMBER = /^[-+−≈]?[\d\s.,\u202f\u00a0]+\s*(TND|%|€|\$|h|j)?$/;

interface Column { index: number; label: string; values: string[]; date: boolean }

function readColumns(head: ReactNode, rows: ReactNode[]): Column[] {
  const titles = cellsOf(flat(isEl(head) ? head.props.children : head)).map((c) => textOf(c).trim());
  const cells = rows.map(cellsOf);
  const columns: Column[] = [];
  titles.forEach((label, index) => {
    if (!label) return;
    const values = cells.map((c) => textOf(c[index]).trim()).filter((v) => v && v !== "—");
    if (!values.length) return;
    if (values.every((v) => isoOf(v))) { columns.push({ index, label, values: [], date: true }); return; }
    const distinct = [...new Set(values)];
    if (rows.length >= 4 && distinct.length >= 2 && distinct.length <= 12 && distinct.length <= rows.length * 0.7 && distinct.every((v) => v.length <= 40 && !NUMBER.test(v))) {
      columns.push({ index, label, values: distinct.sort((a, b) => a.localeCompare(b)), date: false });
    }
  });
  const dates = columns.filter((c) => c.date).slice(0, 1);
  return [...columns.filter((c) => !c.date).slice(0, 3), ...dates];
}

const keep = (row: ReactNode, value: FilterValues) => {
  const cells = cellsOf(row);
  return Object.entries(value).every(([key, v]) => {
    if (!v) return true;
    if (key === "q") return matchesText(v, textOf(row));
    const cell = textOf(cells[Number(key.slice(1))]).trim();
    if (key[0] === "c") return cell === v;
    const day = isoOf(cell);
    return key[0] === "a" ? day >= v : !!day && day <= v;
  });
};

/** Gives back the bar to show (or null) and the body rows left after filtering. */
export function useTableFilter(head: ReactNode, body: ReactNode, min: number) {
  const { t } = useI18n();
  const [value, setValue] = useState<FilterValues>({});
  const lists = mappedLists(body);
  const rows = lists.flat();
  const usable = rows.length >= min && rows.every((r) => cellsOf(r).length > 1) && !rows.every(hasInput);
  const columns = useMemo(() => (usable ? readColumns(head, rows) : []), [usable, head, body]); // eslint-disable-line react-hooks/exhaustive-deps
  if (!usable) return { bar: null, body, empty: false };

  const defs: FilterDef[] = [
    { key: "q", type: "search", label: t("flt.search") },
    ...columns.flatMap((c): FilterDef[] => (c.date
      ? [{ key: `a${c.index}`, type: "date", label: `${c.label} : ${t("flt.from").toLowerCase()}` }, { key: `b${c.index}`, type: "date", label: `${c.label} : ${t("flt.to").toLowerCase()}` }]
      : [{ key: `c${c.index}`, type: "select", label: c.label, options: c.values.map((v) => ({ value: v, label: v })) }])),
  ];
  const active = Object.values(value).some(Boolean);
  const kept = new Map(lists.map((l) => [l, active ? l.filter((r) => keep(r, value)) : l]));
  const next = active ? (kept.size === 1 && lists[0] === body ? kept.get(lists[0]) : (body as ReactNode[]).map((c) => (Array.isArray(c) ? kept.get(c) ?? c : c))) : body;
  const count = [...kept.values()].reduce((s, l) => s + l.length, 0);
  return { bar: <FilterBar defs={defs} value={value} onChange={setValue} count={count} />, body: next as ReactNode, empty: count === 0 };
}
