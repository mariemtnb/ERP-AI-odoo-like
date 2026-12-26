import { today } from "@/lib/dates";
import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, CheckCircle2, Plus, ReceiptText, Trash2 } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { api } from "@/api/client";
import * as vb from "@/api/vendorBills";
import { partnersApi } from "@/api/partners";
import { documentsApi } from "@/api/documents";
import { listProducts } from "@/api/catalog";
import { PayBillDialog } from "@/features/withholding/PaymentWithWithholdingDialog";
import { PayForeignBillDialog } from "@/features/imports/PayForeignBillDialog";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { formatTnd, amount } from "@/lib/tnLabels";

const STATUS_TONE: Record<string, string> = { matched: "green", approved: "sky", exception: "amber", paid: "neutral" };

export default function VendorBillsPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const billsQ = useQuery({ queryKey: ["vendor-bills"], queryFn: () => vb.listVendorBills() });
  const [createOpen, setCreateOpen] = useState(false);
  const [viewId, setViewId] = useState<number | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["vendor-bills"] });

  if (billsQ.isLoading) return <TableSkeleton rows={4} />;
  const bills = billsQ.data?.results ?? [];

  return (
    <div>
      <PageHead title={t("nav.vendorBills")} sub={t("vb.sub")}>
        <Button onClick={() => setCreateOpen(true)}><Plus className="h-4 w-4" /> {t("vb.new")}</Button>
      </PageHead>

      {bills.length === 0 ? (
        <EmptyState icon={ReceiptText} title={t("vb.empty")} hint={t("vb.emptyHint")} />
      ) : (
        <Table>
          <THead>
            <tr><Th>{t("vb.bill")}</Th><Th>{t("vb.supplier")}</Th><Th>{t("vb.order")}</Th><Th className="text-right">{t("common.total")}</Th><Th>{t("vb.check")}</Th></tr>
          </THead>
          <TBody>
            {bills.map((b) => (
              <tr key={b.id} className="cursor-pointer" onClick={() => setViewId(b.id)}>
                <Td>
                  <span className="font-medium text-accent">{b.number}</span>
                  {b.supplier_ref && <span className="ml-2 text-xs text-text-3">{b.supplier_ref}</span>}
                </Td>
                <Td>{b.supplier_name}</Td>
                <Td>{b.purchase_order_number ?? "—"}</Td>
                <Td className="text-right">
                  {b.currency_code && <span className="me-2 text-xs text-text-3">{b.foreign_total} {b.currency_code}</span>}
                  {formatTnd(b.total_amount)}
                </Td>
                <Td><Badge tone={STATUS_TONE[b.status] ?? "neutral"}>{t(`vb.st.${b.status}`)}</Badge></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      {createOpen && <CreateDialog onClose={() => setCreateOpen(false)} onSaved={() => { setCreateOpen(false); refresh(); }} />}
      {viewId !== null && <DetailDialog id={viewId} onClose={() => setViewId(null)} onChanged={refresh} />}
    </div>
  );
}

function DetailDialog({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["vendor-bill", id], queryFn: () => vb.getVendorBill(id) });
  const approve = useMutation({
    mutationFn: () => vb.approveVendorBill(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["vendor-bill", id] }); onChanged(); },
  });
  const b = q.data;
  const { t } = useI18n();
  const [paying, setPaying] = useState(false);

  return (
    <Dialog open onClose={onClose} title={b ? `${b.number}` : t("vb.bill")} className="max-w-3xl">
      {!b ? <TableSkeleton rows={3} /> : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-3 text-sm">
            <Badge tone={STATUS_TONE[b.status] ?? "neutral"}>{t(`vb.st.${b.status}`)}</Badge>
            <span className="text-text-2">{b.supplier_name}</span>
            {b.purchase_order_number && <span className="text-text-3">· {t("vb.order")} {b.purchase_order_number}</span>}
            <span className="ml-auto font-semibold">{t("common.total")} {formatTnd(b.total_amount)}</span>
            {Number(b.credited_amount) > 0 && <span className="w-full text-end text-text-2">{t("vb.credited")} −{formatTnd(b.credited_amount!)} · <strong>{t("vb.toPay")} {formatTnd(b.to_pay!)}</strong></span>}
          </div>

          <Table>
            <THead>
              <tr>
                <Th>{t("products.product")}</Th>
                <Th className="text-right">{t("vb.billed")}</Th><Th className="text-right">{t("vb.ordered")}</Th><Th className="text-right">{t("vb.received")}</Th>
                <Th className="text-right">{t("vb.billPrice")}</Th><Th className="text-right">{t("vb.poPrice")}</Th><Th>{t("vb.check")}</Th>
              </tr>
            </THead>
            <TBody>
              {(b.match ?? []).map((m, i) => (
                <tr key={i}>
                  <Td>{m.product_name}</Td>
                  <Td className="text-right">{m.billed_qty}</Td>
                  <Td className="text-right">{m.ordered_qty}</Td>
                  <Td className="text-right">{m.received_qty}</Td>
                  <Td className="text-right">{amount(m.billed_price)}</Td>
                  <Td className="text-right">{m.ordered_price != null ? amount(m.ordered_price) : "—"}</Td>
                  <Td>
                    {m.flags.length === 0 ? (
                      <span className="inline-flex items-center gap-1 text-emerald-500"><CheckCircle2 className="h-4 w-4" /> {t("vb.st.matched")}</span>
                    ) : (
                      <span className="inline-flex flex-col gap-0.5">
                        {m.flags.map((f) => (
                          <span key={f} className="inline-flex items-center gap-1 text-amber-500 text-xs">
                            <AlertTriangle className="h-3.5 w-3.5" /> {t(`vb.flag.${f}`)}
                          </span>
                        ))}
                      </span>
                    )}
                  </Td>
                </tr>
              ))}
            </TBody>
          </Table>

          {b.status === "exception" && (
            <div className="flex items-center justify-between rounded-md bg-amber-500/10 p-3">
              <span className="text-sm text-text-2">{t("vb.mismatch")}</span>
              <Button size="sm" onClick={() => approve.mutate()} disabled={approve.isPending}>
                {approve.isPending ? t("common.saving") : t("vb.approve")}
              </Button>
            </div>
          )}
          {b.status === "approved" && b.approved_by_email && (
            <p className="text-sm text-text-3">{t("vb.approvedBy").replace("{who}", b.approved_by_email)}</p>
          )}
          {(b.status === "matched" || b.status === "approved") && (
            <div className="flex justify-end">
              <Button onClick={() => setPaying(true)}>{t("wh.payBill")}</Button>
            </div>
          )}
          {paying && b.currency_code && (
            <PayForeignBillDialog
              bill={b}
              onClose={() => setPaying(false)}
              onPaid={() => { qc.invalidateQueries({ queryKey: ["vendor-bill", id] }); onChanged(); }}
            />
          )}
          {paying && !b.currency_code && (
            <PayBillDialog
              bill={b}
              onClose={() => setPaying(false)}
              onPaid={() => { qc.invalidateQueries({ queryKey: ["vendor-bill", id] }); onChanged(); }}
            />
          )}
        </div>
      )}
    </Dialog>
  );
}

type LineForm = { product: string; quantity: string; unit_price: string };

function CreateDialog({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const { t } = useI18n();
  const suppliers = useQuery({ queryKey: ["suppliers", "active"], queryFn: () => partnersApi("suppliers").list({ is_active: true, page_size: 200 }) });
  const purchases = useQuery({ queryKey: ["purchases", "all"], queryFn: () => documentsApi("purchases").list({ page_size: 200 }) });
  const products = useQuery({ queryKey: ["products", "all"], queryFn: () => listProducts({ page_size: 200 }) });

  const [supplier, setSupplier] = useState("");
  const [po, setPo] = useState("");
  const [ref, setRef] = useState("");
  const [date, setDate] = useState(today());
  const [lines, setLines] = useState<LineForm[]>([{ product: "", quantity: "", unit_price: "" }]);
  const [error, setError] = useState("");

  const save = useMutation({
    mutationFn: () => vb.createVendorBill({
      supplier: Number(supplier),
      purchase_order: po ? Number(po) : null,
      bill_date: date,
      supplier_ref: ref,
      lines: lines.filter((l) => l.product && l.quantity).map((l) => ({
        product: Number(l.product), quantity: Number(l.quantity), unit_price: Number(l.unit_price || 0),
      })),
    }),
    onSuccess: onSaved,
    onError: (e) => setError(apiError(e, t("vb.saveFailed"))),
  });

  // Prefill the lines from a chosen purchase order.
  async function pickPo(id: string) {
    setPo(id);
    if (!id) return;
    const { data } = await api.get<any>(`/purchases/${id}/`);
    if (data?.supplier) setSupplier(String(data.supplier));
    setLines((data.lines ?? []).map((l: any) => ({ product: String(l.product), quantity: String(l.quantity), unit_price: String(l.unit_price) })));
  }

  const supplierPos = (purchases.data?.results ?? []).filter((p: any) => !supplier || String(p.supplier) === supplier);

  return (
    <Dialog open onClose={onClose} title={t("vb.new")} className="max-w-2xl">
      <form onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }} className="space-y-4">
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5"><Label>{t("vb.supplier")}</Label>
            <Select value={supplier} onChange={(e) => setSupplier(e.target.value)} required>
              <option value="">{t("docs.select")}</option>
              {(suppliers.data?.results ?? []).map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label>{t("vb.purchaseOrder")}</Label>
            <Select value={po} onChange={(e) => pickPo(e.target.value)}>
              <option value="">{t("vb.noOrder")}</option>
              {supplierPos.map((p: any) => <option key={p.id} value={p.id}>{p.number} ({t(`status.${p.status}`)})</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label>{t("vb.supplierRef")}</Label>
            <Input value={ref} onChange={(e) => setRef(e.target.value)} /></div>
          <div className="space-y-1.5"><Label>{t("vb.date")}</Label>
            <Input type="date" value={date} onChange={(e) => setDate(e.target.value)} required /></div>
        </div>

        <div className="space-y-2">
          <Label>{t("docs.lines")}</Label>
          {lines.map((l, i) => (
            <div key={i} className="grid grid-cols-[1fr_90px_110px_auto] gap-2">
              <Select value={l.product} onChange={(e) => setLines((ls) => ls.map((x, j) => j === i ? { ...x, product: e.target.value } : x))} required>
                <option value="">{t("docs.productPlaceholder")}</option>
                {(products.data?.results ?? []).map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </Select>
              <Input type="number" step="0.001" min="0" placeholder={t("docs.qty")} value={l.quantity}
                onChange={(e) => setLines((ls) => ls.map((x, j) => j === i ? { ...x, quantity: e.target.value } : x))} required />
              <Input type="number" step="0.001" min="0" placeholder={t("docs.price")} value={l.unit_price}
                onChange={(e) => setLines((ls) => ls.map((x, j) => j === i ? { ...x, unit_price: e.target.value } : x))} />
              <Button type="button" size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}><Trash2 className="h-3.5 w-3.5" /></Button>
            </div>
          ))}
          <Button type="button" size="sm" variant="outline" onClick={() => setLines((ls) => [...ls, { product: "", quantity: "", unit_price: "" }])}>
            <Plus className="h-3.5 w-3.5" /> {t("docs.addLine")}
          </Button>
        </div>

        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" className="w-full" disabled={!supplier || save.isPending}>
          {save.isPending ? t("common.saving") : t("vb.save")}
        </Button>
      </form>
    </Dialog>
  );
}
