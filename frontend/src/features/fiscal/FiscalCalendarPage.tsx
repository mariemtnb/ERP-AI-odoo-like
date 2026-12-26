import { downloadBlankForm, listOfficialForms } from "@/api/officialForms";
import { isoDay, today } from "@/lib/dates";
import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link } from "react-router-dom";
import { CheckCircle2, FileDown, Plus, Trash2, Undo2 } from "lucide-react";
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
  createCertificate, deleteCertificate, downloadCertificateFile, getCalendar, listCertificates,
  markDeadlineDone, undoDeadline, type Deadline,
} from "@/api/fiscalCalendar";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { done: "green", overdue: "red", due_soon: "amber", upcoming: "sky" };
const CERT_TONE: Record<string, string> = { valid: "green", expiring: "amber", expired: "red" };

export default function FiscalCalendarPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const cal = useQuery({ queryKey: ["fiscal-calendar"], queryFn: () => getCalendar() });
  const [marking, setMarking] = useState<Deadline | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["fiscal-calendar"] });
  const undo = useMutation({ mutationFn: (d: Deadline) => undoDeadline(d.obligation, d.due_month), onSuccess: refresh });

  const rows = cal.data?.results ?? [];
  const open = rows.filter((r) => r.status !== "done");
  const overdue = open.filter((r) => r.status === "overdue" && r.tracked);
  const penalties = overdue.reduce((s, r) => s + (r.penalty?.total ?? 0), 0);

  return (
    <div className="space-y-8">
      <PageHead title={t("fc.title")} sub={t("fc.sub")} />

      {cal.isLoading ? <TableSkeleton rows={8} /> : (
        <>
          <div className="grid gap-4 sm:grid-cols-3">
            <Stat label={t("fc.next")} value={open.find((r) => r.status !== "overdue") ? `${open.find((r) => r.status !== "overdue")!.due_date}` : "—"}
              hint={open.find((r) => r.status !== "overdue")?.label} />
            <Stat label={t("fc.overdue")} value={String(overdue.length)} tone={overdue.length ? "rose" : undefined} />
            <Stat label={t("fc.penaltiesToDate")} value={formatTnd(penalties)} tone={penalties ? "rose" : undefined} />
          </div>

          <Table>
            <THead>
              <tr><Th>{t("fc.due")}</Th><Th>{t("fc.obligation")}</Th><Th>{t("decl.status")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th className="text-end">{t("fc.penalty")}</Th><Th /></tr>
            </THead>
            <TBody>
              {rows.map((r) => (
                <tr key={`${r.obligation}-${r.due_month}`} className={r.status === "done" ? "opacity-70" : ""}>
                  <Td className="whitespace-nowrap font-medium">{r.due_date}</Td>
                  <Td>
                    {r.label}{r.subject && <span className="text-text-3"> — {r.subject}</span>}
                    {!r.tracked && r.status === "overdue" && <div className="text-xs text-text-3">{t("fc.beforeTracking")}</div>}
                  </Td>
                  <Td>
                    <Badge tone={TONE[r.status]}>{t(`fc.st.${r.status}`)}</Badge>
                    {r.status !== "done" && r.status !== "overdue" && <span className="ms-2 text-xs text-text-3">{r.days_left} {t("fc.days")}</span>}
                    {r.done_at && <span className="ms-2 text-xs text-text-3">{r.done_at}{r.reference ? ` · ${r.reference}` : ""}</span>}
                  </Td>
                  <Td className="text-end">{r.amount != null ? formatTnd(r.amount) : "—"}</Td>
                  <Td className="text-end">{r.penalty ? <span className="text-rose-400">{formatTnd(r.penalty.total)}</span> : "—"}</Td>
                  <Td className="text-end">
                    {r.obligation === "monthly_declaration" ? (
                      r.status !== "done" && <Link to="/declarations" className="text-sm text-accent">{t("fc.openDeclaration")}</Link>
                    ) : r.done ? (
                      <Button size="sm" variant="ghost" onClick={() => undo.mutate(r)}><Undo2 className="h-4 w-4" /></Button>
                    ) : (
                      <Button size="sm" variant="outline" onClick={() => setMarking(r)}><CheckCircle2 className="h-4 w-4" /> {t("fc.markDone")}</Button>
                    )}
                  </Td>
                </tr>
              ))}
            </TBody>
          </Table>
          <p className="text-xs text-text-3">{t("fc.rulesHint")}</p>
        </>
      )}

      <Certificates />

      <BlankForms />

      {marking && <MarkDoneDialog d={marking} onClose={() => setMarking(null)} onDone={() => { setMarking(null); refresh(); }} />}
    </div>
  );
}

/** The ministry's forms in Arabic, to fill in by hand. */
function BlankForms() {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["official-forms"], queryFn: listOfficialForms });
  return (
    <section className="space-y-3">
      <div>
        <h2 className="text-lg font-semibold">{t("form.blankTitle")}</h2>
        <p className="text-sm text-text-3">{t("form.blankSub")}</p>
      </div>
      <Table>
        <TBody>
          {(q.data ?? []).map((f) => (
            <tr key={f.key}>
              <Td>{lang === "ar" ? f.name_ar : f.name_fr}</Td>
              {lang !== "ar" && <Td dir="rtl" lang="ar">{f.name_ar}</Td>}
              <Td className="text-end">
                <Button size="sm" variant="ghost" onClick={() => downloadBlankForm(f)}><FileDown className="h-4 w-4" /> {t("form.blank")}</Button>
              </Td>
            </tr>
          ))}
        </TBody>
      </Table>
    </section>
  );
}

function MarkDoneDialog({ d, onClose, onDone }: { d: Deadline; onClose: () => void; onDone: () => void }) {
  const { t } = useI18n();
  const [f, setF] = useState({ done_at: today(), amount: "", penalties: "", reference: "" });
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: () => markDeadlineDone(d.obligation, d.due_month, {
      done_at: f.done_at, amount: Number(f.amount) || 0, penalties: Number(f.penalties) || 0, reference: f.reference,
    }),
    onSuccess: onDone,
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("common.requestFailed")),
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={`${d.label} — ${d.due_date}`} className="max-w-md">
      <form className="grid grid-cols-2 gap-3" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
        <div className="space-y-1"><Label htmlFor="md-date">{t("fc.doneOn")}</Label><Input id="md-date" type="date" value={f.done_at} onChange={set("done_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="md-ref">{t("decl.receiptNumber")}</Label><Input id="md-ref" value={f.reference} onChange={set("reference")} /></div>
        <div className="space-y-1"><Label htmlFor="md-amount">{t("fc.amountPaid")}</Label><Input id="md-amount" type="number" step="0.001" min="0" value={f.amount} onChange={set("amount")} /></div>
        <div className="space-y-1"><Label htmlFor="md-pen">{t("decl.penalties")}</Label><Input id="md-pen" type="number" step="0.001" min="0" value={f.penalties} onChange={set("penalties")} /></div>
        {error && <p className="col-span-2 text-sm text-danger">{error}</p>}
        <Button type="submit" className="col-span-2" disabled={save.isPending}>{t("fc.markDone")}</Button>
      </form>
    </Dialog>
  );
}

function Certificates() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["fiscal-certificates"], queryFn: listCertificates });
  const [adding, setAdding] = useState(false);
  const del = useMutation({ mutationFn: deleteCertificate, onSuccess: () => qc.invalidateQueries({ queryKey: ["fiscal-certificates"] }) });
  return (
    <section className="space-y-3">
      <div className="flex items-center justify-between">
        <div>
          <h2 className="text-lg font-semibold">{t("fc.certTitle")}</h2>
          <p className="text-sm text-text-3">{t("fc.certSub")}</p>
        </div>
        <Button onClick={() => setAdding(true)}><Plus className="h-4 w-4" /> {t("fc.addCert")}</Button>
      </div>
      {q.isLoading ? <TableSkeleton rows={2} /> : (
        <Table>
          <THead><tr><Th>{t("fc.certType")}</Th><Th>{t("fc.number")}</Th><Th>{t("fc.issued")}</Th><Th>{t("fc.expires")}</Th><Th>{t("decl.status")}</Th><Th /></tr></THead>
          <TBody>
            {(q.data ?? []).map((c) => (
              <tr key={c.id}>
                <Td>{c.label || t(`fc.cert.${c.type}`)}</Td>
                <Td>{c.number || "—"}</Td>
                <Td>{c.issued_at}</Td>
                <Td>{c.expires_at}</Td>
                <Td>
                  <Badge tone={CERT_TONE[c.state]}>{t(`fc.certSt.${c.state}`)}</Badge>
                  {c.state !== "expired" && <span className="ms-2 text-xs text-text-3">{c.days_left} {t("fc.days")}</span>}
                </Td>
                <Td className="text-end whitespace-nowrap">
                  {c.has_file && <Button size="sm" variant="ghost" onClick={() => downloadCertificateFile(c)}><FileDown className="h-4 w-4" /></Button>}
                  <Button size="sm" variant="ghost" onClick={() => del.mutate(c.id)}><Trash2 className="h-4 w-4" /></Button>
                </Td>
              </tr>
            ))}
            {(q.data ?? []).length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("fc.noCert")}</Td></tr>}
          </TBody>
        </Table>
      )}
      {adding && <AddCertificateDialog onClose={() => setAdding(false)} onSaved={() => { setAdding(false); qc.invalidateQueries({ queryKey: ["fiscal-certificates"] }); }} />}
    </section>
  );
}

function AddCertificateDialog({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const { t } = useI18n();
  const today = isoDay(new Date());
  const plus90 = isoDay(new Date(Date.now() + 90 * 86400000));
  const [f, setF] = useState({ type: "tax_clearance", label: "", number: "", issued_at: today, expires_at: plus90, alert_days: "15" });
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: () => createCertificate(f, file),
    onSuccess: onSaved,
    onError: (e: any) => setError(e?.response?.data?.detail ?? e?.response?.data?.message ?? t("common.requestFailed")),
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={t("fc.addCert")} className="max-w-md">
      <form className="grid grid-cols-2 gap-3" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
        <div className="col-span-2 space-y-1"><Label htmlFor="c-type">{t("fc.certType")}</Label>
          <Select id="c-type" value={f.type} onChange={set("type")}>
            <option value="tax_clearance">{t("fc.cert.tax_clearance")}</option>
            <option value="cnss_clearance">{t("fc.cert.cnss_clearance")}</option>
            <option value="other">{t("fc.cert.other")}</option>
          </Select></div>
        {f.type === "other" && <div className="col-span-2 space-y-1"><Label htmlFor="c-label">{t("loc.whLabel")}</Label><Input id="c-label" value={f.label} onChange={set("label")} required /></div>}
        <div className="col-span-2 space-y-1"><Label htmlFor="c-num">{t("fc.number")}</Label><Input id="c-num" value={f.number} onChange={set("number")} /></div>
        <div className="space-y-1"><Label htmlFor="c-issued">{t("fc.issued")}</Label><Input id="c-issued" type="date" value={f.issued_at} onChange={set("issued_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="c-exp">{t("fc.expires")}</Label><Input id="c-exp" type="date" value={f.expires_at} onChange={set("expires_at")} required /></div>
        <div className="space-y-1"><Label htmlFor="c-alert">{t("fc.alertDays")}</Label><Input id="c-alert" type="number" min="0" value={f.alert_days} onChange={set("alert_days")} /></div>
        <div className="space-y-1"><Label htmlFor="c-file">{t("fc.scan")}</Label><Input id="c-file" type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></div>
        <p className="col-span-2 text-xs text-text-3">{t("fc.expiryHint")}</p>
        {error && <p className="col-span-2 text-sm text-danger">{error}</p>}
        <Button type="submit" className="col-span-2" disabled={save.isPending}>{t("common.save")}</Button>
      </form>
    </Dialog>
  );
}

function Stat({ label, value, hint, tone }: { label: string; value: string; hint?: string; tone?: string }) {
  return (
    <div className="rounded-xl border border-border bg-surface-card p-4">
      <div className="text-xs uppercase tracking-wide text-text-3">{label}</div>
      <div className="mt-1 text-xl font-semibold" style={{ color: tone ? `var(--${tone}-400)` : undefined }}>{value}</div>
      {hint && <div className="text-xs text-text-3">{hint}</div>}
    </div>
  );
}
