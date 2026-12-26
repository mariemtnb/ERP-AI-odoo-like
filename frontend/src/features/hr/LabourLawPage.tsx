import { useEffect, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import {
  applyStep, createGrid, createHoliday, deleteGrid, deleteHoliday, getHolidays, getPayrollSettings, listGrids,
  listStepsDue, updateGrid, updateHoliday, updatePayrollSettings,
  type GridInput, type HolidayInput, type HolidayKind, type OvertimeRate, type SalaryGrid,
} from "@/api/labourLaw";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PageHead } from "@/components/ui/page-head";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { AbsencesTab, ItemsTab, SchemesTab } from "./PayRulesTabs";

const errorOf = (e: any, fallback: string) => {
  const d = e?.response?.data;
  return d?.detail ?? (d?.errors ? Object.values(d.errors).flat().join(" ") : d?.message) ?? fallback;
};

/** Labour law: public holidays, convention collective grids and steps, leave and overtime settings. */
export default function LabourLawPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState("holidays");

  return (
    <div className="space-y-6">
      <PageHead title={t("ll.title")} sub={t("ll.sub")} />
      <Segmented id="ll-tab" value={tab} onChange={setTab} options={[
        { value: "holidays", label: t("ll.tab.holidays") },
        { value: "grids", label: t("ll.tab.grids") },
        { value: "settings", label: t("ll.tab.settings") },
        { value: "social", label: t("sc.tab") },
        { value: "absences", label: t("sc.absTab") },
        { value: "items", label: t("sc.itemsTab") },
      ]} />
      {tab === "holidays" && <HolidaysTab />}
      {tab === "grids" && <GridsTab />}
      {tab === "settings" && <SettingsTab />}
      {tab === "social" && <SchemesTab />}
      {tab === "absences" && <AbsencesTab />}
      {tab === "items" && <ItemsTab />}
    </div>
  );
}

/* ─────────────── holidays ─────────────── */

const emptyHoliday: HolidayInput = { date: "", name: "", kind: "islamic", recurring: false, paid: true };

function HolidaysTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(new Date().getMonth() === 11 ? thisYear + 1 : thisYear);
  const [editId, setEditId] = useState<number | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState<HolidayInput>(emptyHoliday);
  const [error, setError] = useState("");
  const q = useQuery({ queryKey: ["holidays", year], queryFn: () => getHolidays(year) });

  const save = useMutation({
    mutationFn: () => (editId ? updateHoliday(editId, form) : createHoliday(form)),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["holidays"] }); setOpen(false); },
    onError: (e) => setError(errorOf(e, t("pay.couldNotSave"))),
  });
  const remove = useMutation({
    mutationFn: (id: number) => deleteHoliday(id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["holidays"] }),
  });

  const openNew = () => { setError(""); setEditId(null); setForm({ ...emptyHoliday, date: `${year}-` }); setOpen(true); };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <Select className="w-28" aria-label={t("tej.year")} value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
          {[thisYear - 1, thisYear, thisYear + 1, thisYear + 2].map((y) => <option key={y} value={y}>{y}</option>)}
        </Select>
        <Button onClick={openNew}><Plus className="h-4 w-4" /> {t("ll.addHoliday")}</Button>
      </div>
      {q.data?.islamic_missing && (
        <p className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm">{t("ll.islamicMissing").replace("{year}", String(year))}</p>
      )}
      <p className="text-xs text-text-3">{t("ll.holidaysHint")}</p>
      {q.isLoading || !q.data ? <TableSkeleton rows={8} /> : (
        <Table>
          <THead><tr><Th>{t("fs.date")}</Th><Th>{t("ll.name")}</Th><Th>{t("ll.kind")}</Th><Th>{t("ll.paid")}</Th><Th /></tr></THead>
          <TBody>
            {q.data.days.map((d) => (
              <tr key={d.date}>
                <Td>{d.date}</Td>
                <Td className="font-medium">{d.name}</Td>
                <Td><Badge tone={d.kind === "islamic" ? "sky" : "employee"}>{t(`ll.kind.${d.kind}`)}</Badge>
                  {d.recurring && <span className="ms-2 text-xs text-text-3">{t("ll.everyYear")}</span>}</Td>
                <Td>{d.paid ? t("common.yes") : t("common.no")}</Td>
                <Td className="text-end whitespace-nowrap">
                  <Button size="sm" variant="ghost" onClick={() => {
                    const row = q.data.rows.find((r) => r.id === d.id);
                    if (!row) return;
                    setError(""); setEditId(row.id);
                    setForm({ date: row.recurring ? d.date : row.date, name: row.name, kind: row.kind, recurring: row.recurring, paid: row.paid });
                    setOpen(true);
                  }}>{t("common.edit")}</Button>
                  <Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => {
                    if (window.confirm(t("ll.confirmDelete").replace("{name}", d.name))) remove.mutate(d.id);
                  }}><Trash2 className="h-3.5 w-3.5" /></Button>
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={editId ? t("ll.editHoliday") : t("ll.addHoliday")}>
        <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5"><Label htmlFor="h-date">{t("fs.date")}</Label>
              <Input id="h-date" type="date" required value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} /></div>
            <div className="space-y-1.5"><Label htmlFor="h-kind">{t("ll.kind")}</Label>
              <Select id="h-kind" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as HolidayKind, recurring: e.target.value === "fixed" })}>
                {(["islamic", "fixed", "other"] as const).map((k) => <option key={k} value={k}>{t(`ll.kind.${k}`)}</option>)}
              </Select></div>
            <div className="col-span-2 space-y-1.5"><Label htmlFor="h-name">{t("ll.name")}</Label>
              <Input id="h-name" required maxLength={120} value={form.name} placeholder={t("ll.namePlaceholder")} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
            <label className="flex items-center gap-2 text-sm text-text-2">
              <input type="checkbox" checked={form.paid} onChange={(e) => setForm({ ...form, paid: e.target.checked })} /> {t("ll.paid")}
            </label>
            {form.kind !== "islamic" && (
              <label className="flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={form.recurring} onChange={(e) => setForm({ ...form, recurring: e.target.checked })} /> {t("ll.everyYear")}
              </label>
            )}
          </div>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
        </form>
      </Dialog>
    </div>
  );
}

/* ─────────────── salary grids ─────────────── */

const emptyGrid = { convention: "", category: "", echelon: "1", base_salary: "", step_years: "", is_active: true };

function GridsTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [editId, setEditId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyGrid);
  const [error, setError] = useState("");
  const grids = useQuery({ queryKey: ["salary-grids"], queryFn: listGrids });
  const steps = useQuery({ queryKey: ["steps-due"], queryFn: listStepsDue });

  const [applyFrom, setApplyFrom] = useState("");
  const body = (): GridInput => ({
    convention: form.convention, category: form.category, echelon: Number(form.echelon),
    base_salary: Number(form.base_salary), step_years: form.step_years === "" ? null : Number(form.step_years), is_active: form.is_active,
  });
  const save = useMutation({
    mutationFn: () => (editId ? updateGrid(editId, { ...body(), apply_from: applyFrom || null }) : createGrid(body())),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["salary-grids"] }); qc.invalidateQueries({ queryKey: ["steps-due"] }); qc.invalidateQueries({ queryKey: ["employees"] }); qc.invalidateQueries({ queryKey: ["back-pay"] }); setOpen(false); },
    onError: (e) => setError(errorOf(e, t("pay.couldNotSave"))),
  });
  const remove = useMutation({
    mutationFn: (id: number) => deleteGrid(id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["salary-grids"] }),
    onError: () => window.alert(t("ll.gridInUse")),
  });
  const step = useMutation({
    mutationFn: (employeeId: number) => applyStep(employeeId),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["steps-due"] }); qc.invalidateQueries({ queryKey: ["employees"] }); },
  });

  const edit = (g: SalaryGrid) => {
    setError(""); setEditId(g.id); setApplyFrom("");
    setForm({ convention: g.convention, category: g.category, echelon: String(g.echelon), base_salary: g.base_salary,
      step_years: g.step_years === null ? "" : String(g.step_years), is_active: g.is_active });
    setOpen(true);
  };
  const set = (k: keyof typeof emptyGrid) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));

  return (
    <div className="space-y-6">
      <section className="space-y-2">
        <h3 className="font-semibold">{t("ll.stepsDue")}</h3>
        {steps.isLoading ? <TableSkeleton rows={2} /> : (steps.data ?? []).length === 0 ? (
          <p className="text-sm text-text-3">{t("ll.noStepsDue")}</p>
        ) : (
          <Table>
            <THead><tr><Th>{t("pay.employee")}</Th><Th>{t("ll.from")}</Th><Th>{t("ll.to")}</Th><Th>{t("ll.dueOn")}</Th><Th /></tr></THead>
            <TBody>
              {steps.data!.map((s) => (
                <tr key={s.employee.id}>
                  <Td className="font-medium">{s.employee.full_name}</Td>
                  <Td>{s.from.category} / {s.from.echelon} · {formatTnd(s.from.base_salary)}</Td>
                  <Td>{s.to.category} / {s.to.echelon} · <strong>{formatTnd(s.to.base_salary)}</strong></Td>
                  <Td>{s.due_date}</Td>
                  <Td className="text-end"><Button size="sm" disabled={step.isPending} onClick={() => step.mutate(s.employee.id)}>{t("ll.applyStep")}</Button></Td>
                </tr>
              ))}
            </TBody>
          </Table>
        )}
      </section>

      <section className="space-y-2">
        <div className="flex items-center justify-between">
          <h3 className="font-semibold">{t("ll.tab.grids")}</h3>
          <Button onClick={() => { setError(""); setEditId(null); setForm(emptyGrid); setOpen(true); }}><Plus className="h-4 w-4" /> {t("ll.addGrid")}</Button>
        </div>
        <p className="text-xs text-text-3">{t("ll.gridsHint")}</p>
        {grids.isLoading ? <TableSkeleton rows={4} /> : (
          <Table>
            <THead><tr><Th>{t("ll.convention")}</Th><Th>{t("ll.category")}</Th><Th>{t("ll.echelon")}</Th>
              <Th className="text-end">{t("pay.baseSalary")}</Th><Th className="text-end">{t("ll.stepYears")}</Th><Th /></tr></THead>
            <TBody>
              {(grids.data ?? []).map((g) => (
                <tr key={g.id} className={g.is_active ? "" : "opacity-50"}>
                  <Td>{g.convention}</Td><Td>{g.category}</Td><Td>{g.echelon}</Td>
                  <Td className="text-end">{formatTnd(g.base_salary)}</Td>
                  <Td className="text-end">{g.step_years ?? "—"}</Td>
                  <Td className="text-end whitespace-nowrap">
                    <Button size="sm" variant="ghost" onClick={() => edit(g)}>{t("common.edit")}</Button>
                    <Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => remove.mutate(g.id)}><Trash2 className="h-3.5 w-3.5" /></Button>
                  </Td>
                </tr>
              ))}
              {(grids.data ?? []).length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("ll.noGrids")}</Td></tr>}
            </TBody>
          </Table>
        )}
      </section>

      <Dialog open={open} onClose={() => setOpen(false)} title={editId ? t("ll.editGrid") : t("ll.addGrid")}>
        <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
          <div className="grid grid-cols-2 gap-4">
            <div className="col-span-2 space-y-1.5"><Label htmlFor="g-conv">{t("ll.convention")}</Label>
              <Input id="g-conv" required maxLength={120} value={form.convention} onChange={set("convention")} placeholder={t("ll.conventionPlaceholder")} /></div>
            <div className="space-y-1.5"><Label htmlFor="g-cat">{t("ll.category")}</Label>
              <Input id="g-cat" required maxLength={40} value={form.category} onChange={set("category")} /></div>
            <div className="space-y-1.5"><Label htmlFor="g-ech">{t("ll.echelon")}</Label>
              <Input id="g-ech" type="number" min="0" required value={form.echelon} onChange={set("echelon")} /></div>
            <div className="space-y-1.5"><Label htmlFor="g-sal">{t("pay.baseSalary")}</Label>
              <Input id="g-sal" type="number" step="0.001" min="0" required value={form.base_salary} onChange={set("base_salary")} /></div>
            <div className="space-y-1.5"><Label htmlFor="g-years">{t("ll.stepYears")}</Label>
              <Input id="g-years" type="number" step="0.5" min="0" value={form.step_years} onChange={set("step_years")} placeholder={t("ll.lastEchelon")} /></div>
            {editId && (
              <div className="col-span-2 space-y-1.5"><Label htmlFor="g-apply">{t("bp.gridApply")}</Label>
                <Input id="g-apply" type="date" value={applyFrom} onChange={(e) => setApplyFrom(e.target.value)} />
                <p className="text-xs text-text-3">{t("bp.gridHint")}</p></div>
            )}
            <label className="col-span-2 flex items-center gap-2 text-sm text-text-2">
              <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} /> {t("common.active")}
            </label>
          </div>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
        </form>
      </Dialog>
    </div>
  );
}

/* ─────────────── settings ─────────────── */

function SettingsTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const [leave, setLeave] = useState("1");
  const [saturday, setSaturday] = useState(true);
  const [hours, setHours] = useState("48");
  const [rates, setRates] = useState<OvertimeRate[]>([]);
  const [msg, setMsg] = useState("");

  useEffect(() => {
    if (!q.data) return;
    setLeave(String(q.data.leave_days_per_month));
    setSaturday(q.data.leave_count_saturday);
    setHours(String(q.data.weekly_hours));
    setRates(q.data.overtime_rates);
  }, [q.data]);

  const save = useMutation({
    mutationFn: () => updatePayrollSettings({
      leave_days_per_month: Number(leave), leave_count_saturday: saturday, weekly_hours: Number(hours),
      overtime_rates: rates.map((r) => ({ ...r, rate: Number(r.rate) })),
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["payroll-settings"] }); setMsg(t("ll.saved")); },
    onError: (e) => setMsg(errorOf(e, t("pay.couldNotSave"))),
  });

  if (!q.data) return <TableSkeleton rows={4} />;
  const monthly = Math.round(Number(hours || 0) * 52 / 12 * 100) / 100;

  return (
    <form className="max-w-2xl space-y-6" onSubmit={(e: FormEvent) => { e.preventDefault(); setMsg(""); save.mutate(); }}>
      <section className="space-y-3">
        <h3 className="font-semibold">{t("ll.leave")}</h3>
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5"><Label htmlFor="s-leave">{t("ll.leavePerMonth")}</Label>
            <Input id="s-leave" type="number" step="0.01" min="0" max="5" value={leave} onChange={(e) => setLeave(e.target.value)} /></div>
          <label className="flex items-end gap-2 pb-2 text-sm text-text-2">
            <input type="checkbox" checked={saturday} onChange={(e) => setSaturday(e.target.checked)} /> {t("ll.countSaturday")}
          </label>
        </div>
        <p className="text-xs text-text-3">{t("ll.leaveHint")}</p>
      </section>

      <section className="space-y-3">
        <h3 className="font-semibold">{t("ll.overtime")}</h3>
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5"><Label htmlFor="s-hours">{t("ll.weeklyHours")}</Label>
            <Input id="s-hours" type="number" step="0.5" min="1" max="60" value={hours} onChange={(e) => setHours(e.target.value)} /></div>
          <p className="self-end pb-2 text-sm text-text-2">{t("ll.monthlyHours").split("{h}").join(String(monthly))}</p>
        </div>
        <Table>
          <THead><tr><Th>{t("ll.code")}</Th><Th>{t("ll.name")}</Th><Th className="text-end">{t("ll.ratePct")}</Th><Th /></tr></THead>
          <TBody>
            {rates.map((r, i) => (
              <tr key={i}>
                <Td><Input aria-label={t("ll.code")} className="w-24" required maxLength={20} value={r.code}
                  onChange={(e) => setRates(rates.map((x, j) => (j === i ? { ...x, code: e.target.value } : x)))} /></Td>
                <Td><Input aria-label={t("ll.name")} required maxLength={80} value={r.label}
                  onChange={(e) => setRates(rates.map((x, j) => (j === i ? { ...x, label: e.target.value } : x)))} /></Td>
                <Td><Input aria-label={t("ll.ratePct")} className="ms-auto w-24 text-end" type="number" min="0" max="300" step="1" required value={String(r.rate)}
                  onChange={(e) => setRates(rates.map((x, j) => (j === i ? { ...x, rate: e.target.value as unknown as number } : x)))} /></Td>
                <Td className="text-end"><Button type="button" size="sm" variant="ghost" aria-label={t("common.delete")} disabled={rates.length <= 1}
                  onClick={() => setRates(rates.filter((_, j) => j !== i))}><Trash2 className="h-3.5 w-3.5" /></Button></Td>
              </tr>
            ))}
          </TBody>
        </Table>
        <Button type="button" variant="secondary" size="sm" onClick={() => setRates([...rates, { code: "", label: "", rate: 0 }])}>
          <Plus className="h-3.5 w-3.5" /> {t("ll.addRate")}
        </Button>
        <p className="text-xs text-text-3">{t("ll.overtimeHint")}</p>
      </section>

      {msg && <p className="text-sm text-text-2">{msg}</p>}
      <Button type="submit" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
    </form>
  );
}
