import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, Clock, Pencil, Trash2 } from "lucide-react";
import { getPayrollSettings } from "@/api/labourLaw";
import { listEmployees } from "@/api/payroll";
import { deleteTime, listTime, saveTime, suggestRate, timeSummary, type TimeEntry, type TimeKind } from "@/api/workTime";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, Pager, useServerFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { apiError } from "@/lib/apiError";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

const KINDS: TimeKind[] = ["overtime", "late", "absence"];
const TONE: Record<TimeKind, string> = { overtime: "green", late: "amber", absence: "red" };
const localToday = () => new Date().toLocaleDateString("en-CA");

/** Overtime, lateness and absences of a month, and what they change on the pay. */
export function TimeTab() {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const canWrite = useAuth().user!.role !== "employee";
  const filter = useServerFilter({ month: localToday().slice(0, 7) });
  const [dialog, setDialog] = useState<"new" | TimeEntry | null>(null);
  const [error, setError] = useState("");
  const month = filter.bar.value.month || localToday().slice(0, 7);

  const list = useQuery({ queryKey: ["work-time", filter.params], queryFn: () => listTime(filter.params) });
  const summary = useQuery({ queryKey: ["work-time", "summary", month], queryFn: () => timeSummary(month) });
  const settings = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const employees = useQuery({ queryKey: ["employees", "active"], queryFn: () => listEmployees({ active_only: true, page_size: 100 }) });
  const people = employees.data?.results ?? [];
  const label = (rows: { code: string; label: string }[] | undefined, code: string) => rows?.find((r) => r.code === code)?.label ?? code;

  const refresh = () => { for (const k of ["work-time", "payroll-run", "payroll-runs"]) qc.invalidateQueries({ queryKey: [k] }); };
  const remove = useMutation({ mutationFn: deleteTime, onSuccess: () => { setError(""); refresh(); }, onError: (e) => setError(apiError(e, t("pay.couldNotSave"))) });
  const effects = (summary.data ?? []).filter((s) => (s.added || s.removed || s.over_weekly_cap) && (!filter.bar.value.employee || String(s.employee) === filter.bar.value.employee));

  return (
    <div className="space-y-5">
      <p className="text-sm text-text-2">{t("pt.sub")}</p>
      <FilterBar {...filter.bar} count={list.data?.count} defs={[
        { key: "month", type: "month", label: t("pt.month") },
        { key: "employee", type: "select", label: t("pay.employee"), options: people.map((e) => ({ value: String(e.id), label: e.full_name })) },
        { key: "kind", type: "select", label: t("pt.kind"), options: KINDS.map((k) => ({ value: k, label: t(`pt.kind.${k}`) })) },
        { key: "justified", type: "select", label: t("pt.justified"), options: [{ value: "1", label: t("common.yes") }, { value: "0", label: t("common.no") }] },
      ]}>
        {canWrite && <Button onClick={() => { setError(""); setDialog("new"); }}><Clock className="h-4 w-4" /> {t("pt.new")}</Button>}
      </FilterBar>

      {effects.length > 0 && (
        <section className="space-y-2">
          <h3 className="font-semibold">{t("pt.summary")}</h3>
          <Table filter={false}>
            <THead><tr><Th>{t("pay.employee")}</Th><Th className="text-end">{t("pt.kind.overtime")}</Th><Th className="text-end">{t("pt.kind.late")}</Th>
              <Th className="text-end">{t("pt.kind.absence")}</Th><Th className="text-end">{t("pt.added")}</Th><Th className="text-end">{t("pt.removed")}</Th></tr></THead>
            <TBody>
              {effects.map((s) => (
                <tr key={s.employee}>
                  <Td className="font-medium">{s.employee_name}
                    {s.over_weekly_cap && <span className="mt-1 flex items-center gap-1 text-xs font-normal text-warning"><AlertTriangle className="h-3.5 w-3.5" /> {t("pt.cap")}</span>}</Td>
                  <Td className="text-end">{s.overtime_hours ? `${s.overtime_hours} h` : "—"}</Td>
                  <Td className="text-end">{s.late_hours ? `${s.late_hours} h` : "—"}</Td>
                  <Td className="text-end">{s.absence_days ? `${s.absence_days} ${t("hr.dayUnit")}` : "—"}</Td>
                  <Td className="text-end">{s.added ? `+ ${formatTnd(s.added)}` : "—"}</Td>
                  <Td className="text-end">{s.removed ? `− ${formatTnd(s.removed)}` : "—"}</Td>
                </tr>
              ))}
            </TBody>
          </Table>
        </section>
      )}

      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {list.isLoading ? <TableSkeleton rows={4} /> : (list.data?.results ?? []).length === 0 ? (
        <EmptyState icon={Clock} title={t("pt.empty")} hint={t("pt.sub")} />
      ) : (
        <Table filter={false}>
          <THead><tr><Th>{t("pt.date")}</Th><Th>{t("pay.employee")}</Th><Th>{t("pt.kind")}</Th><Th className="text-end">{t("pt.duration")}</Th><Th>{t("pt.detail")}</Th><Th>{t("pt.justified")}</Th><Th /></tr></THead>
          <TBody>
            {list.data!.results.map((e) => (
              <tr key={e.id}>
                <Td className="whitespace-nowrap">{dayLabel(e.work_date, lang)}{e.end_date && e.end_date !== e.work_date && <> → {dayLabel(e.end_date, lang)}</>}</Td>
                <Td className="font-medium">{e.employee_name}</Td>
                <Td><Badge tone={TONE[e.kind]}>{t(`pt.kind.${e.kind}`)}</Badge></Td>
                <Td className="text-end">{e.kind === "absence" ? `${e.days} ${t("hr.dayUnit")}` : `${e.hours} h`}</Td>
                <Td>{e.kind === "overtime" ? label(settings.data?.overtime_rates, e.rate_code) : e.kind === "absence" ? label(settings.data?.absence_types, e.absence_type) : ""}
                  {(e.certificate_ref || e.note) && <div className="text-xs text-text-3">{[e.certificate_ref, e.note].filter(Boolean).join(" · ")}</div>}
                  {e.certificate_late && <div className="text-xs text-warning">{t("pt.certificateLate")}</div>}</Td>
                <Td>{e.kind === "overtime" ? "—" : e.justified ? t("common.yes") : t("common.no")}</Td>
                <Td className="whitespace-nowrap text-end">{canWrite && (
                  <>
                    <Button size="sm" variant="ghost" aria-label={t("common.edit")} onClick={() => { setError(""); setDialog(e); }}><Pencil className="h-3.5 w-3.5" /></Button>
                    <Button size="sm" variant="ghost" aria-label={t("common.delete")} disabled={remove.isPending}
                      onClick={() => { if (window.confirm(t("pt.confirmDelete"))) remove.mutate(e.id); }}><Trash2 className="h-3.5 w-3.5" /></Button>
                  </>
                )}</Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      <Pager page={filter.page} count={list.data?.count ?? 0} onPage={filter.setPage} />

      <Dialog open={dialog !== null} onClose={() => setDialog(null)} title={t(dialog === "new" ? "pt.new" : "pt.edit")}>
        {dialog && <TimeForm entry={dialog === "new" ? null : dialog} people={people} defaultEmployee={filter.bar.value.employee}
          onDone={() => { setDialog(null); refresh(); }} />}
      </Dialog>
    </div>
  );
}

function TimeForm({ entry, people, defaultEmployee, onDone }: {
  entry: TimeEntry | null; people: { id: number; full_name: string; social_fund: string }[]; defaultEmployee?: string; onDone: () => void;
}) {
  const { t } = useI18n();
  const [f, setF] = useState({
    employee: entry ? String(entry.employee) : defaultEmployee || "", kind: entry?.kind ?? ("overtime" as TimeKind), work_date: entry?.work_date ?? localToday(),
    end_date: entry?.end_date ?? "", hours: entry && entry.kind === "overtime" ? String(entry.hours) : "", minutes: entry && entry.kind === "late" ? String(Math.round(entry.hours * 60)) : "",
    days: entry?.days ? String(entry.days) : "", rate_code: entry?.rate_code ?? "", absence_type: entry?.absence_type ?? "sick", justified: entry?.justified ?? false,
    certificate_ref: entry?.certificate_ref ?? "", certificate_date: entry?.certificate_date ?? "", note: entry?.note ?? "",
  });
  const [error, setError] = useState("");
  const settings = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const usual = useQuery({ queryKey: ["ot-rate", f.work_date], queryFn: () => suggestRate(f.work_date), enabled: f.kind === "overtime" && !!f.work_date });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const type = settings.data?.absence_types.find((a) => a.code === f.absence_type);
  const cnrps = people.find((p) => String(p.id) === f.employee)?.social_fund === "cnrps";
  const canJustify = f.absence_type !== "unjustified";
  const kept = type ? (cnrps ? type.paid_percent_cnrps : type.paid_percent) : 0;

  const save = useMutation({
    mutationFn: () => saveTime(entry?.id ?? null, {
      employee: Number(f.employee), kind: f.kind, work_date: f.work_date, note: f.note, justified: f.kind === "overtime" ? false : f.justified,
      ...(f.kind === "overtime" ? { hours: Number(f.hours), rate_code: f.rate_code || usual.data } : {}),
      ...(f.kind === "late" ? { hours: Math.round(Number(f.minutes) / 60 * 100) / 100 } : {}),
      ...(f.kind === "absence" ? { end_date: f.end_date || f.work_date, days: f.days ? Number(f.days) : null, absence_type: f.absence_type,
        certificate_ref: f.justified ? f.certificate_ref : "", certificate_date: f.justified && f.certificate_date ? f.certificate_date : null } : {}),
    }),
    onSuccess: onDone,
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });

  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
      <Segmented id="pt-kind" value={f.kind} onChange={(kind) => setF((x) => ({ ...x, kind }))} options={KINDS.map((k) => ({ value: k, label: t(`pt.kind.${k}`) }))} />
      <div className="grid grid-cols-2 gap-4">
        <div className="col-span-2 space-y-1.5"><Label htmlFor="pt-emp">{t("pay.employee")}</Label>
          <Select id="pt-emp" required value={f.employee} onChange={set("employee")}>
            <option value="">{t("pay.choose")}</option>{people.map((p) => <option key={p.id} value={p.id}>{p.full_name}</option>)}
          </Select></div>
        <div className="space-y-1.5"><Label htmlFor="pt-date">{t("pt.date")}</Label><Input id="pt-date" type="date" required value={f.work_date} onChange={set("work_date")} /></div>
        {f.kind === "overtime" && (
          <>
            <div className="space-y-1.5"><Label htmlFor="pt-hours">{t("pt.hours")}</Label><Input id="pt-hours" type="number" required min="0.25" max="24" step="0.25" value={f.hours} onChange={set("hours")} /></div>
            <div className="col-span-2 space-y-1.5"><Label htmlFor="pt-rate">{t("pt.rate")}</Label>
              <Select id="pt-rate" value={f.rate_code || usual.data || ""} onChange={set("rate_code")}>
                {(settings.data?.overtime_rates ?? []).map((r) => <option key={r.code} value={r.code}>{r.label}</option>)}
              </Select></div>
          </>
        )}
        {f.kind === "late" && (
          <>
            <div className="space-y-1.5"><Label htmlFor="pt-min">{t("pt.minutes")}</Label><Input id="pt-min" type="number" required min="1" max="720" step="1" value={f.minutes} onChange={set("minutes")} /></div>
            <label className="col-span-2 flex items-center gap-2 text-sm text-text-2"><input type="checkbox" checked={f.justified} onChange={(e) => setF((x) => ({ ...x, justified: e.target.checked }))} /> {t("pt.lateExcused")}</label>
          </>
        )}
        {f.kind === "absence" && (
          <>
            <div className="space-y-1.5"><Label htmlFor="pt-end">{t("pt.until")}</Label><Input id="pt-end" type="date" min={f.work_date} value={f.end_date || f.work_date} onChange={set("end_date")} /></div>
            <div className="space-y-1.5"><Label htmlFor="pt-type">{t("pt.absenceType")}</Label>
              <Select id="pt-type" value={f.absence_type} onChange={set("absence_type")}>
                {(settings.data?.absence_types ?? []).map((a) => <option key={a.code} value={a.code}>{a.label}</option>)}
              </Select></div>
            <div className="space-y-1.5"><Label htmlFor="pt-days">{t("pt.halfDays")}</Label><Input id="pt-days" type="number" min="0.5" step="0.5" value={f.days} onChange={set("days")} /></div>
            {canJustify && <label className="col-span-2 flex items-center gap-2 text-sm text-text-2"><input type="checkbox" checked={f.justified} onChange={(e) => setF((x) => ({ ...x, justified: e.target.checked }))} /> {t("pt.hasCertificate")}</label>}
            {canJustify && f.justified && (
              <>
                <div className="space-y-1.5"><Label htmlFor="pt-ref">{t("pt.certificateRef")}</Label><Input id="pt-ref" maxLength={120} value={f.certificate_ref} onChange={set("certificate_ref")} /></div>
                <div className="space-y-1.5"><Label htmlFor="pt-rec">{t("pt.certificateDate")}</Label><Input id="pt-rec" type="date" value={f.certificate_date} onChange={set("certificate_date")} /></div>
              </>
            )}
            <p className="col-span-2 rounded-md bg-surface-2 p-3 text-xs text-text-2">
              {canJustify && f.justified ? t("pt.keepsPay").replace("{p}", String(kept)) : t("pt.unpaidRule")}
              {f.absence_type === "sick" && !cnrps && <> {t("pt.sickCnam")}</>}
            </p>
          </>
        )}
        <div className="col-span-2 space-y-1.5"><Label htmlFor="pt-note">{t("pt.note")}</Label><Input id="pt-note" maxLength={255} value={f.note} onChange={set("note")} /></div>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
    </form>
  );
}
