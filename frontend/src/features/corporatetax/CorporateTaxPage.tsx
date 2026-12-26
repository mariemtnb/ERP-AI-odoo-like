import { today } from "@/lib/dates";
import { useEffect, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { FileDown, Lock, Plus, RefreshCw, Send, Trash2, Wallet } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  createReturn, downloadOfficialInstallment, downloadOfficialReturn, downloadReturnPdf, generateInstallments, getCorporateTaxYear, payInstallment, returnAction,
  type AdjustmentRow, type CorporateTaxData, type CorporateTaxReturn, type Installment,
} from "@/api/corporateTax";
import { listBankAccounts } from "@/api/tunisia";
import { formatTnd } from "@/lib/tnLabels";
import { Link } from "react-router-dom";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { draft: "sky", locked: "amber", filed: "violet", paid: "green", pending: "sky" };

export default function CorporateTaxPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear - 1);
  const [error, setError] = useState("");
  const q = useQuery({ queryKey: ["corporate-tax", year], queryFn: () => getCorporateTaxYear(year) });
  const refresh = () => qc.invalidateQueries({ queryKey: ["corporate-tax"] });
  const fail = (e: any) => setError(e?.response?.data?.detail ?? e?.response?.data?.message ?? t("common.requestFailed"));

  return (
    <div className="space-y-8">
      <PageHead title={t("cit.title")} sub={t("cit.sub")} />
      <div className="w-32">
        <Label htmlFor="cit-year">{t("cit.year")}</Label>
        <Select id="cit-year" value={String(year)} onChange={(e) => { setError(""); setYear(Number(e.target.value)); }}>
          {[1, 0, -1, -2, -3].map((i) => <option key={i} value={thisYear + i}>{thisYear + i}</option>)}
        </Select>
      </div>
      {error && <p className="text-sm text-danger">{error}</p>}

      {q.isLoading || !q.data ? <TableSkeleton rows={8} /> : (
        <>
          <Installments year={year} data={q.data} onChanged={refresh} onError={fail} />
          <AnnualReturn year={year} ret={q.data.return} preview={q.data.preview} onChanged={refresh} onError={fail} />
        </>
      )}
    </div>
  );
}

// ------------------------------------------------------------- acomptes

function Installments({ year, data, onChanged, onError }: {
  year: number; data: { installments: Installment[]; previous_return: { tax_due: string; status: string } | null; withholdings_available: number };
  onChanged: () => void; onError: (e: unknown) => void;
}) {
  const { t } = useI18n();
  const [base, setBase] = useState("");
  const [paying, setPaying] = useState<Installment | null>(null);
  const prevLocked = data.previous_return && data.previous_return.status !== "draft";
  const gen = useMutation({
    mutationFn: () => generateInstallments(year, prevLocked ? undefined : Number(base)),
    onSuccess: onChanged, onError,
  });

  return (
    <section className="space-y-3">
      <h2 className="text-lg font-semibold">{t("cit.installments")} {year}</h2>
      <p className="text-sm text-text-3">{t("cit.installmentsSub")}</p>
      {data.installments.length === 0 ? (
        <div className="flex flex-wrap items-end gap-3 rounded-lg border border-border p-3">
          {prevLocked ? (
            <span className="text-sm">{t("cit.baseFromReturn")} {year - 1} : <strong>{formatTnd(Number(data.previous_return!.tax_due))}</strong></span>
          ) : (
            <div className="space-y-1">
              <Label htmlFor="cit-base">{t("cit.baseManual")} {year - 1}</Label>
              <Input id="cit-base" className="w-48" type="number" step="0.001" min="0" value={base} onChange={(e) => setBase(e.target.value)} />
            </div>
          )}
          <Button onClick={() => gen.mutate()} disabled={gen.isPending || (!prevLocked && base === "")}>
            <Plus className="h-4 w-4" /> {t("cit.generate")}
          </Button>
        </div>
      ) : (
        <Table>
          <THead>
            <tr><Th>N°</Th><Th>{t("fc.due")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th className="text-end">{t("cit.withheldImputed")}</Th>
              <Th className="text-end">{t("cit.paid")}</Th><Th>{t("decl.status")}</Th><Th /></tr>
          </THead>
          <TBody>
            {data.installments.map((i) => (
              <tr key={i.id}>
                <Td>{i.number} <span className="text-xs text-text-3">({i.rate} % × {formatTnd(i.base_tax)})</span></Td>
                <Td>{i.due_date}</Td>
                <Td className="text-end">{formatTnd(i.amount)}</Td>
                <Td className="text-end">{i.withholdings_imputed > 0 ? formatTnd(i.withholdings_imputed) : "—"}</Td>
                <Td className="text-end">{i.status === "paid" ? formatTnd(i.paid_amount) : "—"}</Td>
                <Td>
                  <Badge tone={TONE[i.status]}>{t(`cit.st.${i.status}`)}</Badge>
                  {i.is_late && <Badge tone="red" className="ms-2">{t("decl.late")}</Badge>}
                  {i.paid_at && <span className="ms-2 text-xs text-text-3">{i.paid_at}{i.receipt_number ? ` · ${i.receipt_number}` : ""}</span>}
                </Td>
                <Td className="text-end">{i.status !== "paid" && <Button size="sm" onClick={() => setPaying(i)}><Wallet className="h-4 w-4" /> {t("decl.pay")}</Button>} <Button size="sm" variant="ghost" onClick={() => downloadOfficialInstallment(i)}><FileDown className="h-4 w-4" /> {t("form.official")}</Button></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      {paying && (
        <PayDialog
          title={`${t("cit.installment")} ${paying.number}/${year} — ${formatTnd(paying.amount)}`}
          withholdings={Math.min(data.withholdings_available, paying.amount)}
          onClose={() => setPaying(null)}
          onSubmit={(body) => payInstallment(paying.id, body).then(() => { setPaying(null); onChanged(); }).catch(onError)}
        />
      )}
    </section>
  );
}

// --------------------------------------------------------- annual return

function AnnualReturn({ year, ret, preview, onChanged, onError }: {
  year: number; ret: CorporateTaxReturn | null; preview: CorporateTaxData | null; onChanged: () => void; onError: (e: unknown) => void;
}) {
  const { t } = useI18n();
  const [addBacks, setAddBacks] = useState<AdjustmentRow[]>([]);
  const [deductions, setDeductions] = useState<AdjustmentRow[]>([]);
  const [step, setStep] = useState<"file" | "pay" | null>(null);
  const yearOver = year < new Date().getFullYear();

  useEffect(() => {
    setAddBacks((ret?.adjustments.add_backs ?? []).filter((a) => !a.auto));
    setDeductions(ret?.adjustments.deductions ?? []);
  }, [ret?.id, ret?.status]);

  const run = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: () => { setStep(null); onChanged(); }, onError });
  const d = ret?.data ?? preview;

  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <h2 className="text-lg font-semibold">{t("cit.return")} {year}</h2>
        {ret ? <Badge tone={TONE[ret.status]}>{t(`decl.st.${ret.status}`)}</Badge> : <Badge tone="neutral">{t("cit.preview")}</Badge>}
        {ret && <span className="text-sm text-text-3">{t("decl.dueDate")} {ret.due_date}</span>}
      </div>
      {!d ? null : (
        <div className="grid gap-4 lg:grid-cols-2">
          <Block title={t("cit.result")} rows={[
            [t("cit.income"), d.total_income], [t("cit.expenses"), -d.total_expenses],
            [t("cit.accounting"), d.accounting_result, true],
            ...d.add_backs.map((a) => [`+ ${a.label}`, a.amount] as Row),
            ...d.deductions.map((a) => [`− ${a.label}`, -a.amount] as Row),
            [t("cit.fiscal"), d.fiscal_result, true], [t("cit.taxable"), d.taxable_result, true],
          ]} />
          <Block title={t("cit.liquidation")} rows={[
            [`${t("cit.tax")} (${d.rate} %)`, d.corporate_tax],
            [`${t("cit.minimum")} (${formatTnd(d.turnover_ttc)} TTC)`, d.minimum_tax],
            [d.minimum_applies ? t("cit.dueMinimum") : t("cit.due"), d.tax_due, true],
            [t("cit.installmentsPaid"), -d.installments_paid],
            [t("cit.withholdings"), -d.withholdings],
            [d.balance >= 0 ? t("cit.balanceToPay") : t("cit.excess"), Math.abs(d.balance), true],
            ["CSS", d.css],
            [t("cit.toPay"), d.to_pay, true],
          ]} />
        </div>
      )}

      {d && (d.cash_payments?.count ?? 0) > 0 && (
        <p className="text-sm text-amber-500">
          {t("cit.cashNote").replace("{n}", String(d.cash_payments!.count)).replace("{amount}", formatTnd(d.cash_payments!.amount)).replace("{fine}", formatTnd(d.cash_payments!.fine))}{" "}
          <Link to="/cash-payments" className="underline">{t("nav.cash")}</Link>
        </p>
      )}
      {ret?.status === "draft" && (
        <div className="grid gap-4 lg:grid-cols-2">
          <AdjEditor title={t("cit.addBacks")} hint={t("cit.addBacksHint")} rows={addBacks} onChange={setAddBacks} />
          <AdjEditor title={t("cit.deductions")} hint={t("cit.deductionsHint")} rows={deductions} onChange={setDeductions} />
        </div>
      )}

      <div className="flex flex-wrap gap-2">
        {!ret && (
          <Button onClick={() => run.mutate(() => createReturn(year))} disabled={!yearOver || run.isPending} title={yearOver ? "" : t("cit.yearNotOver")}>
            <Plus className="h-4 w-4" /> {t("decl.prepare")}
          </Button>
        )}
        {!ret && !yearOver && <span className="self-center text-sm text-text-3">{t("cit.yearNotOver")}</span>}
        {ret && <Button variant="outline" onClick={() => downloadReturnPdf(ret)}><FileDown className="h-4 w-4" /> PDF</Button>}
        {ret && <Button variant="outline" onClick={() => downloadOfficialReturn(ret)}><FileDown className="h-4 w-4" /> {t("form.official")}</Button>}
        {ret?.status === "draft" && (
          <>
            <Button variant="outline" disabled={run.isPending}
              onClick={() => run.mutate(() => returnAction(ret.id, "refresh", { adjustments: { add_backs: addBacks.filter((a) => a.label), deductions: deductions.filter((a) => a.label) } }))}>
              <RefreshCw className="h-4 w-4" /> {t("decl.recompute")}
            </Button>
            <Button disabled={run.isPending} onClick={() => run.mutate(() => returnAction(ret.id, "lock"))}><Lock className="h-4 w-4" /> {t("cit.lock")}</Button>
          </>
        )}
        {ret?.status === "locked" && <Button variant="outline" onClick={() => setStep("file")}><Send className="h-4 w-4" /> {t("decl.file")}</Button>}
        {(ret?.status === "locked" || ret?.status === "filed") && <Button onClick={() => setStep("pay")}><Wallet className="h-4 w-4" /> {t("cit.settle")}</Button>}
        {ret?.paid_at && <span className="self-center text-sm text-text-3">{t("decl.paidOn")} {ret.paid_at}{ret.receipt_number ? ` · ${ret.receipt_number}` : ""}</span>}
      </div>
      {ret?.status === "draft" && <p className="text-xs text-text-3">{t("cit.lockHint")}</p>}

      {step === "file" && ret && (
        <Dialog open onClose={() => setStep(null)} title={t("decl.file")} className="max-w-sm">
          <FileForm onSubmit={(filed_at) => run.mutate(() => returnAction(ret.id, "file", { filed_at }))} />
        </Dialog>
      )}
      {step === "pay" && ret && (
        <PayDialog title={`${t("cit.settle")} ${year} — ${formatTnd(ret.to_pay)}`} onClose={() => setStep(null)}
          onSubmit={(body) => run.mutateAsync(() => returnAction(ret.id, "pay", body))} />
      )}
    </section>
  );
}

type Row = [string, number, boolean?];

function Block({ title, rows }: { title: string; rows: Row[] }) {
  return (
    <div className="rounded-xl border border-border bg-surface-card p-3">
      <div className="mb-2 text-xs uppercase tracking-wide text-text-3">{title}</div>
      {rows.map(([k, v, strong], i) => (
        <div key={i} className={`flex justify-between py-1 ${strong ? "border-t border-border font-semibold" : "text-sm"}`}>
          <span className={strong ? "" : "text-text-2"}>{k}</span><span>{formatTnd(v || 0)}</span>
        </div>
      ))}
    </div>
  );
}

function AdjEditor({ title, hint, rows, onChange }: { title: string; hint: string; rows: AdjustmentRow[]; onChange: (r: AdjustmentRow[]) => void }) {
  const { t } = useI18n();
  return (
    <div className="space-y-2 rounded-lg border border-border p-3">
      <div className="font-medium">{title}</div>
      <p className="text-xs text-text-3">{hint}</p>
      {rows.map((r, i) => (
        <div key={i} className="grid grid-cols-[1fr_8rem_auto] gap-2">
          <Input aria-label={t("loc.whLabel")} value={r.label} onChange={(e) => onChange(rows.map((x, j) => j === i ? { ...x, label: e.target.value } : x))} />
          <Input aria-label={t("decl.amount")} type="number" step="0.001" min="0" value={r.amount} onChange={(e) => onChange(rows.map((x, j) => j === i ? { ...x, amount: Number(e.target.value) } : x))} />
          <Button size="sm" variant="ghost" onClick={() => onChange(rows.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button>
        </div>
      ))}
      <Button size="sm" variant="outline" onClick={() => onChange([...rows, { label: "", amount: 0 }])}><Plus className="h-3.5 w-3.5" /> {t("cit.addLine")}</Button>
    </div>
  );
}

function FileForm({ onSubmit }: { onSubmit: (date: string) => void }) {
  const { t } = useI18n();
  const [date, setDate] = useState(today());
  return (
    <form className="space-y-3" onSubmit={(e: FormEvent) => { e.preventDefault(); onSubmit(date); }}>
      <div className="space-y-1"><Label htmlFor="cf-date">{t("decl.filedOn")}</Label><Input id="cf-date" type="date" value={date} onChange={(e) => setDate(e.target.value)} required /></div>
      <Button type="submit" className="w-full">{t("decl.file")}</Button>
    </form>
  );
}

function PayDialog({ title, withholdings, onClose, onSubmit }: {
  title: string; withholdings?: number; onClose: () => void; onSubmit: (body: Record<string, unknown>) => Promise<unknown>;
}) {
  const { t } = useI18n();
  const accounts = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts() });
  const [f, setF] = useState({ paid_at: today(), payment_method: "bank_transfer", bank_account_id: "", receipt_number: "" });
  const [impute, setImpute] = useState(true);
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={title} className="max-w-md">
      <form className="grid grid-cols-2 gap-3" onSubmit={(e: FormEvent) => {
        e.preventDefault();
        onSubmit({ ...f, bank_account_id: f.payment_method === "cash" ? null : Number(f.bank_account_id) || null, ...(withholdings !== undefined ? { impute_withholdings: impute } : {}) });
      }}>
        <div className="space-y-1"><Label htmlFor="pd-date">{t("decl.paidOn")}</Label><Input id="pd-date" type="date" value={f.paid_at} onChange={set("paid_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="pd-method">{t("wh.method")}</Label>
          <Select id="pd-method" value={f.payment_method} onChange={set("payment_method")}>
            <option value="bank_transfer">{t("wh.method.transfer")}</option>
            <option value="cheque">{t("decl.cheque")}</option>
            <option value="cash">{t("wh.method.cash")}</option>
          </Select></div>
        {f.payment_method !== "cash" && (
          <div className="col-span-2 space-y-1"><Label htmlFor="pd-bank">{t("wh.bankAccount")}</Label>
            <Select id="pd-bank" value={f.bank_account_id} onChange={set("bank_account_id")} required>
              <option value="">…</option>
              {(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}
            </Select></div>
        )}
        <div className="col-span-2 space-y-1"><Label htmlFor="pd-receipt">{t("decl.receiptNumber")}</Label><Input id="pd-receipt" value={f.receipt_number} onChange={set("receipt_number")} /></div>
        {withholdings !== undefined && withholdings > 0 && (
          <label className="col-span-2 flex items-center gap-2 text-sm">
            <input type="checkbox" checked={impute} onChange={(e) => setImpute(e.target.checked)} />
            {t("cit.imputeWithholdings")} ({formatTnd(withholdings)})
          </label>
        )}
        <Button type="submit" className="col-span-2">{t("decl.pay")}</Button>
      </form>
    </Dialog>
  );
}
