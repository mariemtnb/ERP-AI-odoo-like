import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { ClipboardList, Plus, Printer, Trash2 } from "lucide-react";
import { createRequest, listRequests, requestAction, type PurchaseRequest } from "@/api/activity";
import { partnersApi } from "@/api/partners";
import { saveFile } from "@/api/payAutomation";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PageHead } from "@/components/ui/page-head";
import { ProductPick, SearchPick, type Pick } from "@/components/ui/search-pick";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useIsManager } from "@/features/remarks/RemarkForm";
import { apiError } from "@/lib/apiError";
import { dayLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { useSession } from "@/lib/session";

const TONE: Record<PurchaseRequest["status"], string> = { pending: "amber", approved: "sky", rejected: "red", ordered: "green", cancelled: "neutral" };

export default function PurchaseRequestsPage() {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["purchase-requests"], queryFn: listRequests });
  const [open, setOpen] = useState<PurchaseRequest | "new" | null>(null);
  const list = useListFilter(q.data, {
    q: (r, v) => matchesText(v, r.number, r.reason, r.requester, ...r.lines.map((l) => l.product_name)), status: (r, v) => r.status === v, requester: (r, v) => r.requester === v,
  });
  const add = <Button onClick={() => setOpen("new")}><Plus className="h-4 w-4" /> {t("pr.new")}</Button>;
  return (
    <div>
      <PageHead title={t("nav.purchaseRequests")} sub={t("pr.sub")}>{add}</PageHead>
      {q.isLoading ? <TableSkeleton rows={5} /> : q.error ? <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p> : !q.data?.length ? <EmptyState icon={ClipboardList} title={t("pr.empty")} hint={t("pr.sub")} action={add} /> : (
        <>
          <FilterBar {...list.bar} defs={[{ key: "q", type: "search", label: t("flt.search") }, { key: "status", type: "select", label: t("common.status"), options: Object.keys(TONE).map((v) => ({ value: v, label: t(`pr.status.${v}`) })) },
            { key: "requester", type: "select", label: t("pr.requester"), options: optionsOf(q.data, (r) => r.requester) }]} />
          <Table filter={false}>
            <THead><tr><Th>{t("act.col.number")}</Th><Th>{t("pr.reason")}</Th><Th>{t("pr.items")}</Th><Th>{t("pr.requester")}</Th><Th>{t("pr.needed")}</Th><Th>{t("common.status")}</Th><Th>{t("pr.result")}</Th></tr></THead>
            <TBody>{list.rows.map((r) => (
              <tr key={r.id} className="cursor-pointer" onClick={() => setOpen(r)}>
                <Td className="whitespace-nowrap"><button type="button" className="font-medium hover:underline">{r.number}</button><div className="text-xs text-text-3">{dayLabel(r.created_at.slice(0, 10), lang)}</div></Td>
                <Td>{r.reason}</Td><Td className="max-w-xs text-xs">{r.lines.map((l) => `${Number(l.quantity)} × ${l.product_name}`).join(", ")}</Td><Td>{r.requester}</Td>
                <Td className="whitespace-nowrap">{r.needed_by ? dayLabel(r.needed_by, lang) : "—"}</Td><Td><Badge tone={TONE[r.status]}>{t(`pr.status.${r.status}`)}</Badge></Td><Td>{r.order_number ?? r.rfq_number ?? "—"}</Td>
              </tr>))}</TBody>
          </Table>
        </>
      )}
      <Dialog open={open !== null} onClose={() => setOpen(null)} title={open === "new" || !open ? t("pr.new") : open.number} className="max-w-3xl">
        {open === "new" ? <RequestForm onDone={() => setOpen(null)} /> : open && <RequestView key={open.status} request={open} onChange={setOpen} />}
      </Dialog>
    </div>
  );
}

function RequestForm({ onDone }: { onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [reason, setReason] = useState("");
  const [needed, setNeeded] = useState("");
  const [lines, setLines] = useState<(Pick & { quantity: string; note: string })[]>([]);
  const save = useMutation({
    mutationFn: () => createRequest({ reason, needed_by: needed || null, lines: lines.map((l) => ({ product: l.id, quantity: Number(l.quantity), note: l.note })) }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["purchase-requests"] }); onDone(); },
  });
  const set = (i: number, part: Partial<{ quantity: string; note: string }>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...part } : l)));
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-3">
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="pr-reason">{t("pr.reason")}</Label><Input id="pr-reason" required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></div>
        <div className="space-y-1.5"><Label htmlFor="pr-needed">{t("pr.needed")}</Label><Input id="pr-needed" type="date" min={today()} value={needed} onChange={(e) => setNeeded(e.target.value)} /></div>
      </div>
      {lines.map((l, i) => (
        <div key={l.id} className="grid grid-cols-[1fr_7rem_1fr_auto] items-center gap-2 text-sm"><span>{l.name}<span className="ms-2 text-xs text-text-3">{l.hint}</span></span>
          <Input type="number" required min={0.001} step="0.001" aria-label={`${t("pr.qty")} ${l.name}`} value={l.quantity} onChange={(e) => set(i, { quantity: e.target.value })} />
          <Input maxLength={160} aria-label={`${t("pr.note")} ${l.name}`} placeholder={t("pr.note")} value={l.note} onChange={(e) => set(i, { note: e.target.value })} />
          <Button type="button" size="icon" variant="ghost" aria-label={t("rmk.delete")} onClick={() => setLines(lines.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button></div>
      ))}
      <div className="space-y-1.5"><Label htmlFor="pr-item">{t("pr.addItem")}</Label><ProductPick key={lines.length} id="pr-item" value={null} not={lines.map((l) => l.id)} onChange={(p) => p && setLines([...lines, { ...p, quantity: "1", note: "" }])} /></div>
      {save.error && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("common.requestFailed"))}</p>}
      <div className="flex justify-end"><Button type="submit" loading={save.isPending} disabled={!lines.length}>{t("pr.send")}</Button></div>
    </form>
  );
}

function RequestView({ request: r, onChange }: { request: PurchaseRequest; onChange: (r: PurchaseRequest) => void }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const manager = useIsManager();
  const session = useSession();
  const [why, setWhy] = useState<string | null>(null);
  const [supplier, setSupplier] = useState<Pick | null>(null);
  const [fileError, setFileError] = useState("");
  const act = useMutation({
    mutationFn: ({ a, body }: { a: "decide" | "order" | "rfq" | "cancel"; body?: Record<string, unknown> }) => requestAction(r.id, a, body),
    onSuccess: (x) => { for (const k of ["purchase-requests", "purchases", "rfqs"]) qc.invalidateQueries({ queryKey: [k] }); onChange(x); },
  });
  return (
    <div className="space-y-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2"><span className="flex items-center gap-2"><Badge tone={TONE[r.status]}>{t(`pr.status.${r.status}`)}</Badge>{r.reason}</span>
        <span className="flex items-center gap-2"><PrintLangSelect /><Button size="sm" variant="outline" onClick={() => saveFile(`/purchase-requests/${r.id}/pdf`, `${r.number}.pdf`).then(() => setFileError("")).catch((e) => setFileError(e.message || t("common.requestFailed")))}><Printer className="h-4 w-4" /> {t("act.pdf")}</Button></span></div>
      <p className="text-text-2">{t("pr.requester")} : {r.requester}{r.needed_by && ` · ${t("pr.needed")} ${dayLabel(r.needed_by, lang)}`}{r.decision_note && ` · ${r.decider} : ${r.decision_note}`}{(r.order_number || r.rfq_number) && ` · ${t("pr.result")} : ${r.order_number ?? r.rfq_number}`}</p>
      <Table filter={false}><THead><tr><Th>{t("field.product")}</Th><Th className="text-end">{t("pr.qty")}</Th><Th className="text-end">{t("pr.stock")}</Th><Th>{t("pr.note")}</Th></tr></THead>
        <TBody>{r.lines.map((l) => <tr key={l.product}><Td>{l.product_name} <span className="text-xs text-text-3">{l.sku}</span></Td><Td className="text-end">{Number(l.quantity)}</Td><Td className="text-end">{Number(l.in_stock)}</Td><Td>{l.note || "—"}</Td></tr>)}</TBody></Table>
      {(act.error || fileError) && <p role="alert" className="text-danger">{fileError || apiError(act.error, t("docs.actionFailed"))}</p>}
      {manager && r.status === "approved" && (
        <div className="grid items-end gap-3 rounded-lg bg-surface-2 p-4 sm:grid-cols-[1fr_auto_auto]">
          <div className="space-y-1.5"><Label htmlFor="pr-supplier">{t("pr.supplier")}</Label><SearchPick id="pr-supplier" cacheKey={["suppliers"]} value={supplier} onChange={setSupplier}
            load={async (search) => (await partnersApi("suppliers").list({ search, is_active: true, page_size: 20 })).results.map((s) => ({ id: s.id, name: s.name }))} /></div>
          <Button disabled={!supplier || act.isPending} onClick={() => act.mutate({ a: "order", body: { supplier: supplier!.id } })}>{t("pr.order")}</Button>
          {session.module("rfq") && session.feature("rfq") && <Button variant="outline" disabled={act.isPending} onClick={() => act.mutate({ a: "rfq" })}>{t("pr.rfq")}</Button>}
        </div>
      )}
      {why !== null && <div className="space-y-1.5"><Label htmlFor="pr-why">{t("pr.why")}</Label><Input id="pr-why" autoFocus maxLength={255} value={why} onChange={(e) => setWhy(e.target.value)} /></div>}
      <div className="flex flex-wrap justify-end gap-2">
        {(manager || r.mine) && (r.status === "pending" || r.status === "approved") && <Button size="sm" variant="ghost" disabled={act.isPending} onClick={() => act.mutate({ a: "cancel" })}>{t("pr.cancel")}</Button>}
        {manager && r.status === "pending" && <>
          <Button size="sm" variant="destructive" disabled={act.isPending || (why !== null && !why.trim())} onClick={() => (why === null ? setWhy("") : act.mutate({ a: "decide", body: { approve: false, note: why } }))}>{t("pr.reject")}</Button>
          <Button size="sm" disabled={act.isPending} onClick={() => act.mutate({ a: "decide", body: { approve: true } })}>{t("pr.approve")}</Button></>}
      </div>
    </div>
  );
}
