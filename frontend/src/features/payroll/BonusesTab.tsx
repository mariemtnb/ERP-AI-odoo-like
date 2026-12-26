import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Trash2, TrendingUp } from "lucide-react";
import {
  createEmployeeItems, deleteEmployeeItem, listBackPay, listEmployeeItems, raiseSalaries, updateEmployeeItem, type EmployeeItem,
} from "@/api/payAutomation";
import { listEmployees, type Employee } from "@/api/payroll";
import { listItems } from "@/api/workTime";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel, localeOf, monthLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

const PAY_KEYS = ["employee-items", "back-pay", "employees", "salary-history", "payroll-run", "payroll-runs", "pay-taxes", "tax-steps"];

/** Bonuses and allowances that come back by themselves, raises, and the back pay they give rise to. */
export function BonusesTab() {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [dialog, setDialog] = useState<"new" | "raise" | EmployeeItem | null>(null);
  const items = useQuery({ queryKey: ["employee-items"], queryFn: listEmployeeItems });
  const back = useQuery({ queryKey: ["back-pay"], queryFn: listBackPay });
  const staff = useQuery({ queryKey: ["employees", "active"], queryFn: () => listEmployees({ active_only: true, page_size: 100 }) }).data?.results ?? [];
  const list = useListFilter(items.data, {
    q: (r, v) => matchesText(v, r.employee_name, r.item_name),
    item: (r, v) => r.item_name === v,
  });
  const refresh = () => PAY_KEYS.forEach((k) => qc.invalidateQueries({ queryKey: [k] }));
  const remove = useMutation({ mutationFn: deleteEmployeeItem, onSuccess: refresh });
  const short = (m: number) => new Date(2026, m - 1, 1).toLocaleDateString(localeOf(lang), { month: "short" });
  if (items.isLoading) return <TableSkeleton rows={4} />;
  const owed = back.data ?? [];

  return (
    <div className="space-y-8">
      <section className="space-y-3">
        <div><h2 className="font-semibold">{t("bn.title")}</h2><p className="text-sm text-text-3">{t("bn.sub")}</p></div>
        <FilterBar {...list.bar} defs={[
          { key: "q", type: "search", label: t("flt.search") },
          { key: "item", type: "select", label: t("ps.item"), options: optionsOf(items.data ?? [], (r) => r.item_name) },
        ]}>
          <Button onClick={() => setDialog("new")}><Plus className="h-4 w-4" /> {t("bn.new")}</Button>
        </FilterBar>
        <Table filter={false}>
          <THead><tr><Th>{t("pay.employee")}</Th><Th>{t("ps.item")}</Th><Th className="text-end">{t("bn.value")}</Th><Th className="text-end">{t("bn.amount")}</Th><Th>{t("bn.when")}</Th><Th>{t("bn.dates")}</Th><Th /></tr></THead>
          <TBody>
            {list.rows.map((r) => (
              <tr key={r.id}>
                <Td className="font-medium">{r.employee_name}</Td><Td>{r.item_name}</Td>
                <Td className="text-end">{r.calc === "fixed" ? formatTnd(r.value) : `${r.value} %${r.calc === "score" ? ` × ${r.score} %` : ""}`}</Td>
                <Td className="text-end">{r.type === "deduction" ? "−" : "+"} {formatTnd(r.amount)}</Td>
                <Td>{r.months ? r.months.map(short).join(", ") : t("bn.everyMonth")}</Td>
                <Td className="text-xs">{r.start_date || r.end_date ? `${r.start_date ? dayLabel(r.start_date, lang) : "…"} → ${r.end_date ? dayLabel(r.end_date, lang) : "…"}` : "—"}</Td>
                <Td className="whitespace-nowrap text-end">
                  <Button size="sm" variant="ghost" aria-label={t("common.edit")} onClick={() => setDialog(r)}><Pencil className="h-3.5 w-3.5" /></Button>
                  <Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => remove.mutate(r.id)}><Trash2 className="h-3.5 w-3.5" /></Button>
                </Td>
              </tr>
            ))}
            {!list.rows.length && <tr><Td colSpan={7} className="text-text-3">{t("bn.none")}</Td></tr>}
          </TBody>
        </Table>
      </section>

      <section className="space-y-3">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div className="max-w-2xl"><h2 className="font-semibold">{t("bp.title")}</h2><p className="text-sm text-text-3">{t("bp.sub")}</p></div>
          <Button variant="secondary" onClick={() => setDialog("raise")}><TrendingUp className="h-4 w-4" /> {t("bp.raise")}</Button>
        </div>
        <Table filter={false}>
          <THead><tr><Th>{t("pay.employee")}</Th><Th>{t("bp.month")}</Th><Th className="text-end">{t("bp.paid")}</Th><Th className="text-end">{t("bp.due")}</Th><Th className="text-end">{t("bp.amount")}</Th></tr></THead>
          <TBody>
            {owed.map((r) => (
              <tr key={`${r.employee}-${r.month}`}>
                <Td className="font-medium">{r.employee_name}</Td><Td>{monthLabel(`${r.month}-01`, lang)}</Td>
                <Td className="text-end">{formatTnd(r.paid_salary)}</Td><Td className="text-end">{formatTnd(r.due_salary)}</Td><Td className="text-end font-semibold">{formatTnd(r.amount)}</Td>
              </tr>
            ))}
            {owed.length > 0 && <tr><Td colSpan={4} className="font-semibold">{t("common.total")}</Td><Td className="text-end font-semibold">{formatTnd(owed.reduce((s, r) => s + r.amount, 0))}</Td></tr>}
            {!owed.length && <tr><Td colSpan={5} className="text-text-3">{t("bp.none")}</Td></tr>}
          </TBody>
        </Table>
      </section>

      <Dialog open={dialog !== null} onClose={() => setDialog(null)} title={t(dialog === "raise" ? "bp.raise" : dialog === "new" ? "bn.new" : "bn.edit")}>
        {dialog === "raise" && <RaiseForm staff={staff} onDone={() => { refresh(); setDialog(null); }} />}
        {dialog && dialog !== "raise" && <ItemForm row={dialog === "new" ? null : dialog} staff={staff} onDone={() => { refresh(); setDialog(null); }} />}
      </Dialog>
    </div>
  );
}

/** Tick the employees concerned; all of them to begin with. */
function StaffPicker({ staff, chosen, onChange }: { staff: Employee[]; chosen: number[]; onChange: (ids: number[]) => void }) {
  const { t } = useI18n();
  const all = chosen.length === staff.length;
  return (
    <fieldset className="space-y-2">
      <legend className="mb-1.5 text-sm font-medium text-text-2">{t("bn.employees")}</legend>
      <label className="flex items-center gap-2 text-sm font-medium"><input type="checkbox" checked={all} onChange={() => onChange(all ? [] : staff.map((e) => e.id))} /> {t("bn.all")}</label>
      <div className="grid max-h-40 gap-1.5 overflow-y-auto sm:grid-cols-2">
        {staff.map((e) => (
          <label key={e.id} className="flex items-center gap-2 text-sm text-text-2">
            <input type="checkbox" checked={chosen.includes(e.id)} onChange={() => onChange(chosen.includes(e.id) ? chosen.filter((x) => x !== e.id) : [...chosen, e.id])} /> {e.full_name}
          </label>
        ))}
      </div>
    </fieldset>
  );
}

function ItemForm({ row, staff, onDone }: { row: EmployeeItem | null; staff: Employee[]; onDone: () => void }) {
  const { t, lang } = useI18n();
  const catalogue = (useQuery({ queryKey: ["payroll-items"], queryFn: listItems }).data ?? []).filter((i) => i.is_active || i.id === row?.item);
  const [picked, setPicked] = useState<number[] | null>(null);
  const chosen = picked ?? staff.map((e) => e.id);
  const [itemId, setItemId] = useState(row ? String(row.item) : "");
  const [f, setF] = useState({ value: row ? String(row.value) : "", score: String(row?.score ?? 100), start_date: row?.start_date ?? "", end_date: row?.end_date ?? "" });
  const [months, setMonths] = useState<number[]>(row?.months ?? []);
  const [some, setSome] = useState(!!row?.months);
  const [error, setError] = useState("");
  const item = catalogue.find((i) => String(i.id) === itemId) ?? catalogue[0];
  const value = f.value === "" && item?.default_value ? String(item.default_value) : f.value;
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const save = useMutation<unknown>({
    mutationFn: () => {
      const input = { item: item!.id, value: Number(value), score: Number(f.score || 100), months: some ? months : [], start_date: f.start_date || null, end_date: f.end_date || null };
      return row ? updateEmployeeItem(row.id, input) : createEmployeeItems(chosen, input);
    },
    onSuccess: onDone,
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  const ready = !!item && Number(value) > 0 && (!some || months.length > 0) && (!!row || chosen.length > 0);
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); if (ready) save.mutate(); }}>
      {row ? <p className="font-medium">{row.employee_name}</p> : <StaffPicker staff={staff} chosen={chosen} onChange={setPicked} />}
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="bn-item">{t("ps.item")}</Label>
          <Select id="bn-item" value={item ? String(item.id) : ""} onChange={(e) => { setItemId(e.target.value); setF((x) => ({ ...x, value: "" })); }}>
            {catalogue.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
          </Select></div>
        <div className="space-y-1.5"><Label htmlFor="bn-value">{t(item && item.calc !== "fixed" ? "ps.value.percent" : "ps.value.fixed")}</Label>
          <Input id="bn-value" type="number" min="0" step="0.001" required value={value} onChange={set("value")} /></div>
        {item?.calc === "score" && <div className="space-y-1.5"><Label htmlFor="bn-score">{t("ps.score")}</Label><Input id="bn-score" type="number" min="0" max="200" value={f.score} onChange={set("score")} /></div>}
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="bn-when">{t("bn.when")}</Label>
          <Select id="bn-when" value={some ? "some" : "all"} onChange={(e) => setSome(e.target.value === "some")}>
            <option value="all">{t("bn.everyMonth")}</option><option value="some">{t("bn.someMonths")}</option>
          </Select></div>
        {some && (
          <div className="grid grid-cols-3 gap-1.5 sm:col-span-2 sm:grid-cols-4">
            {Array.from({ length: 12 }, (_, i) => i + 1).map((m) => (
              <label key={m} className="flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={months.includes(m)} onChange={() => setMonths(months.includes(m) ? months.filter((x) => x !== m) : [...months, m])} />
                {new Date(2026, m - 1, 1).toLocaleDateString(localeOf(lang), { month: "long" })}
              </label>
            ))}
          </div>
        )}
        <div className="space-y-1.5"><Label htmlFor="bn-from">{t("bn.from")}</Label><Input id="bn-from" type="date" value={f.start_date} onChange={set("start_date")} /></div>
        <div className="space-y-1.5"><Label htmlFor="bn-to">{t("bn.to")}</Label><Input id="bn-to" type="date" min={f.start_date || undefined} value={f.end_date} onChange={set("end_date")} /></div>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={!ready || save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
    </form>
  );
}

function RaiseForm({ staff, onDone }: { staff: Employee[]; onDone: () => void }) {
  const { t } = useI18n();
  const [picked, setPicked] = useState<number[] | null>(null);
  const chosen = picked ?? staff.map((e) => e.id);
  const [f, setF] = useState({ how: "percent", value: "", from: `${today().slice(0, 7)}-01` });
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: () => raiseSalaries({ employees: chosen, percent: f.how === "percent" ? Number(f.value) : null, amount: f.how === "amount" ? Number(f.value) : null, from: f.from }),
    onSuccess: onDone,
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
      <StaffPicker staff={staff} chosen={chosen} onChange={setPicked} />
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="rs-how">{t("bp.how")}</Label>
          <Select id="rs-how" value={f.how} onChange={(e) => setF({ ...f, how: e.target.value })}><option value="percent">{t("bp.percent")}</option><option value="amount">{t("bp.byAmount")}</option></Select></div>
        <div className="space-y-1.5"><Label htmlFor="rs-value">{t(f.how === "percent" ? "bp.percentIn" : "bp.amountIn")}</Label>
          <Input id="rs-value" type="number" min="0" step="0.001" required value={f.value} onChange={(e) => setF({ ...f, value: e.target.value })} /></div>
        <div className="space-y-1.5"><Label htmlFor="rs-from">{t("bp.from")}</Label><Input id="rs-from" type="date" required value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} /></div>
      </div>
      <p className="text-xs text-text-3">{t("bp.raiseHint")}</p>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={!chosen.length || !(Number(f.value) > 0) || save.isPending}>{save.isPending ? t("common.saving") : t("bp.apply")}</Button>
    </form>
  );
}
