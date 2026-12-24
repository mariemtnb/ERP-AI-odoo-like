import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Copy, Download, Printer, ShieldCheck, Undo2 } from "lucide-react";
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
  closeDay,
  copyTicket,
  createIncident,
  downloadClosure,
  exportJournal,
  getPosOrder,
  getRegisterStatus,
  listClosures,
  listIncidents,
  listTickets,
  ONSITE_CATEGORIES,
  printTicket,
  refundOrder,
  updateIncident,
  verifyJournal,
  type OnsiteCategory,
  type PosTicket,
  type RegisterStatus,
} from "@/api/posRegister";
import { updateCompanyProfile } from "@/api/tunisia";
import { useAuth } from "@/features/auth/AuthContext";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

type Tab = "tickets" | "closings" | "compliance";

const detail = (e: any, fallback: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? e?.message ?? fallback;
const when = (iso: string) => new Date(iso).toLocaleString("fr-FR", { dateStyle: "short", timeStyle: "short" });
/** Value for a datetime-local field, in the user's own time. */
const localNow = () => {
  const d = new Date();
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const day = (offset = 0) => {
  const d = new Date();
  d.setDate(d.getDate() + offset);
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};

/** Register journal: tickets, daily closings and the obligations of on-site consumption. */
export default function PosRegisterPage() {
  const { t } = useI18n();
  const { user } = useAuth();
  const manager = ["admin", "manager", "super_admin"].includes(user?.role ?? "");
  const [tab, setTab] = useState<Tab>("tickets");

  return (
    <div className="space-y-6">
      <PageHead title={t("reg.title")} sub={t("reg.sub")} />
      {manager && (
        <Segmented<Tab> id="pos-register" value={tab} onChange={setTab}
          options={(["tickets", "closings", "compliance"] as Tab[]).map((v) => ({ value: v, label: t(`reg.tab.${v}`) }))} />
      )}
      {tab === "tickets" && <Tickets manager={manager} />}
      {tab === "closings" && manager && <Closings />}
      {tab === "compliance" && manager && <Compliance admin={user?.role !== "manager"} />}
    </div>
  );
}

function Pager({ page, count, onPage }: { page: number; count: number; onPage: (p: number) => void }) {
  const { t } = useI18n();
  const pages = Math.max(1, Math.ceil(count / 20));
  if (pages === 1) return null;
  return (
    <div className="flex items-center justify-end gap-2 text-sm">
      <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => onPage(page - 1)}>{t("reg.prev")}</Button>
      <span className="text-text-3">{page} / {pages}</span>
      <Button size="sm" variant="secondary" disabled={page >= pages} onClick={() => onPage(page + 1)}>{t("reg.next")}</Button>
    </div>
  );
}

/* ---------- tickets ---------- */
function Tickets({ manager }: { manager: boolean }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [date, setDate] = useState("");
  const [operation, setOperation] = useState("");
  const [page, setPage] = useState(1);
  const [error, setError] = useState("");
  const [refunding, setRefunding] = useState<PosTicket | null>(null);
  const q = useQuery({
    queryKey: ["pos-tickets", date, operation, page],
    queryFn: () => listTickets({ date: date || undefined, operation: operation || undefined, page }),
  });
  const refresh = () => qc.invalidateQueries({ queryKey: ["pos-tickets"] });

  const print = useMutation({ mutationFn: printTicket, onMutate: () => setError(""), onError: (e) => setError(detail(e, t("reg.error"))), onSettled: refresh });
  const copy = useMutation({
    mutationFn: async (id: number) => printTicket(await copyTicket(id)),
    onMutate: () => setError(""), onError: (e) => setError(detail(e, t("reg.error"))), onSettled: refresh,
  });

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <Input type="date" className="w-40" aria-label={t("reg.date")} value={date} onChange={(e) => { setDate(e.target.value); setPage(1); }} />
        <Select className="w-48" aria-label={t("reg.operation")} value={operation} onChange={(e) => { setOperation(e.target.value); setPage(1); }}>
          <option value="">{t("reg.all")}</option>
          {["sale", "refund", "training"].map((o) => <option key={o} value={o}>{t(`reg.op.${o}`)}</option>)}
        </Select>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {q.isLoading ? <TableSkeleton rows={6} /> : (
        <Table>
          <THead><tr><Th>{t("reg.number")}</Th><Th>{t("reg.date")}</Th><Th>{t("reg.operation")}</Th>
            <Th className="text-end">{t("common.total")}</Th><Th /></tr></THead>
          <TBody>
            {(q.data?.results ?? []).map((x) => (
              <tr key={x.id}>
                <Td className="font-mono text-xs">{x.number}{x.order_number && <span className="block whitespace-nowrap text-text-3">{x.order_number}</span>}</Td>
                <Td><span className="whitespace-nowrap">{when(x.issued_at)}</span><span className="block text-xs text-text-3">{x.cashier}</span></Td>
                <Td>
                  <Badge tone={x.operation === "refund" ? "rose" : x.operation === "training" ? "amber" : "emerald"}>{t(`reg.op.${x.operation}`)}</Badge>{" "}
                  {x.kind !== "normal" && <Badge tone="neutral">{t(`reg.kind.${x.kind}`)}</Badge>}
                  {x.original_number && <span className="block text-xs text-text-3">{t("reg.of")} {x.original_number}</span>}
                </Td>
                <Td className="whitespace-nowrap text-end">{formatTnd(x.total)}</Td>
                <Td>
                  <div className="flex justify-end gap-1.5">
                    {!x.printed && (
                      <Button size="sm" variant="secondary" disabled={print.isPending} onClick={() => print.mutate(x)}><Printer className="h-4 w-4" /> {t("reg.print")}</Button>
                    )}
                    {x.printed && x.kind === "normal" && (
                      <Button size="sm" variant="secondary" disabled={copy.isPending} onClick={() => copy.mutate(x.id)}><Copy className="h-4 w-4" /> {t("reg.copy")}</Button>
                    )}
                    {manager && x.operation === "sale" && x.kind === "normal" && (
                      <Button size="sm" variant="secondary" onClick={() => setRefunding(x)}><Undo2 className="h-4 w-4" /> {t("reg.refund")}</Button>
                    )}
                  </div>
                </Td>
              </tr>
            ))}
            {q.data?.results.length === 0 && <tr><Td colSpan={5} className="text-text-3">{t("reg.noTicket")}</Td></tr>}
          </TBody>
        </Table>
      )}
      <Pager page={page} count={q.data?.count ?? 0} onPage={setPage} />
      {refunding && <RefundDialog key={refunding.id} ticket={refunding} onClose={() => setRefunding(null)} onDone={refresh} />}
    </div>
  );
}

function RefundDialog({ ticket, onClose, onDone }: { ticket: PosTicket; onClose: () => void; onDone: () => void }) {
  const { t } = useI18n();
  const [method, setMethod] = useState("cash");
  const [reason, setReason] = useState("");
  const [qty, setQty] = useState<Record<number, string>>({});
  const order = useQuery({ queryKey: ["pos-order", ticket.order], queryFn: () => getPosOrder(ticket.order!) });
  const lines = Object.entries(qty).filter(([, v]) => Number(v) > 0).map(([line, v]) => ({ line: Number(line), quantity: Number(v) }));
  const save = useMutation({
    mutationFn: () => refundOrder(ticket.order!, { method, reason, ...(lines.length ? { lines } : {}) }),
    onSuccess: () => { onDone(); onClose(); },
  });

  return (
    <Dialog open onClose={onClose} title={`${t("reg.refund")} — ${ticket.number}`}>
      <div className="space-y-4">
        <p className="text-sm text-text-3">{t("reg.refundHint")}</p>
        <Table>
          <THead><tr><Th>{t("reg.item")}</Th><Th className="text-end">{t("reg.soldQty")}</Th><Th className="text-end">{t("reg.refundQty")}</Th></tr></THead>
          <TBody>
            {(order.data?.lines ?? []).map((l) => (
              <tr key={l.id}>
                <Td>{l.product_name}</Td><Td className="text-end">{Number(l.quantity)}</Td>
                <Td className="text-end">
                  <Input type="number" min={0} max={Number(l.quantity)} step="any" className="ms-auto w-24 text-end" aria-label={`${t("reg.refundQty")} ${l.product_name}`}
                    value={qty[l.id] ?? ""} onChange={(e) => setQty((s) => ({ ...s, [l.id]: e.target.value }))} />
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="rf-reason">{t("reg.reason")}</Label>
            <Input id="rf-reason" maxLength={200} value={reason} onChange={(e) => setReason(e.target.value)} /></div>
          <div className="space-y-1.5"><Label htmlFor="rf-method">{t("reg.refundMethod")}</Label>
            <Select id="rf-method" value={method} onChange={(e) => setMethod(e.target.value)}>
              {["cash", "card", "cheque"].map((m) => <option key={m} value={m}>{t(`pos.${m}`)}</option>)}
            </Select></div>
        </div>
        {save.isError && <p role="alert" className="text-sm text-danger">{detail(save.error, t("reg.error"))}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>{t("common.cancel")}</Button>
          <Button disabled={!reason.trim() || !order.data} loading={save.isPending} onClick={() => save.mutate()}>
            {lines.length ? t("reg.refundLines") : t("reg.refundAll")}
          </Button>
        </div>
      </div>
    </Dialog>
  );
}

/* ---------- closings ---------- */
function Closings() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [error, setError] = useState("");
  const status = useQuery({ queryKey: ["pos-register"], queryFn: getRegisterStatus });
  const q = useQuery({ queryKey: ["pos-closures", page], queryFn: () => listClosures(page) });
  const close = useMutation({
    mutationFn: closeDay,
    onMutate: () => setError(""),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["pos-closures"] }); qc.invalidateQueries({ queryKey: ["pos-register"] }); },
    onError: (e) => setError(detail(e, t("reg.error"))),
  });
  const waiting = status.data?.unclosed_tickets ?? 0;

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-text-3">{t("reg.closingHint")}</p>
        <Button disabled={waiting === 0} loading={close.isPending} onClick={() => close.mutate()}>{t("reg.closeNow")} ({waiting})</Button>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {q.isLoading ? <TableSkeleton rows={5} /> : (
        <Table>
          <THead><tr><Th>N°</Th><Th>{t("reg.day")}</Th><Th>{t("reg.tab.tickets")}</Th><Th className="text-end">{t("reg.sales")}</Th><Th className="text-end">{t("reg.refunds")}</Th>
            <Th className="text-end">{t("reg.net")}</Th><Th className="text-end">{t("reg.perpetual")}</Th><Th /></tr></THead>
          <TBody>
            {(q.data?.results ?? []).map((c) => (
              <tr key={c.id}>
                <Td>{c.number}</Td>
                <Td>{c.business_date} {c.automatic && <span className="text-xs text-text-3">{t("reg.automatic")}</span>}</Td>
                <Td className="font-mono text-xs">{c.first_ticket} → {c.last_ticket}</Td>
                <Td className="text-end">{formatTnd(c.report.sales)}</Td><Td className="text-end">{formatTnd(c.report.refunds)}</Td>
                <Td className="text-end font-medium">{formatTnd(c.total)}</Td><Td className="text-end">{formatTnd(c.report.perpetual_total)}</Td>
                <Td className="text-end">
                  <Button size="sm" variant="secondary" onClick={() => downloadClosure(c).catch((e) => setError(detail(e, t("reg.error"))))}><Download className="h-4 w-4" /> PDF</Button>
                </Td>
              </tr>
            ))}
            {q.data?.results.length === 0 && <tr><Td colSpan={8} className="text-text-3">{t("reg.noClosing")}</Td></tr>}
          </TBody>
        </Table>
      )}
      <Pager page={page} count={q.data?.count ?? 0} onPage={setPage} />
    </div>
  );
}

/* ---------- compliance ---------- */
function Compliance({ admin }: { admin: boolean }) {
  const { t } = useI18n();
  const [from, setFrom] = useState(day(-30));
  const [to, setTo] = useState(day());
  const [error, setError] = useState("");
  const status = useQuery({ queryKey: ["pos-register"], queryFn: getRegisterStatus });
  const check = useMutation({ mutationFn: verifyJournal });
  if (!status.data) return <TableSkeleton rows={5} />;
  const s = status.data;

  return (
    <div className="space-y-8">
      <section className="space-y-2">
        <h3 className="font-semibold">{t("reg.obligation")}</h3>
        {!s.onsite ? <p className="text-sm text-text-3">{t("reg.notConcerned")}</p> : (
          <>
            {!s.module_connected && (
              <p role="status" className="rounded-lg border p-3 text-sm" style={{ borderColor: "var(--amber-400)" }}>
                {t(s.mandatory ? "reg.mustUseApproved" : "reg.notApproved")}
              </p>
            )}
            <ul className="space-y-1 text-sm">
              <li>{t("reg.deadline")} : <strong>{s.deadline ?? t("reg.chooseCategory")}</strong></li>
              <li>{t("reg.module")} : <Badge tone={s.module_connected ? "emerald" : "amber"}>{t(s.module_connected ? "reg.connected" : "reg.notConnected")}</Badge></li>
              {s.missing.length > 0 && <li className="text-danger">{t("reg.missing")} : {s.missing.map((m) => t(`reg.missing.${m}`)).join(", ")}</li>}
            </ul>
          </>
        )}
      </section>

      <RegisterSettings key={`${s.onsite}${s.category}${s.register_id}${s.imdf}`} status={s} admin={admin} />

      <section className="space-y-2">
        <h3 className="font-semibold">{t("reg.integrity")}</h3>
        <p className="text-sm text-text-3">{t("reg.integrityHint")}</p>
        <div className="flex flex-wrap items-end gap-2">
          <Button variant="secondary" loading={check.isPending} onClick={() => check.mutate()}><ShieldCheck className="h-4 w-4" /> {t("reg.verify")}</Button>
          <Input type="date" className="w-40" aria-label={t("reg.from")} value={from} onChange={(e) => setFrom(e.target.value)} />
          <Input type="date" className="w-40" aria-label={t("reg.to")} value={to} onChange={(e) => setTo(e.target.value)} />
          <Button variant="secondary" disabled={!from || !to || to < from}
            onClick={() => { setError(""); exportJournal(from, to).catch((e) => setError(detail(e, t("reg.error")))); }}>
            <Download className="h-4 w-4" /> {t("reg.export")}
          </Button>
        </div>
        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        {check.isError && <p role="alert" className="text-sm text-danger">{detail(check.error, t("reg.error"))}</p>}
        {check.data && (
          <div role="status" className="text-sm">
            <Badge tone={check.data.ok ? "emerald" : "rose"}>{t(check.data.ok ? "reg.intact" : "reg.altered")}</Badge>{" "}
            {check.data.tickets} {t("reg.ticketsChecked")}, {check.data.closures} {t("reg.closingsChecked")}
            {check.data.problems.length > 0 && <ul className="mt-2 list-disc ps-5 text-danger">{check.data.problems.map((p) => <li key={p}>{p}</li>)}</ul>}
          </div>
        )}
      </section>

      <Incidents status={s} />
    </div>
  );
}

function RegisterSettings({ status, admin }: { status: RegisterStatus; admin: boolean }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [form, setForm] = useState({
    pos_onsite: status.onsite,
    pos_onsite_category: (status.category ?? "") as OnsiteCategory | "",
    pos_register_id: status.register_id ?? "",
    pos_imdf: status.imdf ?? "",
  });
  const save = useMutation({
    mutationFn: () => updateCompanyProfile({ ...form, pos_onsite_category: form.pos_onsite_category || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["pos-register"] }); qc.invalidateQueries({ queryKey: ["company-profile"] }); },
  });

  return (
    <section className="space-y-3">
      <h3 className="font-semibold">{t("reg.settings")}</h3>
      <label className="flex items-start gap-2 text-sm">
        <input type="checkbox" className="mt-1" disabled={!admin} checked={form.pos_onsite} onChange={(e) => setForm({ ...form, pos_onsite: e.target.checked })} />
        <span>{t("reg.onsite")}<span className="block text-xs text-text-3">{t("reg.onsiteHint")}</span></span>
      </label>
      {form.pos_onsite && (
        <div className="grid gap-3 md:grid-cols-3">
          <div className="space-y-1.5"><Label htmlFor="rg-cat">{t("reg.category")}</Label>
            <Select id="rg-cat" disabled={!admin} value={form.pos_onsite_category} onChange={(e) => setForm({ ...form, pos_onsite_category: e.target.value as OnsiteCategory | "" })}>
              <option value="">—</option>
              {ONSITE_CATEGORIES.map((c) => <option key={c} value={c}>{t(`reg.cat.${c}`)}</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label htmlFor="rg-id">{t("reg.registerId")}</Label>
            <Input id="rg-id" maxLength={60} disabled={!admin} value={form.pos_register_id} onChange={(e) => setForm({ ...form, pos_register_id: e.target.value })} /></div>
          <div className="space-y-1.5"><Label htmlFor="rg-imdf">{t("reg.imdf")}</Label>
            <Input id="rg-imdf" maxLength={60} disabled={!admin} value={form.pos_imdf} onChange={(e) => setForm({ ...form, pos_imdf: e.target.value })} />
            <p className="text-xs text-text-3">{t("reg.imdfHint")}</p></div>
        </div>
      )}
      {save.isError && <p role="alert" className="text-sm text-danger">{detail(save.error, t("reg.error"))}</p>}
      {admin ? <Button loading={save.isPending} onClick={() => save.mutate()}>{t("common.save")}</Button> : <p className="text-xs text-text-3">{t("reg.adminOnly")}</p>}
    </section>
  );
}

function Incidents({ status }: { status: RegisterStatus }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [start, setStart] = useState(localNow);
  const [text, setText] = useState("");
  const q = useQuery({ queryKey: ["pos-incidents"], queryFn: listIncidents });
  const refresh = () => { qc.invalidateQueries({ queryKey: ["pos-incidents"] }); qc.invalidateQueries({ queryKey: ["pos-register"] }); };
  const add = useMutation({
    mutationFn: () => createIncident({ started_at: new Date(start).toISOString(), description: text }),
    onSuccess: () => { setText(""); refresh(); },
  });
  const change = useMutation({
    mutationFn: ({ id, field }: { id: number; field: "ended_at" | "declared_at" }) => updateIncident(id, { [field]: "now" }),
    onSuccess: refresh,
  });
  const failed = add.error ?? change.error;

  return (
    <section className="space-y-3">
      <h3 className="font-semibold">{t("reg.incidents")}</h3>
      <p className="text-sm text-text-3">{t("reg.incidentsHint")}</p>
      <p className="text-sm">{t("reg.daysThisYear")} : <strong className={status.incident_days > status.incident_days_limit ? "text-danger" : ""}>{status.incident_days} / {status.incident_days_limit}</strong></p>
      <div className="flex flex-wrap items-end gap-2">
        <Input type="datetime-local" className="w-56" aria-label={t("reg.startedAt")} value={start} onChange={(e) => setStart(e.target.value)} />
        <Input className="w-80" maxLength={500} placeholder={t("reg.whatHappened")} aria-label={t("reg.whatHappened")} value={text} onChange={(e) => setText(e.target.value)} />
        <Button disabled={!start || !text.trim()} loading={add.isPending} onClick={() => add.mutate()}>{t("reg.addIncident")}</Button>
      </div>
      {failed && <p role="alert" className="text-sm text-danger">{detail(failed, t("reg.error"))}</p>}
      <Table>
        <THead><tr><Th>{t("reg.startedAt")}</Th><Th>{t("reg.whatHappened")}</Th><Th className="text-end">{t("reg.days")}</Th><Th>{t("reg.declared")}</Th><Th>{t("reg.repaired")}</Th></tr></THead>
        <TBody>
          {(q.data ?? []).map((i) => (
            <tr key={i.id}>
              <Td>{when(i.started_at)}</Td><Td>{i.description}</Td>
              <Td className={`text-end ${i.too_long ? "font-medium text-danger" : ""}`}>{i.days}</Td>
              <Td>{i.declared_at ? when(i.declared_at) : <Button size="sm" variant="secondary" disabled={change.isPending} onClick={() => change.mutate({ id: i.id, field: "declared_at" })}>{t("reg.markDeclared")}</Button>}</Td>
              <Td>{i.ended_at ? when(i.ended_at) : <Button size="sm" variant="secondary" disabled={change.isPending} onClick={() => change.mutate({ id: i.id, field: "ended_at" })}>{t("reg.markRepaired")}</Button>}</Td>
            </tr>
          ))}
          {q.data?.length === 0 && <tr><Td colSpan={5} className="text-text-3">{t("reg.noIncident")}</Td></tr>}
        </TBody>
      </Table>
    </section>
  );
}
