import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { bookScan, deleteScan, getScan, readScanAgain, scanFile, scanLinks, scanOptions, undoScan, type Scan, type ScanData } from "@/api/scans";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const KINDS = ["invoice", "utility_bill", "receipt", "till_ticket", "tax_receipt", "bank_document", "credit_note", "quote", "delivery_note", "other"];
const METHODS = ["cash", "card", "bank_transfer", "cheque"];
const EMPTY: ScanData = {
  kind: "invoice", category: null, issuer_name: "", issuer_tax_id: null, supplier_id: null, number: "", date: null, booking_date: null, due_date: null, total: null,
  vat_lines: [], stamp: 0, vat_deductible: true, paid: false, payment_method: null, bank_account_id: null, settles_bill_id: null, purchase_order_id: null, summary: "",
};

/** The server's explanation: a sentence, or the first field error. */
export function scanError(e: any, fallback: string): string {
  const d = e?.response?.data;
  const first = d?.errors ?? d;
  return d?.detail ?? (first && typeof first === "object" ? (Object.values(first).flat().find((x) => typeof x === "string") as string) : undefined) ?? fallback;
}

/** One paper: its image beside what the ERP understood; correct it and book it, or undo it. */
export function ScanDialog({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["scan", id], queryFn: () => getScan(id), refetchInterval: (x) => (x.state.data?.status === "reading" ? 4000 : false) });
  const [error, setError] = useState("");
  const done = (s: Scan) => { setError(""); qc.setQueryData(["scan", id], s); onChanged(); qc.invalidateQueries({ queryKey: ["vendor-bills"] }); };
  const fail = (e: unknown) => setError(scanError(e, t("common.requestFailed")));
  const undo = useMutation({ mutationFn: () => undoScan(id), onSuccess: done, onError: fail });
  const again = useMutation({ mutationFn: () => readScanAgain(id), onSuccess: done, onError: fail });
  const remove = useMutation({ mutationFn: () => deleteScan(id), onSuccess: () => { onChanged(); onClose(); }, onError: fail });
  const s = q.data;

  return (
    <Dialog open onClose={onClose} title={s?.supplier_name ?? s?.filename ?? t("sc.paper")} className="max-w-6xl">
      {q.isError ? <p className="text-danger">{t("common.requestFailed")}</p> : !s ? <TableSkeleton rows={5} /> : (
        <div className="grid gap-6 lg:grid-cols-2">
          <Paper scan={s} />
          <div className="space-y-4 text-sm">
            {s.status === "reading" && <p className="text-text-2">{t("sc.reading")}</p>}
            {s.issues.length > 0 && (
              <ul className="space-y-1 rounded-lg border border-[color:var(--border)] p-3">
                {s.issues.map((i) => <li key={i}>• {t(`sc.issue.${i}`)}</li>)}
              </ul>
            )}
            {s.note && <p className="text-text-3">{s.note}</p>}
            {s.status === "posted" && <Booked scan={s} />}
            {s.status === "review" && <Form key={s.issues.join()} scan={s} onBooked={done} onError={fail} />}
            {error && <p role="alert" className="text-danger">{error}</p>}
            <div className="flex flex-wrap gap-3 border-t border-[color:var(--border)] pt-3">
              {s.status === "posted" && <Button variant="outline" loading={undo.isPending} disabled={undo.isPending} onClick={() => window.confirm(t("sc.undoConfirm")) && undo.mutate()}>{t("sc.undo")}</Button>}
              {s.status === "review" && <Button variant="outline" loading={again.isPending} disabled={again.isPending} onClick={() => again.mutate()}>{t("sc.again")}</Button>}
              {s.status === "review" && <Button variant="ghost" loading={remove.isPending} disabled={remove.isPending} onClick={() => window.confirm(t("sc.deleteConfirm")) && remove.mutate()}><Trash2 className="h-4 w-4" /> {t("common.delete")}</Button>}
            </div>
          </div>
        </div>
      )}
    </Dialog>
  );
}

function Paper({ scan }: { scan: Scan }) {
  const { t } = useI18n();
  const file = useQuery({ queryKey: ["scan-file", scan.id], queryFn: () => scanFile(scan.id), staleTime: Infinity });
  const [url, setUrl] = useState("");
  useEffect(() => {
    if (!file.data) return;
    const u = URL.createObjectURL(file.data);
    setUrl(u);
    return () => URL.revokeObjectURL(u);
  }, [file.data]);
  if (file.isError) return <p className="text-text-3">{t("sc.noFile")}</p>;
  if (!url) return <TableSkeleton rows={6} />;
  return (
    <div className="space-y-2">
      {scan.mime === "application/pdf"
        ? <iframe src={url} title={scan.filename} className="h-[65vh] w-full rounded-lg bg-white" />
        : <img src={url} alt={scan.filename} className="max-h-[65vh] w-full rounded-lg bg-white object-contain" />}
      <a href={url} target="_blank" rel="noreferrer" className="text-xs text-accent">{t("sc.openFile")}</a>
    </div>
  );
}

function Booked({ scan }: { scan: Scan }) {
  const { t } = useI18n();
  return (
    <div className="space-y-3">
      <p>{t(scan.auto_posted ? "sc.byErp" : "sc.byHand")} — {[scan.vendor_bill_number, scan.payment_number].filter(Boolean).join(" · ")} — {t(scan.vendor_bill_status === "paid" ? "sc.paid" : "sc.toPay")}</p>
      {scan.entries?.length === 0 && <p className="text-text-3">{t("sc.noEntry")}</p>}
      {scan.entries?.map((e) => (
        <table key={e.number} className="w-full">
          <caption className="pb-1 text-start text-xs text-text-3">{e.number}</caption>
          <tbody>
            {e.lines.map((l, i) => (
              <tr key={i} className="border-t border-[color:var(--border)]">
                <td className="py-1 pe-2 font-medium">{l.account}</td><td className="py-1">{l.name}</td>
                <td className="py-1 text-end">{Number(l.debit) ? Number(l.debit).toFixed(3) : ""}</td><td className="py-1 ps-3 text-end">{Number(l.credit) ? Number(l.credit).toFixed(3) : ""}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ))}
    </div>
  );
}

function Form({ scan, onBooked, onError }: { scan: Scan; onBooked: (s: Scan) => void; onError: (e: unknown) => void }) {
  const { t } = useI18n();
  const [f, setF] = useState<ScanData>({ ...EMPTY, ...(scan.data ?? {}) });
  const [twice, setTwice] = useState(false);
  const patch = (p: Partial<ScanData>) => setF((x) => ({ ...x, ...p }));
  const text = (k: keyof ScanData) => (e: { target: { value: string } }) => patch({ [k]: e.target.value || null } as Partial<ScanData>);
  const options = useQuery({ queryKey: ["scan-options"], queryFn: scanOptions });
  const links = useQuery({ queryKey: ["scan-links", f.supplier_id], queryFn: () => scanLinks(f.supplier_id!), enabled: !!f.supplier_id });
  const linked = !!f.settles_bill_id || !!f.purchase_order_id; // the expense is already in the books
  const book = useMutation({ mutationFn: () => bookScan(scan.id, { ...f, stamp: f.stamp || 0, booking_date: f.booking_date ?? f.date, allow_duplicate: twice }), onSuccess: onBooked, onError });
  const vat = (i: number, k: "rate" | "base" | "vat") => (e: { target: { value: string } }) => {
    const row = { ...f.vat_lines[i], [k]: e.target.value };
    if (k !== "vat") row.vat = ((Number(row.base) * Number(row.rate)) / 100).toFixed(3);
    patch({ vat_lines: f.vat_lines.map((r, j) => (j === i ? row : r)) });
  };
  const sum = f.vat_lines.reduce((a, r) => a + Number(r.base || 0) + Number(r.vat || 0), 0);
  const ready = !!f.date && Number(f.total) > 0 && (!!f.supplier_id || !!f.issuer_name?.trim()) && (linked || !!f.category) && (!f.paid || !!f.payment_method);
  const field = "space-y-1";

  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (ready && !book.isPending) book.mutate(); }}>
      <div className="grid gap-3 sm:grid-cols-2">
        <div className={field}><Label htmlFor="sc-kind">{t("sc.kind")}</Label>
          <Select id="sc-kind" value={f.kind} onChange={text("kind")}>{KINDS.map((k) => <option key={k} value={k}>{t(`sc.kind.${k}`)}</option>)}</Select></div>
        <div className={field}><Label htmlFor="sc-cat">{t("sc.for")}</Label>
          <Select id="sc-cat" value={f.category ?? ""} disabled={linked} onChange={(e) => {
            const c = options.data?.categories.find((x) => x.key === e.target.value);
            patch({ category: e.target.value || null, ...(c ? { vat_deductible: c.vat_deductible } : {}) });
          }}>
            <option value="">{t("sc.pick")}</option>
            {options.data?.categories.map((c) => <option key={c.key} value={c.key}>{t(`sc.cat.${c.key}`)}{c.account ? ` (${c.account})` : ""}</option>)}
          </Select></div>
        <div className={field}><Label htmlFor="sc-sup">{t("sc.issuer")}</Label>
          <Select id="sc-sup" value={f.supplier_id ?? ""} onChange={(e) => patch({ supplier_id: Number(e.target.value) || null, settles_bill_id: null, purchase_order_id: null })}>
            <option value="">{t("sc.newSupplier")}</option>
            {options.data?.suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </Select></div>
        {!f.supplier_id && <div className={field}><Label htmlFor="sc-name">{t("sc.newName")}</Label><Input id="sc-name" value={f.issuer_name ?? ""} maxLength={150} onChange={text("issuer_name")} /></div>}
        <div className={field}><Label htmlFor="sc-no">{t("sc.number")}</Label><Input id="sc-no" value={f.number ?? ""} maxLength={120} onChange={text("number")} /></div>
        <div className={field}><Label htmlFor="sc-date">{t("sc.date")}</Label>
          <Input id="sc-date" type="date" value={f.date ?? ""} onChange={(e) => patch({ date: e.target.value || null, ...(!f.booking_date || f.booking_date === f.date ? { booking_date: e.target.value || null } : {}) })} /></div>
        <div className={field}><Label htmlFor="sc-bdate">{t("sc.bookingDate")}</Label><Input id="sc-bdate" type="date" value={f.booking_date ?? ""} onChange={text("booking_date")} /></div>
        <div className={field}><Label htmlFor="sc-total">{t("sc.total")}</Label><Input id="sc-total" type="number" min="0" step="0.001" value={f.total ?? ""} onChange={text("total")} /></div>
        <div className={field}><Label htmlFor="sc-stamp">{t("sc.stamp")}</Label><Input id="sc-stamp" type="number" min="0" step="0.001" value={f.stamp ?? ""} onChange={text("stamp")} /></div>
      </div>

      {!linked && (
        <fieldset className="space-y-2">
          <legend className="mb-1 text-text-2">{t("sc.vat")}</legend>
          {f.vat_lines.map((r, i) => (
            <div key={i} className="grid grid-cols-[1fr_1.5fr_1.5fr_auto] items-center gap-2">
              <Select aria-label={t("sc.rate")} value={String(Number(r.rate))} onChange={vat(i, "rate")}>{["7", "13", "19"].map((x) => <option key={x} value={x}>{x} %</option>)}</Select>
              <Input aria-label={t("sc.base")} placeholder={t("sc.base")} type="number" min="0" step="0.001" value={r.base} onChange={vat(i, "base")} />
              <Input aria-label={t("sc.vatAmount")} placeholder={t("sc.vatAmount")} type="number" min="0" step="0.001" value={r.vat} onChange={vat(i, "vat")} />
              <Button type="button" size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => patch({ vat_lines: f.vat_lines.filter((_, j) => j !== i) })}><Trash2 className="h-4 w-4" /></Button>
            </div>
          ))}
          <div className="flex flex-wrap items-center gap-4">
            <Button type="button" size="sm" variant="outline" onClick={() => patch({ vat_lines: [...f.vat_lines, { rate: 19, base: "", vat: "" }] })}><Plus className="h-4 w-4" /> {t("sc.addVat")}</Button>
            <label className="flex items-center gap-2"><input type="checkbox" checked={f.vat_deductible} onChange={(e) => patch({ vat_deductible: e.target.checked })} /> {t("sc.deductible")}</label>
          </div>
          {f.vat_lines.length > 0 && <p className="text-xs text-text-3">{t("sc.rest")} {formatTnd(Number(f.total ?? 0) - sum)}</p>}
        </fieldset>
      )}

      <div className="grid gap-3 sm:grid-cols-2">
        <label className="flex items-center gap-2 sm:col-span-2"><input type="checkbox" checked={f.paid} onChange={(e) => patch({ paid: e.target.checked, ...(e.target.checked ? {} : { settles_bill_id: null }) })} /> {t("sc.isPaid")}</label>
        {f.paid && <div className={field}><Label htmlFor="sc-method">{t("sc.method")}</Label>
          <Select id="sc-method" value={f.payment_method ?? ""} onChange={text("payment_method")}><option value="">{t("sc.pick")}</option>{METHODS.map((m) => <option key={m} value={m}>{t(`sc.method.${m}`)}</option>)}</Select></div>}
        {f.paid && (f.payment_method === "card" || f.payment_method === "bank_transfer") && <div className={field}><Label htmlFor="sc-bank">{t("sc.bank")}</Label>
          <Select id="sc-bank" value={f.bank_account_id ?? ""} onChange={(e) => patch({ bank_account_id: Number(e.target.value) || null })}>
            <option value="">{t("sc.pick")}</option>{options.data?.bank_accounts.map((b) => <option key={b.id} value={b.id}>{b.label}</option>)}</Select></div>}
        {f.paid && (links.data?.bills.length ?? 0) > 0 && <div className={field}><Label htmlFor="sc-settles">{t("sc.settles")}</Label>
          <Select id="sc-settles" value={f.settles_bill_id ?? ""} onChange={(e) => patch({ settles_bill_id: Number(e.target.value) || null, purchase_order_id: null })}>
            <option value="">{t("sc.settlesNone")}</option>{links.data!.bills.map((b) => <option key={b.id} value={b.id}>{b.number} {b.supplier_ref} — {formatTnd(b.remaining)}</option>)}</Select></div>}
        {(links.data?.orders.length ?? 0) > 0 && !f.settles_bill_id && <div className={field}><Label htmlFor="sc-po">{t("sc.order")}</Label>
          <Select id="sc-po" value={f.purchase_order_id ?? ""} onChange={(e) => patch({ purchase_order_id: Number(e.target.value) || null })}>
            <option value="">{t("sc.orderNone")}</option>{links.data!.orders.map((o) => <option key={o.id} value={o.id}>{o.number} — {formatTnd(o.received)}</option>)}</Select></div>}
      </div>

      {(scan.issues.includes("duplicate") || scan.issues.includes("number_seen")) && (
        <label className="flex items-center gap-2"><input type="checkbox" checked={twice} onChange={(e) => setTwice(e.target.checked)} /> {t("sc.twice")}</label>
      )}
      <Button type="submit" loading={book.isPending} disabled={!ready || book.isPending}>{t("sc.book")}</Button>
    </form>
  );
}
