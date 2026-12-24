import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { listAccounts } from "@/api/accounting";
import { cancelCutoff, createCutoff, createDeferral, listDeferrals, previewCutoff, previewDeferral, stopDeferral, type Cutoff, type Deferral, type DeferralLine } from "@/api/planning";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { running: "amber", done: "green", stopped: "sky", pending: "sky", posted: "green", cancelled: "red" };
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;
const LEDGER_KEYS = ["deferrals", "budget", "journal", "trial-balance", "income-statement", "fs-bilan", "fs-gl"];

export default function DeferralsPage() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["deferrals"], queryFn: listDeferrals });
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  const open = q.data?.results.find((d) => d.id === openId);
  const waiting = (kind: Deferral["kind"]) => (q.data?.results ?? []).filter((d) => d.kind === kind).reduce((s, d) => s + d.remaining, 0);
  return (
    <div className="space-y-6">
      <PageHead title={t("df.title")} sub={t("df.sub")}>
        <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" /> {t("df.new")}</Button>
      </PageHead>
      {q.isLoading || !q.data ? <TableSkeleton rows={4} /> : (
        <>
          <p className="text-sm text-text-2">{t("df.waiting.expense")} <strong>{formatTnd(waiting("expense"))}</strong> · {t("df.waiting.income")} <strong>{formatTnd(waiting("income"))}</strong></p>
          <Table>
            <THead><tr><Th>{t("df.label")}</Th><Th>{t("df.kind")}</Th><Th>{t("df.account")}</Th><Th>{t("df.period")}</Th>
              <Th className="text-end">{t("df.amount")}</Th><Th className="text-end">{t("df.remaining")}</Th><Th>{t("decl.status")}</Th></tr></THead>
            <TBody>
              {q.data.results.map((d) => (
                <tr key={d.id}>
                  <Td><button type="button" className="text-start font-medium hover:underline" onClick={() => setOpenId(d.id)}>{d.label}</button> <span className="text-xs text-text-3">{d.number}{d.reference ? ` · ${d.reference}` : ""}</span></Td>
                  <Td>{t(`df.kind.${d.kind}`)}</Td><Td>{d.account_code} {d.account_name}</Td><Td className="whitespace-nowrap">{d.starts_on} – {d.ends_on}</Td>
                  <Td className="whitespace-nowrap text-end">{formatTnd(d.amount)}</Td><Td className="whitespace-nowrap text-end">{formatTnd(d.remaining)}</Td>
                  <Td><Badge tone={TONE[d.status]}>{t(`df.st.${d.status}`)}</Badge></Td>
                </tr>
              ))}
              {q.data.results.length === 0 && <tr><Td colSpan={7} className="text-text-3">{t("df.none")}</Td></tr>}
            </TBody>
          </Table>
          <Undelivered cutoffs={q.data.cutoffs} />
        </>
      )}
      {creating && <CreateDialog onClose={() => setCreating(false)} onCreated={(id) => { setCreating(false); setOpenId(id); }} />}
      {open && <DetailDialog d={open} onClose={() => setOpenId(null)} />}
    </div>
  );
}

function useLedgerRefresh() {
  const qc = useQueryClient();
  return () => LEDGER_KEYS.forEach((k) => qc.invalidateQueries({ queryKey: [k] }));
}

function Undelivered({ cutoffs }: { cutoffs: Cutoff[] }) {
  const { t } = useI18n();
  const refresh = useLedgerRefresh();
  const now = new Date();
  const today = now.toISOString().slice(0, 10);
  // The last year end already reached.
  const lastYearEnd = today.endsWith("12-31") ? today : `${now.getFullYear() - 1}-12-31`;
  const [date, setDate] = useState(lastYearEnd);
  const [error, setError] = useState("");
  const p = useQuery({ queryKey: ["deferrals", "cutoff", date], queryFn: () => previewCutoff(date), enabled: date !== "" });
  const run = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: () => { setError(""); refresh(); }, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  const done = cutoffs.some((c) => c.cutoff_date === date && c.status === "posted");
  return (
    <section className="space-y-3">
      <h2 className="font-semibold">{t("df.cut.title")}</h2>
      <p className="max-w-3xl text-sm text-text-3">{t("df.cut.sub")}</p>
      <div className="flex flex-wrap items-end gap-3">
        <div className="space-y-1"><Label htmlFor="df-cut">{t("df.cut.date")}</Label><Input id="df-cut" type="date" max={today} value={date} onChange={(e) => { setDate(e.target.value); setError(""); }} /></div>
        <Button disabled={run.isPending || done || !(p.data && p.data.total > 0)} onClick={() => run.mutate(() => createCutoff(date))}>{t("df.cut.post")}</Button>
        {done && <Badge tone="green">{t("df.cut.done")}</Badge>}
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {p.data && (p.data.sales.length === 0 ? <p className="text-sm text-text-3">{t("df.cut.none")}</p> : (
        <Table>
          <THead><tr><Th>{t("df.cut.sale")}</Th><Th>{t("wh.customer")}</Th><Th className="text-end">{t("df.cut.amount")}</Th></tr></THead>
          <TBody>
            {p.data.sales.map((s) => <tr key={s.sale_id}><Td>{s.number}</Td><Td>{s.customer}</Td><Td className="text-end">{formatTnd(s.amount)}</Td></tr>)}
            <tr className="font-semibold"><Td colSpan={2}>{t("common.total")}</Td><Td className="text-end">{formatTnd(p.data.total)}</Td></tr>
          </TBody>
        </Table>
      ))}
      {cutoffs.length > 0 && (
        <Table>
          <THead><tr><Th>{t("df.cut.history")}</Th><Th className="text-end">{t("df.amount")}</Th><Th>{t("decl.status")}</Th><Th /></tr></THead>
          <TBody>{cutoffs.map((c) => (
            <tr key={c.id}><Td>{c.cutoff_date}</Td><Td className="text-end">{formatTnd(c.amount)}</Td><Td><Badge tone={TONE[c.status]}>{t(`df.st.${c.status}`)}</Badge></Td>
              <Td className="text-end">{c.status === "posted" && <Button size="sm" variant="ghost" disabled={run.isPending} onClick={() => run.mutate(() => cancelCutoff(c.id))}>{t("df.cut.cancel")}</Button>}</Td></tr>
          ))}</TBody>
        </Table>
      )}
    </section>
  );
}

function Lines({ rows }: { rows: DeferralLine[] }) {
  const { t } = useI18n();
  return (
    <div className="max-h-[20rem] overflow-auto">
      <Table>
        <THead><tr><Th>{t("df.postedOn")}</Th><Th className="text-end">{t("df.amount")}</Th><Th /></tr></THead>
        <TBody>{rows.map((r, i) => <tr key={i}><Td>{r.due_on}</Td><Td className="text-end">{formatTnd(r.amount)}</Td>
          <Td>{r.status && <Badge tone={TONE[r.status]}>{t(`df.st.${r.status}`)}</Badge>}</Td></tr>)}</TBody>
      </Table>
    </div>
  );
}

function DetailDialog({ d, onClose }: { d: Deferral; onClose: () => void }) {
  const { t } = useI18n();
  const refresh = useLedgerRefresh();
  const [asking, setAsking] = useState(false);
  const [error, setError] = useState("");
  const stop = useMutation({ mutationFn: () => stopDeferral(d.id), onSuccess: () => { setAsking(false); refresh(); }, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  return (
    <Dialog open onClose={onClose} title={`${d.label} — ${d.number}`} className="max-w-2xl">
      <div className="space-y-3 text-sm">
        <div className="flex flex-wrap items-center gap-3"><Badge tone={TONE[d.status]}>{t(`df.st.${d.status}`)}</Badge>
          <span>{t(`df.kind.${d.kind}`)} · {d.account_code} {d.account_name} · {formatTnd(d.amount)}</span>
          <span className="ms-auto">{t("df.remaining")} <strong>{formatTnd(d.remaining)}</strong></span></div>
        <Lines rows={d.lines} />
        {d.status === "running" && (asking ? (
          <div className="space-y-2"><p>{t("df.stopHint")}</p><Button disabled={stop.isPending} onClick={() => stop.mutate()}>{t("df.stopConfirm")}</Button></div>
        ) : <Button variant="outline" onClick={() => setAsking(true)}>{t("df.stop")}</Button>)}
        {error && <p role="alert" className="text-danger">{error}</p>}
      </div>
    </Dialog>
  );
}

function CreateDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (id: number) => void }) {
  const { t } = useI18n();
  const refresh = useLedgerRefresh();
  const accounts = useQuery({ queryKey: ["accounts"], queryFn: listAccounts });
  const today = new Date().toISOString().slice(0, 10);
  const [f, setF] = useState({ kind: "expense", label: "", reference: "", account_id: "", amount: "", recorded_on: today, starts_on: today, ends_on: "", method: "months" });
  const [preview, setPreview] = useState<DeferralLine[]>([]);
  const [error, setError] = useState("");
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value, ...(k === "kind" ? { account_id: "" } : {}) }));
  const terms = { amount: Number(f.amount), recorded_on: f.recorded_on, starts_on: f.starts_on, ends_on: f.ends_on, method: f.method };
  const ready = terms.amount > 0 && f.recorded_on !== "" && f.starts_on !== "" && f.ends_on > f.starts_on;
  useEffect(() => {
    if (!ready) { setPreview([]); return; }
    let stale = false;
    const h = setTimeout(() => { previewDeferral(terms).then((r) => { if (!stale) setPreview(r); }).catch(() => { if (!stale) setPreview([]); }); }, 300);
    return () => { stale = true; clearTimeout(h); };
  }, [ready, f.amount, f.recorded_on, f.starts_on, f.ends_on, f.method]); // eslint-disable-line react-hooks/exhaustive-deps
  const save = useMutation({
    mutationFn: () => createDeferral({ ...terms, kind: f.kind, label: f.label, reference: f.reference, account_id: Number(f.account_id) }),
    onSuccess: (d) => { refresh(); onCreated(d.id); }, onError: (e) => setError(errText(e, t("common.requestFailed"))),
  });
  return (
    <Dialog open onClose={onClose} title={t("df.new")} className="max-w-3xl">
      <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
        <p className="text-sm text-text-3">{t("df.newHint")}</p>
        <div className="grid gap-3 sm:grid-cols-3">
          <Field id="df-kind" label={t("df.kind")}><Select id="df-kind" value={f.kind} onChange={set("kind")}><option value="expense">{t("df.kind.expense")}</option><option value="income">{t("df.kind.income")}</option></Select></Field>
          <Field id="df-label" label={t("df.label")}><Input id="df-label" value={f.label} onChange={set("label")} required maxLength={160} /></Field>
          <Field id="df-ref" label={t("df.reference")}><Input id="df-ref" value={f.reference} onChange={set("reference")} maxLength={80} /></Field>
          <Field id="df-account" label={t("df.bookedOn")}><Select id="df-account" value={f.account_id} onChange={set("account_id")} required><option value="">…</option>
            {(accounts.data ?? []).filter((a) => a.type === f.kind && a.is_active).map((a) => <option key={a.id} value={a.id}>{a.code} {a.name}</option>)}</Select></Field>
          <Field id="df-amount" label={t("df.amountHt")}><Input id="df-amount" type="number" min="0.001" step="0.001" value={f.amount} onChange={set("amount")} required /></Field>
          <Field id="df-recorded" label={t("df.recordedOn")}><Input id="df-recorded" type="date" value={f.recorded_on} onChange={set("recorded_on")} required /></Field>
          <Field id="df-start" label={t("df.start")}><Input id="df-start" type="date" value={f.starts_on} onChange={set("starts_on")} required /></Field>
          <Field id="df-end" label={t("df.end")}><Input id="df-end" type="date" value={f.ends_on} onChange={set("ends_on")} required /></Field>
          <Field id="df-method" label={t("df.method")}><Select id="df-method" value={f.method} onChange={set("method")}><option value="months">{t("df.method.months")}</option><option value="days">{t("df.method.days")}</option></Select></Field>
        </div>
        {preview.length > 0 && <Lines rows={preview} />}
        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        <Button type="submit" disabled={save.isPending || !ready}>{t("df.create")}</Button>
      </form>
    </Dialog>
  );
}

function Field({ id, label, children }: { id: string; label: string; children: ReactNode }) {
  return <div className="space-y-1"><Label htmlFor={id}>{label}</Label>{children}</div>;
}
