import { Fragment, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { ChevronDown, FileDown, HandCoins, Plus, Trash2 } from "lucide-react";
import { addOvertime, getPayrollSettings } from "@/api/labourLaw";
import { addPayslipLine, approveRun, getRun, payRun, removePayslipLine, type Payslip } from "@/api/payroll";
import { recoverAdvances, saveFile } from "@/api/payAutomation";
import { addItem, listItems } from "@/api/workTime";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { apiError } from "@/lib/apiError";
import { monthLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { amount, formatTnd } from "@/lib/tnLabels";
import { PayBreakdown } from "./PayBreakdown";
import { SalaryTransferPanel } from "./SalaryTransferPanel";
import { STATUS_TONE } from "./status";

const dash = (n: string | number) => (Number(n) > 0 ? amount(n) : "—");

export function RunDetail({ id, onClose }: { id: number | null; onClose: () => void }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const canWrite = useAuth().user!.role !== "employee";
  const [error, setError] = useState("");
  const [openSlip, setOpenSlip] = useState<number | null>(null);

  const { data: run } = useQuery({ queryKey: ["payroll-run", id], queryFn: () => getRun(id!), enabled: id !== null });
  const invalidate = () => { for (const k of ["payroll-runs", "payroll-run", "employees", "advances", "back-pay", "pay-taxes", "tax-steps"]) qc.invalidateQueries({ queryKey: [k] }); };
  const fail = (fallback: string) => (e: unknown) => setError(apiError(e, t(fallback)));

  const approve = useMutation({ mutationFn: () => approveRun(id!), onSuccess: invalidate, onError: fail("pay.couldNotApprove") });
  const pay = useMutation({ mutationFn: () => payRun(id!, { method: "bank_transfer" }), onSuccess: invalidate, onError: fail("pay.couldNotPay") });
  const removeLine = useMutation({ mutationFn: removePayslipLine, onSuccess: invalidate, onError: fail("pay.addLineError") });

  const save = (url: string, name: string) => { setError(""); saveFile(url, name).catch((e) => setError(e.message || t("common.requestFailed"))); };

  if (!run) return <Dialog open={id !== null} onClose={onClose} title={t("pay.payRun")}><TableSkeleton rows={3} /></Dialog>;
  const draft = run.status === "draft" && canWrite;

  return (
    <Dialog open={id !== null} onClose={onClose} title={`${run.number} · ${monthLabel(run.period_month, lang)}`} className="max-w-6xl">
      <div className="space-y-4">
        <div className="flex flex-wrap items-center gap-3">
          <Badge tone={STATUS_TONE[run.status] ?? "employee"}>{t(`pay.status.${run.status}`)}</Badge>
          <span className="text-sm text-text-2">{t("pay.netTotalLabel")} <strong>{formatTnd(run.net_total)}</strong></span>
          {run.journal_entry_number && <span className="text-xs text-text-3">{t("pay.postedAs")} {run.journal_entry_number}</span>}
          {canWrite && <Button size="sm" variant="secondary" className="ms-auto" onClick={() => save(`/payroll/runs/${run.id}/payslips`, `bulletins-${run.period_month.slice(0, 7)}.pdf`)}><FileDown className="h-3.5 w-3.5" /> {t("pd2.allPayslips")}</Button>}
        </div>

        <Table>
          <THead>
            <tr>
              <Th>{t("pay.employee")}</Th><Th className="text-end">{t("pay.base")}</Th><Th className="text-end">{t("pay.bonus")}</Th>
              <Th className="text-end">{t("ps.timeOff")}</Th><Th className="text-end">{t("ps.social")}</Th><Th className="text-end">{t("ps.irppCss")}</Th>
              <Th className="text-end">{t("pay.deductions")}</Th><Th className="text-end">{t("pay.net")}</Th><Th />
            </tr>
          </THead>
          <TBody>
            {(run.payslips ?? []).map((p) => (
              <Fragment key={p.id}>
                <tr className="cursor-pointer" onClick={() => { setError(""); setOpenSlip(openSlip === p.id ? null : p.id); }}>
                  <Td className="font-medium">{p.employee_name}</Td>
                  <Td className="whitespace-nowrap text-end">{amount(p.base_salary)}</Td>
                  <Td className="whitespace-nowrap text-end">{dash(p.earnings_total)}</Td>
                  <Td className="whitespace-nowrap text-end">{dash(p.absence_total)}</Td>
                  <Td className="whitespace-nowrap text-end">{dash(p.cnss_employee)}</Td>
                  <Td className="whitespace-nowrap text-end">{dash(Number(p.irpp) + Number(p.css))}</Td>
                  <Td className="whitespace-nowrap text-end">{dash(Number(p.deductions_total) + Number(p.advance_recovered))}</Td>
                  <Td className="whitespace-nowrap text-end font-semibold text-text">{amount(p.net_pay)}</Td>
                  <Td className="whitespace-nowrap text-end">
                    <Button size="sm" variant="ghost" aria-expanded={openSlip === p.id}>{t("ps.detail")} <ChevronDown className={`h-3.5 w-3.5 transition-transform ${openSlip === p.id ? "rotate-180" : ""}`} /></Button>
                  </Td>
                </tr>
                {openSlip === p.id && (
                  <tr><Td colSpan={9} className="bg-surface-2/50">
                    <SlipDetail slip={p} draft={draft} onPrint={canWrite ? () => save(`/payroll/payslips/${p.id}/pdf`, `bulletin-${p.employee_name}-${run.period_month.slice(0, 7)}.pdf`) : undefined} onError={(e) => setError(apiError(e, t("common.requestFailed")))} onChange={invalidate} onRemove={(l) => removeLine.mutate(l)} />
                  </Td></tr>
                )}
              </Fragment>
            ))}
          </TBody>
        </Table>

        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        <div className="flex gap-2">
          {draft && <Button onClick={() => approve.mutate()} disabled={approve.isPending}>{approve.isPending ? t("pay.posting") : t("pay.approvePost")}</Button>}
          {canWrite && run.status === "approved" && <Button onClick={() => pay.mutate()} disabled={pay.isPending}>{pay.isPending ? t("pay.paying") : t("pay.markPaid")}</Button>}
        </div>
        {canWrite && run.status !== "draft" && <SalaryTransferPanel key={run.id} runId={run.id} period={run.period_month} />}
      </div>
    </Dialog>
  );
}

function SlipDetail({ slip, draft, onPrint, onError, onChange, onRemove }: { slip: Payslip; draft: boolean; onPrint?: () => void; onError: (e: unknown) => void; onChange: () => void; onRemove: (line: number) => void }) {
  const { t } = useI18n();
  const lines = slip.lines ?? [];
  const [none, setNone] = useState(false);
  const recover = useMutation({ mutationFn: () => recoverAdvances(slip.id), onSuccess: (r) => { setNone(r.added === 0); onChange(); }, onError });
  const manual = lines.filter((l) => !l.auto && !l.employee_advance_id);
  return (
    <div className="grid gap-6 whitespace-normal py-2 lg:grid-cols-2">
      <div>
        <p className="mb-2 font-medium text-text">{t("ps.detailTitle")}</p>
        <PayBreakdown b={{
          base: Number(slip.base_salary), gross: Number(slip.gross_pay), social: slip.social_detail, taxable: Number(slip.taxable_base),
          irpp: Number(slip.irpp), css: Number(slip.css), net: Number(slip.net_pay),
          gross_lines: lines.filter((l) => l.type !== "deduction").map((l) => ({ label: l.label, amount: (l.type === "reduction" ? -1 : 1) * Number(l.amount), note: l.auto ? t(l.kind === "recurring" || l.kind === "backpay" ? "bn.autoLine" : "ps.autoLine") : undefined })),
          net_lines: lines.filter((l) => l.type === "deduction").map((l) => ({ label: l.label, amount: Number(l.amount) })),
        }} />
        <p className="mt-3 text-xs text-text-3">{slip.social_label} · {t("ll.leaveBalance")} : {slip.leave_balance ?? 0} {t("hr.dayUnit")}</p>
        <div className="mt-3 flex flex-wrap items-center gap-2">
          {onPrint && <Button size="sm" variant="secondary" onClick={onPrint}><FileDown className="h-3.5 w-3.5" /> {t("pd2.payslip")}</Button>}
          {draft && <Button size="sm" variant="ghost" disabled={recover.isPending} onClick={() => recover.mutate()}><HandCoins className="h-3.5 w-3.5" /> {t("adv.recoverNow")}</Button>}
          {none && <span role="status" className="text-xs text-text-3">{t("adv.nothing")}</span>}
        </div>
      </div>
      {draft && (
        <div className="space-y-4">
          {manual.length > 0 && (
            <ul className="divide-y divide-stroke-soft">
              {manual.map((l) => (
                <li key={l.id} className="flex items-center justify-between gap-2 py-1.5 text-sm">
                  <span>{l.label}</span>
                  <span className="flex items-center gap-1">{l.type === "deduction" ? "−" : "+"} {formatTnd(l.amount)}
                    <Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => onRemove(l.id)}><Trash2 className="h-3.5 w-3.5" /></Button></span>
                </li>
              ))}
            </ul>
          )}
          <LineForm key={lines.length} slip={slip} onDone={onChange} />
        </div>
      )}
    </div>
  );
}

function LineForm({ slip, onDone }: { slip: Payslip; onDone: () => void }) {
  const { t } = useI18n();
  const items = useQuery({ queryKey: ["payroll-items"], queryFn: listItems }).data?.filter((i) => i.is_active) ?? [];
  const settings = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const rates = settings.data?.overtime_rates ?? [];
  const [pick, setPick] = useState("");
  const [f, setF] = useState({ value: "", score: "100", type: "earning", label: "", hours: "", rate: "" });
  const [error, setError] = useState("");
  const choice = pick || String(items[0]?.id ?? "free");
  const item = items.find((i) => String(i.id) === choice);
  const value = f.value === "" && item ? (item.default_value ? String(item.default_value) : "") : f.value;
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));

  const add = useMutation({
    mutationFn: async () => {
      if (choice === "overtime") return addOvertime(slip.id, Number(f.hours), f.rate || rates[0]?.code);
      if (item) return addItem(slip.id, { item: item.id, value: Number(value), score: item.calc === "score" ? Number(f.score) : undefined });
      return addPayslipLine(slip.id, { type: f.type, label: f.label, amount: Number(value), is_bonus: f.type === "earning" });
    },
    onSuccess: () => { setError(""); onDone(); },
    onError: (e) => setError(apiError(e, t("pay.addLineError"))),
  });
  const ready = choice === "overtime" ? Number(f.hours) > 0 : Number(value) > 0 && (item ? true : !!f.label);

  return (
    <form className="space-y-3 rounded-md bg-surface-2 p-3" onSubmit={(e) => { e.preventDefault(); if (ready) add.mutate(); }}>
      <div className="grid gap-3 sm:grid-cols-2">
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="l-item">{t("ps.item")}</Label>
          <Select id="l-item" value={choice} onChange={(e) => { setPick(e.target.value); setF((x) => ({ ...x, value: "" })); }}>
            {items.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
            <option value="overtime">{t("ll.overtime")}</option>
            <option value="free">{t("ps.free")}</option>
          </Select></div>
        {choice === "overtime" ? (
          <>
            <div className="space-y-1.5"><Label htmlFor="l-rate">{t("ll.ratePct")}</Label>
              <Select id="l-rate" value={f.rate || rates[0]?.code || ""} onChange={set("rate")}>{rates.map((r) => <option key={r.code} value={r.code}>{r.label}</option>)}</Select></div>
            <div className="space-y-1.5"><Label htmlFor="l-hours">{t("ll.hours")}</Label><Input id="l-hours" type="number" step="0.25" min="0" value={f.hours} onChange={set("hours")} /></div>
          </>
        ) : (
          <>
            {!item && (
              <>
                <div className="space-y-1.5"><Label htmlFor="l-type">{t("it.type")}</Label>
                  <Select id="l-type" value={f.type} onChange={set("type")}><option value="earning">{t("it.type.earning")}</option><option value="deduction">{t("it.type.deduction")}</option></Select></div>
                <div className="space-y-1.5"><Label htmlFor="l-label">{t("pay.label")}</Label><Input id="l-label" value={f.label} onChange={set("label")} placeholder={t("pay.linePlaceholder")} /></div>
              </>
            )}
            <div className="space-y-1.5"><Label htmlFor="l-amt">{t(item && item.calc !== "fixed" ? "ps.value.percent" : "ps.value.fixed")}</Label>
              <Input id="l-amt" type="number" step="0.001" min="0" value={value} onChange={set("value")} /></div>
            {item?.calc === "score" && <div className="space-y-1.5"><Label htmlFor="l-score">{t("ps.score")}</Label><Input id="l-score" type="number" step="1" min="0" max="200" value={f.score} onChange={set("score")} /></div>}
          </>
        )}
      </div>
      {item && item.calc !== "fixed" && Number(value) > 0 && (
        <p className="text-xs text-text-2">
          {(item.calc === "score" ? t("ps.scoreFormula") : "{base} × {rate} % = {total}")
            .replace("{base}", formatTnd(slip.base_salary)).replace("{rate}", value).replace("{score}", f.score)
            .replace("{total}", formatTnd(Number(slip.base_salary) * Number(value) / 100 * (item.calc === "score" ? Number(f.score) / 100 : 1)))}
        </p>
      )}
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button size="sm" type="submit" disabled={!ready || add.isPending}><Plus className="h-3.5 w-3.5" /> {t("common.add")}</Button>
    </form>
  );
}
