import { isoDay } from "@/lib/dates";
import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Wallet } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { RepayPanel } from "./RepayPanel";
import { activateLoan, createLoan, getLoan, listLoans, payLoanInstallment, previewLoan, type LoanRow } from "@/api/loans";
import { listBankAccounts } from "@/api/tunisia";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { draft: "sky", active: "amber", closed: "green" };
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

export default function LoansPage() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["loans"], queryFn: listLoans });
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  return (
    <div className="space-y-6">
      <PageHead title={t("ln.title")} sub={t("ln.sub")}>
        <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" /> {t("ln.new")}</Button>
      </PageHead>
      {q.isLoading || !q.data ? <TableSkeleton rows={4} /> : (
        <>
          <Table>
            <THead><tr><Th>{t("ln.contract")}</Th><Th>{t("ln.kind")}</Th><Th className="text-end">{t("ln.principal")}</Th><Th className="text-end">{t("ln.rate")}</Th>
              <Th className="text-end">{t("ln.remaining")}</Th><Th>{t("ln.nextDue")}</Th><Th>{t("decl.status")}</Th></tr></THead>
            <TBody>
              {q.data.results.map((l) => (
                <tr key={l.id} className="cursor-pointer" onClick={() => setOpenId(l.id)}>
                  <Td><span className="font-medium">{l.label}</span> <span className="text-xs text-text-3">{l.number}{l.lender ? ` · ${l.lender}` : ""}</span></Td>
                  <Td>{t(`ln.kind.${l.kind}`)}</Td><Td className="text-end">{formatTnd(l.principal)}</Td><Td className="text-end">{l.annual_rate} %</Td>
                  <Td className="text-end">{formatTnd(l.remaining_principal)}</Td><Td>{l.next_due ?? "—"}</Td>
                  <Td><Badge tone={TONE[l.status]}>{t(`ln.st.${l.status}`)}</Badge></Td>
                </tr>
              ))}
              {q.data.results.length === 0 && <tr><Td colSpan={7} className="text-text-3">{t("ln.none")}</Td></tr>}
            </TBody>
          </Table>

          <section className="space-y-2">
            <h3 className="font-semibold">{t("ln.discounted")}</h3>
            <p className="text-sm text-text-3">{t("ln.discountedSub")}</p>
            <Table>
              <THead><tr><Th>{t("ln.traite")}</Th><Th>{t("wh.customer")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th>{t("ln.discountedOn")}</Th><Th>{t("fc.due")}</Th><Th className="text-end">{t("ln.agios")}</Th></tr></THead>
              <TBody>
                {q.data.discounted.map((i) => (
                  <tr key={i.id}><Td>{i.number}</Td><Td>{i.customer_name}</Td><Td className="text-end">{formatTnd(Number(i.amount))}</Td>
                    <Td>{i.discounted_at}</Td><Td>{i.due_date}</Td><Td className="text-end">{formatTnd(i.discount_charges)}</Td></tr>
                ))}
                {q.data.discounted.length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("ln.noDiscounted")}</Td></tr>}
              </TBody>
            </Table>
          </section>
        </>
      )}
      {creating && <CreateDialog onClose={() => setCreating(false)} onCreated={(id) => { setCreating(false); setOpenId(id); }} />}
      {openId !== null && <LoanDialog id={openId} onClose={() => setOpenId(null)} />}
    </div>
  );
}

export function Schedule({ rows, onPay, nextId }: { rows: LoanRow[]; onPay?: (id: number) => void; nextId?: number }) {
  const { t } = useI18n();
  const hasVat = rows.some((r) => r.vat > 0);
  return (
    <div className="max-h-[22rem] overflow-auto">
      <Table>
        <THead><tr><Th>N°</Th><Th>{t("fc.due")}</Th><Th className="text-end">{t("ln.opening")}</Th><Th className="text-end">{t("ln.principalPart")}</Th>
          <Th className="text-end">{t("ln.interest")}</Th>{hasVat && <Th className="text-end">TVA</Th>}<Th className="text-end">{t("ln.instalment")}</Th><Th className="text-end">{t("ln.closing")}</Th><Th /></tr></THead>
        <TBody>
          {rows.map((r) => (
            <tr key={r.sequence} className={r.status === "paid" ? "opacity-60" : ""}>
              <Td className="whitespace-nowrap">{r.sequence}{r.kind === "early" && <Badge tone="sky" className="ms-1">{t("ln.earlyRow")}</Badge>}</Td><Td>{r.due_date}</Td><Td className="text-end">{formatTnd(r.opening_balance)}</Td>
              <Td className="text-end">{formatTnd(r.principal)}</Td><Td className="text-end">{formatTnd(r.interest)}</Td>
              {hasVat && <Td className="text-end">{formatTnd(r.vat)}</Td>}
              <Td className="text-end font-medium">{formatTnd(r.total)}{(r.penalty ?? 0) > 0 && <div className="text-xs font-normal text-text-3">{t("ln.repay.penalty")} {formatTnd(r.penalty!)}</div>}</Td><Td className="text-end">{formatTnd(r.closing_balance)}</Td>
              <Td className="whitespace-nowrap text-end">
                {r.status === "paid" ? <Badge tone="green">{r.paid_at}</Badge>
                  : r.id && r.id === nextId && onPay ? <Button size="sm" onClick={() => onPay(r.id!)}><Wallet className="h-3.5 w-3.5" /> {t("decl.pay")}</Button>
                  : r.is_late ? <Badge tone="red">{t("decl.late")}</Badge> : null}
              </Td>
            </tr>
          ))}
        </TBody>
      </Table>
    </div>
  );
}

function LoanDialog({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["loan", id], queryFn: () => getLoan(id) });
  const [error, setError] = useState("");
  const [repaying, setRepaying] = useState(false);
  const refresh = () => { setError(""); qc.invalidateQueries({ queryKey: ["loan", id] }); qc.invalidateQueries({ queryKey: ["loans"] }); };
  const run = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: refresh, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  const l = q.data;
  const next = l?.schedule?.find((r) => r.status === "pending");
  return (
    <Dialog open onClose={onClose} title={l ? `${l.label} — ${l.number}` : "…"} className="max-w-5xl">
      {!l ? <TableSkeleton rows={6} /> : (
        <div className="space-y-3 text-sm">
          <div className="flex flex-wrap items-center gap-3">
            <Badge tone={TONE[l.status]}>{t(`ln.st.${l.status}`)}</Badge>
            <span>{t(`ln.kind.${l.kind}`)} · {formatTnd(l.principal)} · {l.annual_rate} % · {l.periods} × {t(`ln.freq.${l.frequency}`)}</span>
            <span className="ms-auto">{t("ln.totalInterest")} <strong>{formatTnd(l.total_interest)}</strong></span>
          </div>
          <Schedule rows={l.schedule ?? []} nextId={l.status === "active" ? next?.id : undefined} onPay={(iid) => run.mutate(() => payLoanInstallment(iid))} />
          {l.status === "draft" && (
            <div className="flex items-center gap-3">
              <Button onClick={() => run.mutate(() => activateLoan(l.id))}>{l.kind === "leasing" ? t("ln.activateLeasing") : t("ln.activateLoan")}</Button>
              <span className="text-text-3">{l.kind === "leasing" ? t("ln.activateLeasingHint") : t("ln.activateLoanHint")}</span>
            </div>
          )}
          {l.status === "active" && !repaying && (
            <Button variant="outline" onClick={() => setRepaying(true)}>{l.kind === "leasing" ? t("ln.buyout") : t("ln.early")}</Button>
          )}
          {l.status === "active" && repaying && <RepayPanel loan={l} onClose={() => setRepaying(false)} onDone={() => { setRepaying(false); refresh(); }} />}
          {error && <p className="text-danger">{error}</p>}
        </div>
      )}
    </Dialog>
  );
}

function CreateDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (id: number) => void }) {
  const { t } = useI18n();
  const today = isoDay(new Date());
  const accounts = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts() });
  const [f, setF] = useState({ kind: "loan", label: "", lender: "", bank_account_id: "", principal: "", annual_rate: "", periods: "12",
    frequency: "monthly", method: "annuity", deferral_periods: "0", start_date: today, first_due_date: today, residual_value: "0", vat_rate: "19" });
  const [preview, setPreview] = useState<LoanRow[]>([]);
  const [error, setError] = useState("");
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const terms = () => ({
    principal: Number(f.principal), annual_rate: Number(f.annual_rate || 0), periods: Number(f.periods), frequency: f.frequency, method: f.method,
    deferral_periods: Number(f.deferral_periods || 0), first_due_date: f.first_due_date,
    residual_value: f.kind === "leasing" ? Number(f.residual_value || 0) : 0, vat_rate: f.kind === "leasing" ? Number(f.vat_rate || 0) : 0,
  });
  useEffect(() => {
    if (!(Number(f.principal) > 0) || !(Number(f.periods) > 0)) { setPreview([]); return; }
    const h = setTimeout(() => { previewLoan(terms()).then(setPreview).catch(() => setPreview([])); }, 300);
    return () => clearTimeout(h);
  }, [f.principal, f.annual_rate, f.periods, f.frequency, f.method, f.deferral_periods, f.first_due_date, f.residual_value, f.vat_rate, f.kind]); // eslint-disable-line react-hooks/exhaustive-deps

  const save = useMutation({
    mutationFn: () => createLoan({ ...terms(), kind: f.kind, label: f.label, lender: f.lender, start_date: f.start_date,
      bank_account_id: f.bank_account_id ? Number(f.bank_account_id) : null }),
    onSuccess: (l) => onCreated(l.id),
    onError: (e) => setError(errText(e, t("common.requestFailed"))),
  });
  const leasing = f.kind === "leasing";
  return (
    <Dialog open onClose={onClose} title={t("ln.new")} className="max-w-5xl">
      <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
        <div className="grid gap-3 sm:grid-cols-4">
          <Field id="ln-kind" label={t("ln.kind")}><Select id="ln-kind" value={f.kind} onChange={set("kind")}><option value="loan">{t("ln.kind.loan")}</option><option value="leasing">{t("ln.kind.leasing")}</option></Select></Field>
          <Field id="ln-label" label={leasing ? t("ln.asset") : t("ln.object")} span><Input id="ln-label" value={f.label} onChange={set("label")} required /></Field>
          <Field id="ln-lender" label={leasing ? t("ln.lessor") : t("ln.lender")}><Input id="ln-lender" value={f.lender} onChange={set("lender")} /></Field>
          <Field id="ln-principal" label={leasing ? t("ln.assetValue") : t("ln.principal")}><Input id="ln-principal" type="number" step="0.001" min="0" value={f.principal} onChange={set("principal")} required /></Field>
          <Field id="ln-rate" label={t("ln.rate")}><Input id="ln-rate" type="number" step="0.001" min="0" value={f.annual_rate} onChange={set("annual_rate")} /></Field>
          <Field id="ln-periods" label={t("ln.periods")}><Input id="ln-periods" type="number" min="1" value={f.periods} onChange={set("periods")} required /></Field>
          <Field id="ln-freq" label={t("ln.frequency")}><Select id="ln-freq" value={f.frequency} onChange={set("frequency")}>
            {["monthly", "quarterly", "semiannual", "annual"].map((x) => <option key={x} value={x}>{t(`ln.freq.${x}`)}</option>)}</Select></Field>
          <Field id="ln-method" label={t("ln.method")}><Select id="ln-method" value={f.method} onChange={set("method")}>
            <option value="annuity">{t("ln.method.annuity")}</option><option value="constant_principal">{t("ln.method.constant_principal")}</option></Select></Field>
          <Field id="ln-deferral" label={t("ln.deferral")}><Input id="ln-deferral" type="number" min="0" value={f.deferral_periods} onChange={set("deferral_periods")} /></Field>
          <Field id="ln-start" label={leasing ? t("ln.contractStart") : t("ln.disbursement")}><Input id="ln-start" type="date" value={f.start_date} onChange={set("start_date")} required /></Field>
          <Field id="ln-first" label={t("ln.firstDue")}><Input id="ln-first" type="date" value={f.first_due_date} onChange={set("first_due_date")} required /></Field>
          <Field id="ln-bank" label={t("wh.bankAccount")}><Select id="ln-bank" value={f.bank_account_id} onChange={set("bank_account_id")}><option value="">…</option>
            {(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}</Select></Field>
          {leasing && <Field id="ln-residual" label={t("ln.residual")}><Input id="ln-residual" type="number" step="0.001" min="0" value={f.residual_value} onChange={set("residual_value")} /></Field>}
          {leasing && <Field id="ln-vat" label={t("ln.vatRate")}><Input id="ln-vat" type="number" step="0.01" min="0" value={f.vat_rate} onChange={set("vat_rate")} /></Field>}
        </div>
        {preview.length > 0 && (
          <div className="space-y-1">
            <div className="text-sm text-text-2">{t("ln.preview")} — {t("ln.totalInterest")} <strong>{formatTnd(preview.reduce((s, r) => s + r.interest, 0))}</strong></div>
            <Schedule rows={preview} />
          </div>
        )}
        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" disabled={save.isPending}>{t("ln.create")}</Button>
      </form>
    </Dialog>
  );
}

function Field({ id, label, children, span }: { id: string; label: string; children: ReactNode; span?: boolean }) {
  return <div className={`space-y-1 ${span ? "sm:col-span-2" : ""}`}><Label htmlFor={id}>{label}</Label>{children}</div>;
}
