import { downloadOfficialEmployer, downloadOfficialSalary } from "@/api/officialForms";
import { today } from "@/lib/dates";
import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Download, FileDown, Plus, RefreshCw, Send, Wallet } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  cnssAction, createCnss, downloadCnssFile, downloadEmployerFiles, downloadSalaryCertificate, getEmployerDeclaration, listCnss,
  type CnssData, type CnssDeclaration,
} from "@/api/payrollDeclarations";
import { listBankAccounts } from "@/api/tunisia";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { draft: "sky", filed: "violet", paid: "green" };

/** Error text from an axios error, including blob (file download) responses. */
async function errorText(e: any, fallback: string): Promise<string> {
  const data = e?.response?.data;
  if (data instanceof Blob) {
    try { return JSON.parse(await data.text()).detail ?? fallback; } catch { return fallback; }
  }
  return data?.detail ?? data?.message ?? fallback;
}

export default function PayrollDeclarationsPage() {
  const { t } = useI18n();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [tab, setTab] = useState("cnss");
  return (
    <div className="space-y-6">
      <PageHead title={t("pd.title")} sub={t("pd.sub")} />
      <div className="flex flex-wrap items-end gap-4">
        <div className="w-32">
          <Label htmlFor="pd-year">{t("cit.year")}</Label>
          <Select id="pd-year" value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
            {[0, -1, -2, -3].map((i) => <option key={i} value={thisYear + i}>{thisYear + i}</option>)}
          </Select>
        </div>
        <Segmented id="pd-tab" value={tab} onChange={setTab}
          options={[{ value: "cnss", label: t("pd.cnss") }, { value: "employer", label: t("pd.employer") }]} />
      </div>
      {tab === "cnss" ? <CnssTab year={year} /> : <EmployerTab year={year} />}
    </div>
  );
}

// ------------------------------------------------------------------ CNSS

function CnssTab({ year }: { year: number }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["cnss", year], queryFn: () => listCnss(year) });
  const [open, setOpen] = useState<number | null>(1);
  const [error, setError] = useState("");
  const [paying, setPaying] = useState<CnssDeclaration | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["cnss"] });
  const run = useMutation({
    mutationFn: (fn: () => Promise<unknown>) => fn(),
    onSuccess: () => { setError(""); setPaying(null); refresh(); },
    onError: async (e) => setError(await errorText(e, t("common.requestFailed"))),
  });
  const dl = (d: CnssDeclaration) => downloadCnssFile(d).then(() => setError("")).catch(async (e) => setError(await errorText(e, t("common.requestFailed"))));

  if (q.isLoading || !q.data) return <TableSkeleton rows={4} />;
  return (
    <div className="space-y-4">
      <p className="text-sm text-text-3">{t("pd.cnssSub")}</p>
      {error && <p className="text-sm text-danger">{error}</p>}
      {q.data.quarters.map((qq) => {
        const d = qq.declaration;
        const data: CnssData | null = d?.data ?? qq.preview;
        return (
          <div key={qq.quarter} className="rounded-xl border border-border bg-surface-card p-4">
            <div className="flex flex-wrap items-center gap-3">
              <button className="text-start font-semibold" onClick={() => setOpen(open === qq.quarter ? null : qq.quarter)}>T{qq.quarter} {year}</button>
              {d ? <Badge tone={TONE[d.status]}>{t(`pd.st.${d.status}`)}</Badge> : <Badge tone="neutral">{qq.over ? t("decl.st.none") : t("pd.inProgress")}</Badge>}
              {d?.is_late && <Badge tone="red">{t("decl.late")}</Badge>}
              <span className="text-sm text-text-3">{t("decl.dueDate")} {qq.due_date}</span>
              <span className="ms-auto text-sm">{t("pd.salaries")} {formatTnd(data?.total_salaries ?? 0)} · <strong>{t("decl.toPay")} {formatTnd(data?.total_due ?? 0)}</strong></span>
            </div>

            {open === qq.quarter && data && (
              <div className="mt-3 space-y-3">
                <Table>
                  <THead><tr><Th>{t("field.name")}</Th><Th>{t("pay.cnssNumber")}</Th><Th className="text-end">{t("pd.m1")}</Th><Th className="text-end">{t("pd.m2")}</Th><Th className="text-end">{t("pd.m3")}</Th>
                    <Th className="text-end">{t("pd.quarterSalary")}</Th><Th className="text-end">{t("pd.employeeShare")}</Th><Th className="text-end">{t("pd.employerShare")}</Th></tr></THead>
                  <TBody>
                    {data.rows.map((r) => (
                      <tr key={r.employee_id}>
                        <Td>{r.name}</Td>
                        <Td>{r.cnss_number || <span className="text-amber-500">{t("wh.missing")}</span>}</Td>
                        {r.months.map((m, i) => <Td key={i} className="text-end">{formatTnd(m)}</Td>)}
                        <Td className="text-end">{formatTnd(r.salary)}</Td>
                        <Td className="text-end">{formatTnd(r.employee_share)}</Td>
                        <Td className="text-end">{formatTnd(r.employer_share)}</Td>
                      </tr>
                    ))}
                    {data.rows.length === 0 && <tr><Td colSpan={8} className="text-text-3">{t("pd.noPayroll")}</Td></tr>}
                  </TBody>
                </Table>
                {data.missing_cnss_number.length > 0 && <p className="text-xs text-amber-500">{t("pd.missingCnss")} {data.missing_cnss_number.join(", ")}</p>}
                <div className="flex flex-wrap gap-2">
                  {!d && qq.over && <Button onClick={() => run.mutate(() => createCnss(year, qq.quarter))} disabled={run.isPending}><Plus className="h-4 w-4" /> {t("decl.prepare")}</Button>}
                  {d && <Button variant="outline" onClick={() => dl(d)}><Download className="h-4 w-4" /> {t("pd.cnssFile")}</Button>}
                  {d?.status === "draft" && (
                    <>
                      <Button variant="outline" onClick={() => run.mutate(() => cnssAction(d.id, "refresh"))}><RefreshCw className="h-4 w-4" /> {t("decl.recompute")}</Button>
                      <Button onClick={() => run.mutate(() => cnssAction(d.id, "file", { filed_at: today() }))}><Send className="h-4 w-4" /> {t("decl.file")}</Button>
                    </>
                  )}
                  {d?.status === "filed" && <Button onClick={() => setPaying(d)}><Wallet className="h-4 w-4" /> {t("decl.pay")}</Button>}
                  {d?.paid_at && <span className="self-center text-sm text-text-3">{t("decl.paidOn")} {d.paid_at}{d.receipt_number ? ` · ${d.receipt_number}` : ""}</span>}
                </div>
              </div>
            )}
          </div>
        );
      })}
      {paying && <PayDialog title={`CNSS T${paying.quarter} ${paying.year} — ${formatTnd(paying.total_due)}`} onClose={() => setPaying(null)}
        onSubmit={(body) => run.mutate(() => cnssAction(paying.id, "pay", body))} />}
    </div>
  );
}

function PayDialog({ title, onClose, onSubmit }: { title: string; onClose: () => void; onSubmit: (b: Record<string, unknown>) => void }) {
  const { t } = useI18n();
  const accounts = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts() });
  const [f, setF] = useState({ paid_at: today(), payment_method: "bank_transfer", bank_account_id: "", receipt_number: "" });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={title} className="max-w-md">
      <form className="grid grid-cols-2 gap-3" onSubmit={(e: FormEvent) => { e.preventDefault(); onSubmit({ ...f, bank_account_id: f.payment_method === "cash" ? null : Number(f.bank_account_id) || null }); }}>
        <div className="space-y-1"><Label htmlFor="cp-date">{t("decl.paidOn")}</Label><Input id="cp-date" type="date" value={f.paid_at} onChange={set("paid_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="cp-method">{t("wh.method")}</Label>
          <Select id="cp-method" value={f.payment_method} onChange={set("payment_method")}>
            <option value="bank_transfer">{t("wh.method.transfer")}</option><option value="cash">{t("wh.method.cash")}</option>
          </Select></div>
        {f.payment_method !== "cash" && (
          <div className="col-span-2 space-y-1"><Label htmlFor="cp-bank">{t("wh.bankAccount")}</Label>
            <Select id="cp-bank" value={f.bank_account_id} onChange={set("bank_account_id")} required>
              <option value="">…</option>{(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}
            </Select></div>
        )}
        <div className="col-span-2 space-y-1"><Label htmlFor="cp-receipt">{t("decl.receiptNumber")}</Label><Input id="cp-receipt" value={f.receipt_number} onChange={set("receipt_number")} /></div>
        <Button type="submit" className="col-span-2">{t("decl.pay")}</Button>
      </form>
    </Dialog>
  );
}

// --------------------------------------------------- déclaration employeur

function EmployerTab({ year }: { year: number }) {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["employer-declaration", year], queryFn: () => getEmployerDeclaration(year) });
  const [error, setError] = useState("");
  const safe = (p: Promise<unknown>) => p.then(() => setError("")).catch(async (e) => setError(await errorText(e, t("common.requestFailed"))));
  if (q.isLoading || !q.data) return <TableSkeleton rows={6} />;
  const d = q.data;
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-3xl text-sm text-text-3">{t("pd.employerSub")}</p>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => safe(downloadOfficialEmployer(year))}><FileDown className="h-4 w-4" /> {t("form.official")}</Button>
          <Button onClick={() => safe(downloadEmployerFiles(year))}><Download className="h-4 w-4" /> {t("pd.files")}</Button>
        </div>
      </div>
      {error && <p className="text-sm text-danger">{error}</p>}
      {d.warnings.length > 0 && (
        <div className="rounded-lg border p-3 text-sm" style={{ borderColor: "var(--amber-400)" }}>
          {d.warnings.map((w, i) => <div key={i} className="text-amber-500">{w}</div>)}
        </div>
      )}

      <section className="space-y-2">
        <h3 className="font-semibold">{t("pd.annex1")}</h3>
        <Table>
          <THead><tr><Th>{t("field.name")}</Th><Th>CIN</Th><Th>{t("pd.period")}</Th><Th className="text-end">{t("pd.gross")}</Th><Th className="text-end">{t("pd.taxable")}</Th>
            <Th className="text-end">IRPP</Th><Th className="text-end">CSS</Th><Th className="text-end">{t("pd.net")}</Th><Th /></tr></THead>
          <TBody>
            {d.annex1.map((r) => (
              <tr key={r.employee_id}>
                <Td>{r.name}</Td><Td>{r.cin || <span className="text-amber-500">{t("wh.missing")}</span>}</Td>
                <Td className="whitespace-nowrap text-xs">{r.start} → {r.end}</Td>
                <Td className="text-end">{formatTnd(r.gross)}</Td><Td className="text-end">{formatTnd(r.taxable)}</Td>
                <Td className="text-end">{formatTnd(r.irpp)}</Td><Td className="text-end">{formatTnd(r.css)}</Td><Td className="text-end">{formatTnd(r.net)}</Td>
                <Td><Button size="sm" variant="ghost" title={t("pd.certificate")} onClick={() => safe(downloadSalaryCertificate(year, r.employee_id))}><FileDown className="h-4 w-4" /></Button> <Button size="sm" variant="ghost" onClick={() => safe(downloadOfficialSalary(year, r.employee_id))}><FileDown className="h-4 w-4" /> {t("form.official")}</Button></Td>
              </tr>
            ))}
            {d.annex1.length === 0 && <tr><Td colSpan={9} className="text-text-3">{t("pd.noPayroll")}</Td></tr>}
          </TBody>
        </Table>
      </section>

      <section className="space-y-2">
        <h3 className="font-semibold">{t("pd.annex2")}</h3>
        <Table>
          <THead><tr><Th>{t("wh.party")}</Th><Th>{t("partners.taxId")}</Th><Th>{t("wh.type")}</Th><Th className="text-end">{t("wh.gross")}</Th><Th className="text-end">{t("wh.withholding")}</Th><Th className="text-end">{t("wh.net")}</Th></tr></THead>
          <TBody>
            {d.annex2.map((r, i) => (
              <tr key={i}><Td>{r.name}</Td><Td>{r.tax_id || "—"}</Td><Td>{r.label}</Td><Td className="text-end">{formatTnd(r.gross)}</Td>
                <Td className="text-end">{formatTnd(r.withholding)}</Td><Td className="text-end">{formatTnd(r.net)}</Td></tr>
            ))}
            {d.annex2.length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("wh.empty")}</Td></tr>}
          </TBody>
        </Table>
      </section>

      <section className="space-y-2">
        <h3 className="font-semibold">{t("pd.summary")}</h3>
        <Table>
          <THead><tr><Th>{t("decl.line")}</Th><Th>{t("loc.whLabel")}</Th><Th className="text-end">{t("decl.base")}</Th><Th className="text-end">{t("wh.rate")}</Th><Th className="text-end">{t("decl.amount")}</Th></tr></THead>
          <TBody>
            {d.summary_lines.map((s) => (
              <tr key={s.line}><Td>{s.line}</Td><Td>{s.label}</Td><Td className="text-end">{s.base ? formatTnd(s.base) : "—"}</Td>
                <Td className="text-end">{s.rate !== null && s.rate > 0 ? `${s.rate} %` : "—"}</Td><Td className="text-end">{formatTnd(s.amount)}</Td></tr>
            ))}
            <tr><Td colSpan={4} className="font-semibold">{t("pd.totalWithheld")}</Td><Td className="text-end font-semibold">{formatTnd(d.total_withholdings)}</Td></tr>
          </TBody>
        </Table>
      </section>
    </div>
  );
}
