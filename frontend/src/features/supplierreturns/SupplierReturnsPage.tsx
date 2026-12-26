import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Printer, Undo2 } from "lucide-react";
import { createSupplierReturn, listSupplierReturns, returnableOrders, setCreditRef, type SupplierReturn } from "@/api/activity";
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
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { amount, formatTnd } from "@/lib/tnLabels";

const outcome = (r: SupplierReturn) => (r.replacement ? "sr.replacement" : r.bill_number ? "sr.credit" : "sr.corrected");

export default function SupplierReturnsPage() {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["supplier-returns"], queryFn: listSupplierReturns });
  const [open, setOpen] = useState<SupplierReturn | "new" | null>(null);
  const list = useListFilter(q.data, {
    q: (r, v) => matchesText(v, r.number, r.supplier_name, r.order_number, r.reason, ...r.lines.map((l) => l.product_name)), supplier: (r, v) => r.supplier_name === v,
    from: (r, v) => r.return_date >= v, to: (r, v) => r.return_date <= v,
  });
  const add = <Button onClick={() => setOpen("new")}><Plus className="h-4 w-4" /> {t("sr.new")}</Button>;
  return (
    <div>
      <PageHead title={t("nav.supplierReturns")} sub={t("sr.sub")}>{add}</PageHead>
      {q.isLoading ? <TableSkeleton rows={5} /> : q.error ? <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p> : !q.data?.length ? <EmptyState icon={Undo2} title={t("sr.empty")} hint={t("sr.sub")} action={add} /> : (
        <>
          <FilterBar {...list.bar} defs={[{ key: "q", type: "search", label: t("flt.search") }, { key: "supplier", type: "select", label: t("pr.supplier"), options: optionsOf(q.data, (r) => r.supplier_name) },
            { key: "from", type: "date", label: t("flt.from") }, { key: "to", type: "date", label: t("flt.to") }]} />
          <Table filter={false}>
            <THead><tr><Th>{t("act.col.number")}</Th><Th>{t("sr.date")}</Th><Th>{t("pr.supplier")}</Th><Th>{t("sr.order")}</Th><Th>{t("sr.reason")}</Th><Th>{t("sr.what")}</Th><Th className="text-end">{t("sr.total")}</Th></tr></THead>
            <TBody>{list.rows.map((r) => (
              <tr key={r.id} className="cursor-pointer" onClick={() => setOpen(r)}>
                <Td><button type="button" className="font-medium hover:underline">{r.number}</button></Td><Td className="whitespace-nowrap">{dayLabel(r.return_date, lang)}</Td><Td>{r.supplier_name}</Td><Td>{r.order_number}</Td><Td>{r.reason}</Td>
                <Td><Badge tone="sky">{t(outcome(r))}</Badge></Td><Td className="whitespace-nowrap text-end tnum">{amount(r.total_amount)}</Td>
              </tr>))}</TBody>
          </Table>
        </>
      )}
      <Dialog open={open !== null} onClose={() => setOpen(null)} title={open === "new" || !open ? t("sr.new") : open.number} className="max-w-3xl">
        {open === "new" ? <ReturnForm onDone={setOpen} /> : open && <ReturnView key={open.id} back={open} />}
      </Dialog>
    </div>
  );
}

function ReturnForm({ onDone }: { onDone: (r: SupplierReturn) => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const orders = useQuery({ queryKey: ["returnable-orders"], queryFn: returnableOrders });
  const [f, setF] = useState({ order: "", date: today(), reason: "", credit_ref: "", replacement: false });
  const [qty, setQty] = useState<Record<number, string>>({});
  const order = orders.data?.find((o) => o.id === Number(f.order));
  const total = (order?.lines ?? []).reduce((s, l) => s + (Number(qty[l.id]) || 0) * Number(l.unit_price), 0);
  const save = useMutation({
    mutationFn: () => createSupplierReturn({ purchase_order: order!.id, return_date: f.date, reason: f.reason, credit_ref: f.credit_ref, replacement: f.replacement && !order!.bill, lines: order!.lines.filter((l) => Number(qty[l.id]) > 0).map((l) => ({ line: l.id, quantity: Number(qty[l.id]) })) }),
    onSuccess: (r) => { for (const k of ["supplier-returns", "returnable-orders", "purchases", "products", "vendor-bills"]) qc.invalidateQueries({ queryKey: [k] }); onDone(r); },
  });
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="sr-order">{t("sr.order")}</Label><Select id="sr-order" required value={f.order} onChange={(e) => { setF({ ...f, order: e.target.value }); setQty({}); }}><option value="">{t("sr.choose")}</option>{(orders.data ?? []).map((o) => <option key={o.id} value={o.id}>{o.number} — {o.supplier_name}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="sr-date">{t("sr.date")}</Label><Input id="sr-date" type="date" required max={today()} value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></div>
      </div>
      {order && <>
        <p className="text-sm text-text-2">{order.bill ? t("sr.billed").replace("{b}", order.bill) : t("sr.notBilled")}</p>
        <Table filter={false}><THead><tr><Th>{t("field.product")}</Th><Th className="text-end">{t("sr.max")}</Th><Th className="text-end">{t("docs.unitPrice")}</Th><Th className="text-end">{t("sr.back")}</Th></tr></THead>
          <TBody>{order.lines.map((l) => <tr key={l.id}><Td>{l.product_name} <span className="text-xs text-text-3">{l.product_sku}</span></Td><Td className="text-end">{l.returnable}</Td><Td className="text-end tnum">{amount(l.unit_price)}</Td>
            <Td className="text-end"><Input className="ms-auto w-28" type="number" min={0} max={l.returnable} step="0.001" aria-label={`${t("sr.back")} ${l.product_name}`} value={qty[l.id] ?? ""} onChange={(e) => setQty({ ...qty, [l.id]: e.target.value })} /></Td></tr>)}</TBody></Table>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="sr-reason">{t("sr.reason")}</Label><Input id="sr-reason" required maxLength={255} value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} /></div>
          <div className="space-y-1.5"><Label htmlFor="sr-ref">{t("sr.creditRef")}</Label><Input id="sr-ref" maxLength={80} value={f.credit_ref} onChange={(e) => setF({ ...f, credit_ref: e.target.value })} /></div>
        </div>
        {!order.bill && <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.replacement} onChange={(e) => setF({ ...f, replacement: e.target.checked })} /> {t("sr.replace")}</label>}
        <p className="text-end text-sm font-semibold">{t("sr.total")} : {formatTnd(total)}</p>
      </>}
      {save.error && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("common.requestFailed"))}</p>}
      <div className="flex justify-end"><Button type="submit" loading={save.isPending} disabled={!order || total <= 0}>{t("sr.save")}</Button></div>
    </form>
  );
}

function ReturnView({ back: r }: { back: SupplierReturn }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [ref, setRef] = useState(r.credit_ref);
  const [error, setError] = useState("");
  const save = useMutation({ mutationFn: () => setCreditRef(r.id, ref), onSuccess: () => qc.invalidateQueries({ queryKey: ["supplier-returns"] }), onError: (e) => setError(apiError(e, t("common.requestFailed"))) });
  return (
    <div className="space-y-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2"><span>{r.supplier_name} · {r.order_number}{r.bill_number && ` · ${r.bill_number}`} · {dayLabel(r.return_date, lang)}</span>
        <span className="flex items-center gap-2"><PrintLangSelect /><Button size="sm" onClick={() => saveFile(`/supplier-returns/${r.id}/pdf`, `${r.number}.pdf`).then(() => setError("")).catch((e) => setError(e.message || t("common.requestFailed")))}><Printer className="h-4 w-4" /> {t("act.pdf")}</Button></span></div>
      <p>{t("sr.reason")} : {r.reason} <Badge tone="sky" className="ms-2">{t(outcome(r))}</Badge></p>
      <Table filter={false}><THead><tr><Th>{t("field.product")}</Th><Th className="text-end">{t("pr.qty")}</Th><Th className="text-end">{t("docs.unitPrice")}</Th><Th className="text-end">{t("sr.total")}</Th></tr></THead>
        <TBody>{r.lines.map((l, i) => <tr key={i}><Td>{l.product_name}</Td><Td className="text-end">{Number(l.quantity)}</Td><Td className="text-end tnum">{amount(l.unit_price)}</Td><Td className="text-end tnum">{amount(l.subtotal)}</Td></tr>)}</TBody></Table>
      <p className="text-end font-semibold">{t("sr.total")} : {formatTnd(r.total_amount)}</p>
      <div className="flex items-end gap-2"><div className="flex-1 space-y-1.5"><Label htmlFor="sv-ref">{t("sr.creditRef")}</Label><Input id="sv-ref" maxLength={80} value={ref} onChange={(e) => setRef(e.target.value)} /></div><Button variant="outline" loading={save.isPending} disabled={save.isSuccess && save.data?.credit_ref === ref} onClick={() => save.mutate()}>{t("mfg.save")}</Button></div>
      {error && <p role="alert" className="text-danger">{error}</p>}
    </div>
  );
}
