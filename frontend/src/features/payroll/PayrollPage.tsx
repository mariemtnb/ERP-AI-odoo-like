import { Fragment, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CalendarPlus, HandCoins, Wallet } from "lucide-react";
import {
  cancelAdvance, createRun, listAdvances, listEmployees, listRuns, payAdvance, requestAdvance, type EmployeeAdvance,
} from "@/api/payroll";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { dayLabel, monthLabel, today } from "@/lib/dates";
import { apiError } from "@/lib/apiError";
import { formatTnd } from "@/lib/tnLabels";
import { MonthPicker } from "@/components/ui/period-picker";
import { useI18n } from "@/lib/i18n";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { STATUS_TONE } from "./status";
import { BonusesTab } from "./BonusesTab";
import { DocumentsTab } from "./DocumentsTab";
import { EmployeesTab } from "./EmployeesTab";
import { HelpTab } from "./HelpTab";
import { RunDetail } from "./RunDetail";
import { TaxTab } from "./TaxTab";
import { TimeTab } from "./TimeTab";


export default function PayrollPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState("employees");

  return (
    <div className="space-y-6">
      <p className="text-sm text-text-3">
        {t("pay.sub")}
      </p>
      <Segmented
        id="payroll-tab"
        value={tab}
        onChange={setTab}
        options={[
          { value: "employees", label: t("pay.tab.employees") },
          { value: "time", label: t("pay.tab.time") },
          { value: "bonuses", label: t("pay.tab.bonuses") },
          { value: "advances", label: t("pay.tab.advances") },
          { value: "runs", label: t("pay.tab.runs") },
          { value: "taxes", label: t("pay.tab.taxes") },
          { value: "documents", label: t("pay.tab.documents") },
          { value: "help", label: t("pay.tab.help") },
        ]}
      />
      {tab === "employees" && <EmployeesTab />}
      {tab === "time" && <TimeTab />}
      {tab === "bonuses" && <BonusesTab />}
      {tab === "taxes" && <TaxTab />}
      {tab === "documents" && <DocumentsTab />}
      {tab === "help" && <HelpTab />}
      {tab === "advances" && <AdvancesTab />}
      {tab === "runs" && <RunsTab />}
    </div>
  );
}

/* ─────────────── advances ─────────────── */

const NEW_ADVANCE = { employee_id: "", kind: "acompte" as "acompte" | "avance", amount: "", monthly_amount: "", reason: "", method: "cash" };

function AdvancesTab() {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(NEW_ADVANCE);
  const [error, setError] = useState("");
  const [detail, setDetail] = useState<number | null>(null);

  const { data, isLoading } = useQuery({ queryKey: ["advances"], queryFn: () => listAdvances({ page_size: 100 }) });
  const list = useListFilter(data?.results, {
    q: (a, v) => matchesText(v, a.number, a.employee_name, a.reason),
    kind: (a, v) => a.kind === v,
    status: (a, v) => a.status === v,
  });
  const { data: emps } = useQuery({ queryKey: ["employees", "active"], queryFn: () => listEmployees({ active_only: true, page_size: 100 }) });

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ["advances"] });
    qc.invalidateQueries({ queryKey: ["employees"] });
  };

  const create = useMutation({
    mutationFn: () => requestAdvance({
      employee_id: Number(form.employee_id), amount: Number(form.amount),
      reason: form.reason, method: form.method, kind: form.kind,
      monthly_amount: form.kind === "avance" && form.monthly_amount ? Number(form.monthly_amount) : null,
    }),
    onSuccess: () => { invalidate(); setOpen(false); setForm(NEW_ADVANCE); setError(""); },
    onError: (e: any) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  const pay = useMutation({ mutationFn: (a: EmployeeAdvance) => payAdvance(a.id), onSuccess: invalidate });
  const cancel = useMutation({ mutationFn: (a: EmployeeAdvance) => cancelAdvance(a.id), onSuccess: invalidate });

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];
  const owed = rows.filter((a) => a.status === "paid").reduce((s, a) => s + Number(a.remaining), 0);
  const chosen = emps?.results.find((e) => String(e.id) === form.employee_id);

  return (
    <div className="space-y-4">
      <p className="text-sm text-text-2">{t("adv.owed")} <strong>{formatTnd(owed)}</strong></p>
      <FilterBar {...list.bar} defs={[
        { key: "q", type: "search", label: t("flt.search") },
        { key: "kind", type: "select", label: t("adv.kind"), options: ["acompte", "avance"].map((k) => ({ value: k, label: t(`adv.kind.${k}`) })) },
        { key: "status", type: "select", label: t("common.status"), options: optionsOf(rows, (a) => a.status, (s) => t(`pay.status.${s}`)) },
      ]}>
        <Button onClick={() => { setError(""); setOpen(true); }}>
          <HandCoins className="h-4 w-4" /> {t("pay.newAdvance")}
        </Button>
      </FilterBar>
      {rows.length === 0 ? (
        <EmptyState icon={HandCoins} title={t("pay.noAdvances")} hint={t("pay.noAdvancesHint")} />
      ) : (
        <Table filter={false}>
          <THead>
            <tr>
              <Th>{t("docs.col.number")}</Th><Th>{t("pay.employee")}</Th><Th>{t("adv.kind")}</Th><Th>{t("inv.reason")}</Th>
              <Th className="text-end">{t("subs.amount")}</Th><Th className="text-end">{t("adv.recovered")}</Th><Th className="text-end">{t("pay.leftToRecover")}</Th><Th className="text-end">{t("adv.next")}</Th>
              <Th>{t("common.status")}</Th><Th />
            </tr>
          </THead>
          <TBody>
            {list.rows.map((a) => (
              <Fragment key={a.id}>
              <tr>
                <Td className="font-medium">{a.number}</Td>
                <Td>{a.employee_name}</Td>
                <Td>{t(`adv.kind.${a.kind}`)}</Td>
                <Td>{a.reason || "—"}</Td>
                <Td className="text-end">{formatTnd(a.amount)}</Td>
                <Td className="text-end">{Number(a.recovered_amount) > 0 ? formatTnd(a.recovered_amount) : "—"}</Td>
                <Td className="text-end">{a.status === "paid" ? formatTnd(a.remaining) : "—"}</Td>
                <Td className="text-end">{a.status === "paid" && a.planned_amount > 0 ? <>{formatTnd(a.planned_amount)}{a.months_left && a.months_left > 1 ? <span className="block text-xs text-text-3">{a.months_left} {t("adv.monthsLeft")}</span> : null}</> : "—"}</Td>
                <Td><Badge tone={STATUS_TONE[a.status] ?? "employee"}>{t(`pay.status.${a.status}`)}</Badge></Td>
                <Td className="text-right">
                  {a.recoveries.length > 0 && <Button size="sm" variant="ghost" aria-expanded={detail === a.id} onClick={() => setDetail(detail === a.id ? null : a.id)}>{t("adv.history")}</Button>}
                  {a.status === "pending" && (
                    <>
                      <Button size="sm" onClick={() => pay.mutate(a)}>{t("pay.pay")}</Button>
                      <Button size="sm" variant="ghost" className="ml-1" onClick={() => cancel.mutate(a)}>{t("common.cancel")}</Button>
                    </>
                  )}
                </Td>
              </tr>
              {detail === a.id && (
                <tr><Td colSpan={10} className="bg-surface-2/50">
                  <ul className="space-y-1 text-sm">
                    {a.paid_at && <li>{dayLabel(a.paid_at, lang)} · {t("adv.given")} <strong>{formatTnd(a.amount)}</strong></li>}
                    {a.recoveries.map((r, i) => <li key={i}>{r.month ? monthLabel(r.month, lang) : "—"} · {t("adv.takenBack")} <strong>{formatTnd(r.amount)}</strong>{r.status === "draft" && ` (${t("pay.status.draft")})`}</li>)}
                  </ul>
                </Td></tr>
              )}
              </Fragment>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={t("pay.newAdvanceTitle")}>
        <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="space-y-1.5">
            <Label htmlFor="a-emp">{t("pay.employee")}</Label>
            <Select id="a-emp" value={form.employee_id} onChange={(e) => setForm((f) => ({ ...f, employee_id: e.target.value }))} required>
              <option value="">{t("pay.choose")}</option>
              {(emps?.results ?? []).map((e) => <option key={e.id} value={e.id}>{e.full_name}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5"><Label htmlFor="a-kind">{t("adv.kind")}</Label>
            <Select id="a-kind" value={form.kind} onChange={(e) => setForm((f) => ({ ...f, kind: e.target.value as "acompte" | "avance" }))}>
              <option value="acompte">{t("adv.kind.acompte")}</option><option value="avance">{t("adv.kind.avance")}</option>
            </Select>
            <p className="text-xs text-text-3">{t(`adv.hint.${form.kind}`)}</p></div>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5"><Label htmlFor="a-amt">{t("subs.amount")}</Label>
              <Input id="a-amt" type="number" step="0.001" min="0" value={form.amount} onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))} required /></div>
            <div className="space-y-1.5"><Label htmlFor="a-method">{t("pay.method")}</Label>
              <Select id="a-method" value={form.method} onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}>
                <option value="cash">{t("pay.methodCash")}</option><option value="bank_transfer">{t("pay.methodBank")}</option>
              </Select></div>
          </div>
          {form.kind === "avance" && (
            <div className="space-y-1.5"><Label htmlFor="a-monthly">{t("adv.monthly")}</Label>
              <Input id="a-monthly" type="number" step="0.001" min="0" value={form.monthly_amount} onChange={(e) => setForm((f) => ({ ...f, monthly_amount: e.target.value }))}
                placeholder={chosen ? String(Math.round(Number(chosen.base_salary) * 100) / 1000) : ""} /></div>
          )}
          <div className="space-y-1.5"><Label htmlFor="a-reason">{t("inv.reason")}</Label>
            <Input id="a-reason" value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} placeholder={t("pay.reasonPlaceholder")} /></div>
          <p className="text-xs text-text-3">{t("adv.note")}</p>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={create.isPending}>
            {create.isPending ? t("common.saving") : t("pay.recordAdvance")}
          </Button>
        </form>
      </Dialog>
    </div>
  );
}

/* ─────────────── pay runs ─────────────── */

function RunsTab() {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [month, setMonth] = useState(today().slice(0, 7));
  const [detailId, setDetailId] = useState<number | null>(null);
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({ queryKey: ["payroll-runs"], queryFn: () => listRuns({ page_size: 100 }) });
  const list = useListFilter(data?.results, {
    year: (r, v) => r.period_month.startsWith(v),
    status: (r, v) => r.status === v,
  });

  const create = useMutation({
    mutationFn: () => createRun({ period_month: `${month}-01` }),
    onSuccess: (run) => {
      qc.invalidateQueries({ queryKey: ["payroll-runs"] });
      setOpen(false); setError(""); setDetailId(run.id);
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.createRunError")),
  });

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];

  return (
    <div className="space-y-4">
      <FilterBar {...list.bar} defs={[
        { key: "year", type: "select", label: t("fs.year"), options: optionsOf(rows, (r) => r.period_month.slice(0, 4)) },
        { key: "status", type: "select", label: t("common.status"), options: optionsOf(rows, (r) => r.status, (s) => t(`pay.status.${s}`)) },
      ]}>
        <Button onClick={() => { setError(""); setOpen(true); }}>
          <CalendarPlus className="h-4 w-4" /> {t("pay.newRun")}
        </Button>
      </FilterBar>
      {rows.length === 0 ? (
        <EmptyState icon={Wallet} title={t("pay.noRuns")} hint={t("pay.noRunsHint")} />
      ) : (
        <Table filter={false}>
          <THead>
            <tr>
              <Th>{t("pay.run")}</Th><Th>{t("pay.period")}</Th><Th className="text-right">{t("pay.staff")}</Th>
              <Th className="text-right">{t("pay.netTotal")}</Th><Th>{t("common.status")}</Th>
            </tr>
          </THead>
          <TBody>
            {list.rows.map((r) => (
              <tr key={r.id} className="cursor-pointer" onClick={() => setDetailId(r.id)}>
                <Td className="font-medium">{r.number}</Td>
                <Td>{monthLabel(r.period_month, lang)}</Td>
                <Td className="text-right">{r.employee_count}</Td>
                <Td className="text-right">{formatTnd(r.net_total)}</Td>
                <Td><Badge tone={STATUS_TONE[r.status] ?? "employee"}>{t(`pay.status.${r.status}`)}</Badge></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={t("pay.newRun")}>
        <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="space-y-1.5">
            <p className="text-sm font-medium text-text-2">{t("pay.month")}</p>
            <MonthPicker value={month} onChange={setMonth} />
          </div>
          <p className="text-xs text-text-3">{t("bn.runNote")}</p>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={create.isPending}>
            {create.isPending ? t("pay.creating") : t("pay.createRun")}
          </Button>
        </form>
      </Dialog>

      <RunDetail id={detailId} onClose={() => setDetailId(null)} />
    </div>
  );
}
