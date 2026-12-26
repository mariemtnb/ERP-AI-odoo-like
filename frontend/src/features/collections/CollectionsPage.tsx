import { today } from "@/lib/dates";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { FileDown, Mail, MessageSquare, Printer, Send } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Segmented } from "@/components/ui/segmented";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  chargeInterest, createReminder, downloadDebitNote, downloadLetter, followup, getAging, getBounced, getCustomerCredit, getDunning,
  markDoubtful, sendReminder, setProvision, writeOff, type Reminder,
} from "@/api/collections";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

export default function CollectionsPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState("aging");
  const [customerId, setCustomerId] = useState<number | null>(null);
  return (
    <div className="space-y-6">
      <PageHead title={t("cc.title")} sub={t("cc.sub")} />
      <Segmented id="cc-tab" value={tab} onChange={setTab} options={[
        { value: "aging", label: t("cc.tab.aging") }, { value: "dunning", label: t("cc.tab.dunning") }, { value: "cheques", label: t("cc.tab.cheques") },
      ]} />
      {tab === "aging" && <AgingTab onOpen={setCustomerId} />}
      {tab === "dunning" && <DunningTab onOpen={setCustomerId} />}
      {tab === "cheques" && <ChequesTab />}
      {customerId !== null && <CustomerDialog id={customerId} onClose={() => setCustomerId(null)} />}
    </div>
  );
}

function AgingTab({ onOpen }: { onOpen: (id: number) => void }) {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["aging"], queryFn: getAging });
  if (q.isLoading || !q.data) return <TableSkeleton rows={6} />;
  const cols = ["not_due", "d1_30", "d31_60", "d61_90", "over_90"] as const;
  return (
    <Table>
      <THead><tr><Th>{t("wh.customer")}</Th>{cols.map((c) => <Th key={c} className="text-end">{t(`cc.b.${c}`)}</Th>)}<Th className="text-end">{t("common.total")}</Th></tr></THead>
      <TBody>
        {q.data.rows.map((r) => (
          <tr key={r.customer_id} className="cursor-pointer" onClick={() => onOpen(r.customer_id)}>
            <Td>{r.name} {r.is_doubtful && <Badge tone="red" className="ms-1">{t("cc.doubtful")}</Badge>}</Td>
            {cols.map((c) => <Td key={c} className={`text-end ${c === "over_90" && r[c] > 0 ? "text-rose-400" : ""}`}>{r[c] ? formatTnd(r[c]) : "—"}</Td>)}
            <Td className="text-end font-semibold">{formatTnd(r.total)}</Td>
          </tr>
        ))}
        {q.data.rows.length === 0 && <tr><Td colSpan={7} className="text-text-3">{t("cc.nothingOwed")}</Td></tr>}
        <tr className="font-semibold"><Td>{t("common.total")}</Td>{cols.map((c) => <Td key={c} className="text-end">{formatTnd(q.data!.totals[c] ?? 0)}</Td>)}<Td className="text-end">{formatTnd(q.data.totals.total ?? 0)}</Td></tr>
      </TBody>
    </Table>
  );
}

function CustomerDialog({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["customer-credit", id], queryFn: () => getCustomerCredit(id) });
  const [error, setError] = useState("");
  const [pct, setPct] = useState("50");
  const [amount, setAmount] = useState("");
  const [vatProof, setVatProof] = useState("");
  const [sending, setSending] = useState<Reminder | null>(null);
  const done = () => { setError(""); qc.invalidateQueries({ queryKey: ["customer-credit", id] }); qc.invalidateQueries({ queryKey: ["aging"] }); qc.invalidateQueries({ queryKey: ["dunning"] }); };
  const run = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: done, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  const c = q.data;

  return (
    <Dialog open onClose={onClose} title={c?.name ?? "…"} className="max-w-4xl">
      {!c ? <TableSkeleton rows={6} /> : (
        <div className="space-y-4 text-sm">
          <div className="grid gap-3 sm:grid-cols-4">
            <Kpi label={t("cc.balance")} value={formatTnd(c.balance)} />
            <Kpi label={t("cc.overdue")} value={formatTnd(c.overdue)} tone={c.overdue > 0 ? "rose" : undefined} />
            <Kpi label={t("cc.exposure")} value={formatTnd(c.exposure)} />
            <Kpi label={t("cc.creditLimit")} value={c.credit_limit !== null ? formatTnd(c.credit_limit) : t("cc.noLimit")} />
          </div>
          {c.issues.length > 0 && (
            <div className="flex flex-wrap gap-2">{c.issues.map((i) => <Badge key={i.code} tone="amber">{t(`cc.issue.${i.code}`)}</Badge>)}</div>
          )}

          <Table>
            <THead><tr><Th>{t("cc.document")}</Th><Th>{t("fc.due")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th className="text-end">{t("cc.open")}</Th><Th className="text-end">{t("cc.daysLate")}</Th></tr></THead>
            <TBody>
              {c.items.map((i) => (
                <tr key={`${i.type}-${i.id}`}>
                  <Td>{i.number} <span className="text-xs text-text-3">{t(`cc.type.${i.type}`)}</span></Td><Td>{i.due_date}</Td>
                  <Td className="text-end">{formatTnd(i.amount)}</Td><Td className="text-end">{formatTnd(i.open)}</Td>
                  <Td className={`text-end ${i.days_overdue > 0 ? "text-rose-400" : ""}`}>{i.days_overdue || "—"}</Td>
                </tr>
              ))}
              {c.items.length === 0 && <tr><Td colSpan={5} className="text-text-3">{t("cc.nothingOwed")}</Td></tr>}
            </TBody>
          </Table>

          {c.plans.some((p) => p.interest.total > 0) && (
            <div className="rounded-lg border border-border p-3">
              <div className="mb-2 font-semibold">{t("cc.lateInterest")}</div>
              {c.plans.filter((p) => p.interest.total > 0).map((p) => (
                <div key={p.id} className="flex items-center justify-between py-1">
                  <span>{p.number} — {formatTnd(p.interest.total)} ({p.interest.rate} %/an)</span>
                  <Button size="sm" onClick={() => run.mutate(() => chargeInterest(p.id))}>{t("cc.chargeInterest")}</Button>
                </div>
              ))}
            </div>
          )}
          {c.interest_notes.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {c.interest_notes.map((n) => <Button key={n.id} size="sm" variant="ghost" onClick={() => downloadDebitNote(n)}><FileDown className="h-4 w-4" /> {n.number} · {formatTnd(n.amount)}</Button>)}
            </div>
          )}

          <div className="flex flex-wrap items-center gap-2 rounded-lg border border-border p-3">
            <Button size="sm" disabled={c.overdue <= 0 || run.isPending} onClick={() => run.mutate(async () => setSending(await createReminder(c.customer_id)))}>
              <Send className="h-4 w-4" /> {t("cc.newReminder")}
            </Button>
            {!c.is_doubtful ? (
              <>
                <span className="ms-4">{t("cc.provisionPct")}</span>
                <Input className="w-20" type="number" min="0" max="100" value={pct} onChange={(e) => setPct(e.target.value)} aria-label={t("cc.provisionPct")} />
                <Button size="sm" variant="outline" disabled={c.balance <= 0} onClick={() => run.mutate(() => markDoubtful(c.customer_id, Number(pct)))}>{t("cc.markDoubtful")}</Button>
              </>
            ) : (
              <>
                <Badge tone="red">{t("cc.doubtful")}</Badge>
                <span className="text-text-3">{t("cc.provision")} {formatTnd(c.provision_amount)} · {t("cc.writtenOff")} {formatTnd(c.written_off_amount)}</span>
                <Input className="w-28" type="number" step="0.001" min="0" value={amount} onChange={(e) => setAmount(e.target.value)} aria-label={t("decl.amount")} placeholder={t("decl.amount")} />
                <Button size="sm" variant="outline" disabled={!amount} onClick={() => run.mutate(() => setProvision(c.customer_id, Number(amount)))}>{t("cc.setProvision")}</Button>
                <Input className="w-56" value={vatProof} onChange={(e) => setVatProof(e.target.value)} aria-label={t("tva.vatProof")} placeholder={t("tva.vatProof")} title={t("tva.vatProofHint")} />
                <Button size="sm" variant="outline" disabled={!amount} onClick={() => run.mutate(() => writeOff(c.customer_id, Number(amount), vatProof.trim() || undefined))}>{t("cc.writeOff")}</Button>
              </>
            )}
          </div>
          {error && <p className="text-danger">{error}</p>}

          {c.reminders.length > 0 && (
            <Table>
              <THead><tr><Th>{t("wh.date")}</Th><Th>{t("cc.level")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th>{t("cc.channels")}</Th><Th /></tr></THead>
              <TBody>
                {c.reminders.map((r) => (
                  <tr key={r.id}>
                    <Td>{r.created_at.slice(0, 10)}</Td><Td>{r.level}</Td><Td className="text-end">{formatTnd(r.amount_overdue)}</Td>
                    <Td>{Object.keys(r.channels ?? {}).map((ch) => t(`cc.ch.${ch}`)).join(", ") || "—"}</Td>
                    <Td className="text-end"><Button size="sm" variant="ghost" onClick={() => setSending(r)}><Send className="h-4 w-4" /></Button></Td>
                  </tr>
                ))}
              </TBody>
            </Table>
          )}
        </div>
      )}
      {sending && <SendDialog r={sending} onClose={() => { setSending(null); done(); }} />}
    </Dialog>
  );
}

function SendDialog({ r, onClose }: { r: Reminder; onClose: () => void }) {
  const { t } = useI18n();
  const [msg, setMsg] = useState("");
  const [err, setErr] = useState("");
  const send = (channels: string[]) => sendReminder(r.id, channels).then(() => { setErr(""); setMsg(t("cc.sent")); }).catch((e) => setErr(errText(e, t("common.requestFailed"))));
  return (
    <Dialog open onClose={onClose} title={`${t("cc.reminder")} — ${t("cc.level")} ${r.level}`} className="max-w-md">
      <div className="space-y-3 text-sm">
        <p className="text-text-2">{t(`cc.levelText.${r.level}`)} · {formatTnd(r.amount_overdue)}</p>
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => send(["email"])}><Mail className="h-4 w-4" /> {t("cc.ch.email")}</Button>
          <Button variant="outline" onClick={() => send(["sms"])}><MessageSquare className="h-4 w-4" /> {t("cc.ch.sms")}</Button>
          <Button variant="outline" onClick={() => { downloadLetter(r); send(["letter"]); }}><Printer className="h-4 w-4" /> {t("cc.ch.letter")}</Button>
        </div>
        {msg && <p className="text-positive">{msg}</p>}
        {err && <p className="text-danger">{err}</p>}
      </div>
    </Dialog>
  );
}

function DunningTab({ onOpen }: { onOpen: (id: number) => void }) {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["dunning"], queryFn: getDunning });
  if (q.isLoading || !q.data) return <TableSkeleton rows={5} />;
  return (
    <div className="space-y-3">
      <p className="text-sm text-text-3">{t("cc.dunningSub")}</p>
      <Table>
        <THead><tr><Th>{t("wh.customer")}</Th><Th className="text-end">{t("cc.overdue")}</Th><Th className="text-end">{t("cc.daysLate")}</Th><Th>{t("cc.level")}</Th><Th>{t("cc.lastReminder")}</Th><Th /></tr></THead>
        <TBody>
          {q.data.candidates.map((c) => (
            <tr key={c.customer_id} className="cursor-pointer" onClick={() => onOpen(c.customer_id)}>
              <Td>{c.name}</Td><Td className="text-end">{formatTnd(c.amount_overdue)}</Td><Td className="text-end">{c.oldest_days}</Td>
              <Td><Badge tone={c.level >= 3 ? "red" : c.level === 2 ? "amber" : "sky"}>{c.level}</Badge></Td>
              <Td>{c.last_reminder ? `${c.last_reminder.date} (${c.last_reminder.level})` : "—"}</Td>
              <Td>{c.due && <Badge tone="amber">{t("cc.toSend")}</Badge>}</Td>
            </tr>
          ))}
          {q.data.candidates.length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("cc.nothingOverdue")}</Td></tr>}
        </TBody>
      </Table>
    </div>
  );
}

function ChequesTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["bounced"], queryFn: getBounced });
  const [err, setErr] = useState("");
  const step = (id: number, s: string) => followup(id, s, today())
    .then(() => { setErr(""); qc.invalidateQueries({ queryKey: ["bounced"] }); }).catch((e) => setErr(errText(e, t("common.requestFailed"))));
  if (q.isLoading || !q.data) return <TableSkeleton rows={4} />;
  return (
    <div className="space-y-3">
      <p className="text-sm text-text-3">{t("cc.chequesSub")}</p>
      {err && <p className="text-sm text-danger">{err}</p>}
      <Table>
        <THead><tr><Th>{t("cc.cheque")}</Th><Th>{t("wh.customer")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th>{t("cc.bouncedOn")}</Th><Th>{t("decl.status")}</Th><Th>{t("cc.deadline")}</Th><Th /></tr></THead>
        <TBody>
          {q.data.map((i) => (
            <tr key={i.id}>
              <Td>{i.number} <span className="text-xs text-text-3">{i.instrument_reference}</span></Td><Td>{i.customer_name}</Td>
              <Td className="text-end">{formatTnd(Number(i.amount))}</Td><Td>{i.bounced_at}</Td>
              <Td><Badge tone="amber">{t(`cc.fu.${i.followup_status || "notice"}`)}</Badge></Td>
              <Td className="text-xs">{i.followup_status === "notice" ? `${t("cc.cnpExpected")} ${i.cnp_expected_at ?? "—"}` : i.regularisation_deadline ? `${t("cc.regularisationBy")} ${i.regularisation_deadline}` : "—"}</Td>
              <Td className="whitespace-nowrap text-end">
                {i.followup_status === "notice" && <Button size="sm" variant="outline" onClick={() => step(i.id, "cnp")}>{t("cc.fu.cnp")}</Button>}
                {i.followup_status === "cnp" && <Button size="sm" variant="outline" onClick={() => step(i.id, "complaint")}>{t("cc.fu.complaint")}</Button>}
              </Td>
            </tr>
          ))}
          {q.data.length === 0 && <tr><Td colSpan={7} className="text-text-3">{t("cc.noBounced")}</Td></tr>}
        </TBody>
      </Table>
    </div>
  );
}

function Kpi({ label, value, tone }: { label: string; value: string; tone?: string }) {
  return (
    <div className="rounded-xl border border-border bg-surface-card p-3">
      <div className="text-xs uppercase tracking-wide text-text-3">{label}</div>
      <div className="mt-1 text-lg font-semibold" style={{ color: tone ? `var(--${tone}-400)` : undefined }}>{value}</div>
    </div>
  );
}
