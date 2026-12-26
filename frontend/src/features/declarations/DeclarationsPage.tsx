import { today } from "@/lib/dates";
import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { FileDown, Lock, RefreshCw, Send, Unlock, Upload, Wallet } from "lucide-react";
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
  createDeclaration, declarationAction, downloadDeclarationPdf, downloadOfficialDeclaration, downloadDeclarationReceipt, getDeclaration,
  listDeclarations, refreshDeclaration, uploadDeclarationReceipt, type Declaration,
} from "@/api/declarations";
import { listBankAccounts } from "@/api/tunisia";
import { useAuth } from "@/features/auth/AuthContext";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { draft: "sky", locked: "amber", filed: "violet", paid: "green" };

export default function DeclarationsPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [openId, setOpenId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const q = useQuery({ queryKey: ["declarations", year], queryFn: () => listDeclarations(year) });

  const create = useMutation({
    mutationFn: (period: string) => createDeclaration(period),
    onSuccess: (d) => { qc.invalidateQueries({ queryKey: ["declarations"] }); setOpenId(d.id); },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("common.requestFailed")),
  });

  return (
    <div>
      <PageHead title={t("decl.title")} sub={t("decl.sub")} />
      <div className="mb-5 w-32">
        <Label htmlFor="decl-year">{t("wh.year")}</Label>
        <Select id="decl-year" value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
          {[0, 1, 2, 3].map((i) => <option key={i} value={thisYear - i}>{thisYear - i}</option>)}
        </Select>
      </div>
      {error && <p className="mb-3 text-sm text-danger">{error}</p>}

      {q.isLoading || !q.data ? <TableSkeleton rows={6} /> : (
        <Table>
          <THead>
            <tr>
              <Th>{t("decl.period")}</Th><Th>{t("decl.dueDate")}</Th><Th>{t("decl.status")}</Th>
              <Th className="text-end">{t("decl.toPay")}</Th><Th className="text-end">{t("decl.vatCredit")}</Th><Th />
            </tr>
          </THead>
          <TBody>
            {q.data.months.map((m) => {
              const d = m.declarations.find((x) => x.kind === "0");
              const overdue = !d && new Date(m.due_date) < new Date(new Date().toDateString());
              return (
                <tr key={m.period} className={d ? "cursor-pointer" : ""} onClick={() => d && setOpenId(d.id)}>
                  <Td className="font-medium">{m.period}</Td>
                  <Td>{m.due_date}</Td>
                  <Td>
                    {d ? <Badge tone={TONE[d.status]}>{t(`decl.st.${d.status}`)}</Badge>
                      : <Badge tone="neutral">{t("decl.st.none")}</Badge>}
                    {(d?.is_late || overdue) && d?.status !== "paid" && <Badge tone="red" className="ms-2">{t("decl.late")}</Badge>}
                  </Td>
                  <Td className="text-end">{d ? formatTnd(d.total_due) : "—"}</Td>
                  <Td className="text-end">{d && d.vat_credit_out > 0 ? formatTnd(d.vat_credit_out) : "—"}</Td>
                  <Td className="text-end">
                    {!d && (
                      <Button size="sm" onClick={(e) => { e.stopPropagation(); setError(""); create.mutate(m.period); }} disabled={create.isPending}>
                        {t("decl.prepare")}
                      </Button>
                    )}
                  </Td>
                </tr>
              );
            })}
          </TBody>
        </Table>
      )}

      {openId !== null && (
        <DeclarationDialog id={openId} onClose={() => setOpenId(null)} onChanged={() => qc.invalidateQueries({ queryKey: ["declarations"] })} />
      )}
    </div>
  );
}

function DeclarationDialog({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
  const { t } = useI18n();
  const { user } = useAuth();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["declaration", id], queryFn: () => getDeclaration(id) });
  const [error, setError] = useState("");
  const [step, setStep] = useState<"file" | "pay" | null>(null);
  const [adj, setAdj] = useState({ consumption_duty: "", penalties: "" });
  const d = q.data;

  useEffect(() => {
    if (d) setAdj({ consumption_duty: String(d.adjustments?.consumption_duty ?? ""), penalties: String(d.adjustments?.penalties ?? "") });
  }, [d?.id, d?.status]); // eslint-disable-line react-hooks/exhaustive-deps

  const done = (next: Declaration) => { qc.setQueryData(["declaration", id], next); onChanged(); setError(""); setStep(null); };
  const fail = (e: any) => setError(e?.response?.data?.detail ?? e?.response?.data?.message ?? t("common.requestFailed"));
  const run = useMutation({
    mutationFn: (fn: () => Promise<Declaration>) => fn(),
    onSuccess: done,
    onError: fail,
  });

  if (!d || !d.data) {
    return <Dialog open onClose={onClose} title={t("decl.title")} className="max-w-4xl"><TableSkeleton rows={6} /></Dialog>;
  }
  const data = d.data;
  const v = data.vat;

  return (
    <Dialog open onClose={onClose} title={`${t("decl.title")} — ${d.period}`} className="max-w-4xl">
      <div className="space-y-5 text-sm">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone={TONE[d.status]}>{t(`decl.st.${d.status}`)}</Badge>
          {d.is_late && d.status !== "paid" && <Badge tone="red">{t("decl.late")}</Badge>}
          <span className="text-text-3">{t("decl.dueDate")} {d.due_date}</span>
          <span className="ms-auto text-lg font-semibold">{t("decl.toPay")} {formatTnd(d.total_due)}</span>
        </div>

        <Section title={t("decl.sec.withholding")}>
          <Table>
            <THead><tr><Th>{t("decl.line")}</Th><Th>{t("loc.whLabel")}</Th><Th className="text-end">{t("decl.base")}</Th><Th className="text-end">{t("wh.rate")}</Th><Th className="text-end">{t("decl.amount")}</Th></tr></THead>
            <TBody>
              {data.withholding.lines.map((l, i) => (
                <tr key={i}>
                  <Td>{l.line}</Td><Td>{l.label}</Td><Td className="text-end">{formatTnd(l.base)}</Td>
                  <Td className="text-end">{l.rate === null ? "—" : `${l.rate} %`}</Td><Td className="text-end">{formatTnd(l.amount)}</Td>
                </tr>
              ))}
              {data.withholding.lines.length === 0 && <tr><Td colSpan={5} className="text-text-3">{t("decl.nothing")}</Td></tr>}
            </TBody>
          </Table>
        </Section>

        <Section title={t("decl.sec.vat")}>
          <div className="grid gap-3 sm:grid-cols-2">
            <Rates title={t("decl.vat.turnover")} rows={v.turnover_by_rate} />
            <Rates title={t("decl.vat.purchases")} rows={v.purchases_by_rate} />
          </div>
          <Kv rows={[
            [t("decl.vat.collected"), v.collected],
            [t("decl.vat.deductible"), v.deductible],
            [t("decl.vat.creditNotes"), v.credit_notes_vat],
            ...(v.imports && v.imports.vat > 0 ? [[t("vat.src.imports"), v.imports.vat] as [string, number]] : []),
            ...(v.financing && v.financing.vat > 0 ? [[t("vat.src.financing"), v.financing.vat] as [string, number]] : []),
            [t("decl.vat.carried"), v.credit_carried],
            [v.credit_out > 0 ? t("decl.vat.creditOut") : t("decl.vat.due"), v.credit_out > 0 ? v.credit_out : v.due],
          ]} />
        </Section>

        <Section title={t("decl.sec.others")}>
          <Kv rows={[
            [`${t("decl.tfp")} (${data.tfp.rate} % × ${formatTnd(data.tfp.base)})`, data.tfp.amount],
            [`FOPROLOS (${data.foprolos.rate} %)`, data.foprolos.amount],
            [`FODEC (${data.other_turnover.fodec.rate} %)`, data.other_turnover.fodec.amount],
            [`${t("decl.stamp")} (${data.stamp.documents} ${t("decl.invoices")})`, data.stamp.amount],
            [`TCL (${data.tcl.rate} % × ${formatTnd(data.tcl.base)})`, data.tcl.amount],
            [t("decl.consumption"), data.consumption.amount],
            [t("decl.penalties"), data.penalties],
          ]} />
        </Section>

        {d.penalty_estimate && d.penalty_estimate.total > 0 && (
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3" style={{ borderColor: "var(--rose-400)" }}>
            <span>
              {t("decl.penaltyEstimate")} <strong>{formatTnd(d.penalty_estimate.total)}</strong>
              <span className="text-text-3"> — {d.penalty_estimate.days} {t("fc.days")}, {d.penalty_estimate.months} {t("decl.monthsLate")}{d.penalty_estimate.fixed > 0 ? ` + ${t("decl.fixedPenalty")}` : ""}</span>
            </span>
            {d.status === "draft" && (
              <Button size="sm" variant="outline" onClick={() => setAdj((a) => ({ ...a, penalties: String(d.penalty_estimate!.total) }))}>{t("decl.useEstimate")}</Button>
            )}
          </div>
        )}

        {d.status === "draft" && (
          <form className="grid items-end gap-3 rounded-lg border border-border p-3 sm:grid-cols-[1fr_1fr_auto]"
            onSubmit={(e: FormEvent) => { e.preventDefault(); run.mutate(() => refreshDeclaration(id, {
              consumption_duty: Number(adj.consumption_duty) || 0, penalties: Number(adj.penalties) || 0,
            })); }}>
            <div className="space-y-1"><Label htmlFor="adj-cons">{t("decl.consumption")}</Label>
              <Input id="adj-cons" type="number" step="0.001" min="0" value={adj.consumption_duty} onChange={(e) => setAdj((a) => ({ ...a, consumption_duty: e.target.value }))} /></div>
            <div className="space-y-1"><Label htmlFor="adj-pen">{t("decl.penalties")}</Label>
              <Input id="adj-pen" type="number" step="0.001" min="0" value={adj.penalties} onChange={(e) => setAdj((a) => ({ ...a, penalties: e.target.value }))} /></div>
            <Button type="submit" variant="outline" disabled={run.isPending}><RefreshCw className="h-4 w-4" /> {t("decl.recompute")}</Button>
          </form>
        )}

        {(d.filed_at || d.paid_at) && (
          <Kv rows={[
            ...(d.filed_at ? [[t("decl.filedOn"), `${d.filed_at}${d.filing_reference ? ` — ${d.filing_reference}` : ""}`] as [string, string]] : []),
            ...(d.paid_at ? [[t("decl.paidOn"), `${d.paid_at} — ${t("decl.receipt")} ${d.receipt_number}${d.recette_name ? ` (${d.recette_name})` : ""}`] as [string, string]] : []),
            ...(d.payment_entry_number ? [[t("decl.entry"), d.payment_entry_number] as [string, string]] : []),
          ]} />
        )}

        {error && <p className="text-danger">{error}</p>}

        <div className="flex flex-wrap gap-2 border-t border-border pt-4">
          <Button variant="outline" onClick={() => downloadDeclarationPdf(d)}><FileDown className="h-4 w-4" /> {t("decl.pdf")}</Button>
          <Button variant="outline" onClick={() => downloadOfficialDeclaration(d)}><FileDown className="h-4 w-4" /> {t("form.official")}</Button>
          {d.status === "draft" && (
            <Button onClick={() => run.mutate(() => declarationAction(id, "lock"))} disabled={run.isPending}><Lock className="h-4 w-4" /> {t("decl.lock")}</Button>
          )}
          {d.status === "locked" && user?.role === "admin" && (
            <Button variant="outline" onClick={() => run.mutate(() => declarationAction(id, "unlock"))} disabled={run.isPending}><Unlock className="h-4 w-4" /> {t("decl.unlock")}</Button>
          )}
          {d.status === "locked" && <Button variant="outline" onClick={() => setStep("file")}><Send className="h-4 w-4" /> {t("decl.file")}</Button>}
          {(d.status === "locked" || d.status === "filed") && d.total_due > 0 && (
            <Button onClick={() => setStep("pay")}><Wallet className="h-4 w-4" /> {t("decl.pay")}</Button>
          )}
          {d.status === "paid" && (
            <>
              <label className="inline-flex cursor-pointer items-center gap-2 rounded-md border border-border px-3 py-1.5">
                <Upload className="h-4 w-4" /> {t("decl.uploadReceipt")}
                <input type="file" accept=".pdf,.jpg,.jpeg,.png" className="hidden"
                  onChange={(e) => { const f = e.target.files?.[0]; if (f) run.mutate(() => uploadDeclarationReceipt(id, f)); }} />
              </label>
              {d.has_receipt_scan && <Button variant="ghost" onClick={() => downloadDeclarationReceipt(d)}>{t("decl.viewReceipt")}</Button>}
            </>
          )}
        </div>
        {d.status === "draft" && <p className="text-xs text-text-3">{t("decl.lockHint")}</p>}
      </div>

      {step === "file" && <FileDialog onClose={() => setStep(null)} onSubmit={(body) => run.mutate(() => declarationAction(id, "file", body))} />}
      {step === "pay" && <PayDialog d={d} onClose={() => setStep(null)} onSubmit={(body) => run.mutate(() => declarationAction(id, "pay", body))} />}
    </Dialog>
  );
}

function FileDialog({ onClose, onSubmit }: { onClose: () => void; onSubmit: (b: Record<string, unknown>) => void }) {
  const { t } = useI18n();
  const [f, setF] = useState({ filed_at: today(), filing_reference: "" });
  return (
    <Dialog open onClose={onClose} title={t("decl.file")} className="max-w-md">
      <form className="space-y-3" onSubmit={(e: FormEvent) => { e.preventDefault(); onSubmit(f); }}>
        <div className="space-y-1"><Label htmlFor="f-date">{t("decl.filedOn")}</Label>
          <Input id="f-date" type="date" value={f.filed_at} onChange={(e) => setF({ ...f, filed_at: e.target.value })} required /></div>
        <div className="space-y-1"><Label htmlFor="f-ref">{t("decl.filingRef")}</Label>
          <Input id="f-ref" value={f.filing_reference} onChange={(e) => setF({ ...f, filing_reference: e.target.value })} /></div>
        <Button type="submit" className="w-full">{t("decl.file")}</Button>
      </form>
    </Dialog>
  );
}

function PayDialog({ d, onClose, onSubmit }: { d: Declaration; onClose: () => void; onSubmit: (b: Record<string, unknown>) => void }) {
  const { t } = useI18n();
  const accounts = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts() });
  const [f, setF] = useState({
    paid_at: today(), payment_method: "bank_transfer", bank_account_id: "",
    receipt_number: "", recette_name: d.recette_name, recette_code: d.recette_code,
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={`${t("decl.pay")} — ${formatTnd(d.total_due)}`} className="max-w-md">
      <form className="grid grid-cols-2 gap-3" onSubmit={(e: FormEvent) => { e.preventDefault(); onSubmit({ ...f, bank_account_id: f.payment_method === "cash" ? null : Number(f.bank_account_id) || null }); }}>
        <div className="col-span-2 space-y-1"><Label htmlFor="p-recette">{t("decl.recette")}</Label>
          <Input id="p-recette" value={f.recette_name} onChange={set("recette_name")} placeholder="Tunis Belvédère" /></div>
        <div className="space-y-1"><Label htmlFor="p-rcode">{t("decl.recetteCode")}</Label>
          <Input id="p-rcode" value={f.recette_code} onChange={set("recette_code")} /></div>
        <div className="space-y-1"><Label htmlFor="p-date">{t("decl.paidOn")}</Label>
          <Input id="p-date" type="date" value={f.paid_at} onChange={set("paid_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="p-method">{t("wh.method")}</Label>
          <Select id="p-method" value={f.payment_method} onChange={set("payment_method")}>
            <option value="bank_transfer">{t("wh.method.transfer")}</option>
            <option value="cheque">{t("decl.cheque")}</option>
            <option value="cash">{t("wh.method.cash")}</option>
          </Select></div>
        {f.payment_method !== "cash" && (
          <div className="space-y-1"><Label htmlFor="p-bank">{t("wh.bankAccount")}</Label>
            <Select id="p-bank" value={f.bank_account_id} onChange={set("bank_account_id")} required>
              <option value="">…</option>
              {(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}
            </Select></div>
        )}
        <div className="col-span-2 space-y-1"><Label htmlFor="p-receipt">{t("decl.receiptNumber")}</Label>
          <Input id="p-receipt" value={f.receipt_number} onChange={set("receipt_number")} required /></div>
        <Button type="submit" className="col-span-2">{t("decl.pay")}</Button>
      </form>
    </Dialog>
  );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return <section className="space-y-2"><h3 className="font-semibold">{title}</h3>{children}</section>;
}

function Kv({ rows }: { rows: [string, number | string][] }) {
  return (
    <div className="rounded-lg border border-border">
      {rows.map(([k, val], i) => (
        <div key={i} className="flex justify-between border-b border-border px-3 py-1.5 last:border-0">
          <span className="text-text-2">{k}</span>
          <span className="font-medium">{typeof val === "number" ? formatTnd(val) : val}</span>
        </div>
      ))}
    </div>
  );
}

function Rates({ title, rows }: { title: string; rows: { rate: number; base: number; vat: number }[] }) {
  const { t } = useI18n();
  return (
    <div className="rounded-lg border border-border p-2">
      <div className="mb-1 text-xs uppercase tracking-wide text-text-3">{title}</div>
      {rows.length === 0 ? <div className="text-text-3">{t("decl.nothing")}</div> : rows.map((r) => (
        <div key={r.rate} className="flex justify-between"><span>{r.rate} % · {formatTnd(r.base)}</span><span>{formatTnd(r.vat)}</span></div>
      ))}
    </div>
  );
}
