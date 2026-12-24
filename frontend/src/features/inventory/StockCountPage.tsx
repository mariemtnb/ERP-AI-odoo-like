import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BookOpen, CheckCircle2, ClipboardCheck, Plus, Printer, Save, XCircle } from "lucide-react";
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
  cancelCount, downloadInventoryBook, downloadSheet, getCount, listCounts, recordCount, startCount, validateCount,
  type InventoryCount,
} from "@/api/inventoryCounts";
import { listWarehousesAndZones } from "@/api/crm";
import { listCategories } from "@/api/catalog";
import { ScanField } from "@/components/ScanField";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import type { Product } from "@/types";

const TONE: Record<string, string> = { counting: "amber", validated: "green", cancelled: "neutral" };
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;
const today = () => new Date().toISOString().slice(0, 10);
const yearEnd = () => `${new Date().getFullYear()}-12-31`;
const qty = (v: string | number | null) => (v === null || v === "" ? "" : String(Number(v)));

export default function StockCountPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const counts = useQuery({ queryKey: ["inventory-counts"], queryFn: listCounts });
  const [open, setOpen] = useState<number | null>(null);
  const [starting, setStarting] = useState(false);
  const [bookDate, setBookDate] = useState(yearEnd());

  useEffect(() => {
    if (open === null && counts.data) {
      const current = counts.data.find((c) => c.status === "counting");
      if (current) setOpen(current.id);
    }
  }, [counts.data, open]);

  return (
    <div className="space-y-6">
      <PageHead title={t("cnt.title")} sub={t("cnt.sub")}>
        <Button onClick={() => setStarting(true)}><Plus className="h-4 w-4" /> {t("cnt.start")}</Button>
      </PageHead>

      <section className="erp-card flex flex-wrap items-end gap-3 p-4">
        <div className="space-y-1.5">
          <Label htmlFor="book-date">{t("cnt.bookDate")}</Label>
          <Input id="book-date" type="date" value={bookDate} onChange={(e) => setBookDate(e.target.value)} className="w-40" />
        </div>
        <Button variant="secondary" onClick={() => downloadInventoryBook(bookDate)}><BookOpen className="h-4 w-4" /> {t("cnt.bookPdf")}</Button>
        <p className="text-xs text-text-3 sm:max-w-md">{t("cnt.bookHint")}</p>
      </section>

      {counts.isLoading || !counts.data ? <TableSkeleton rows={4} /> : (
        <Table>
          <THead><tr>
            <Th>{t("cnt.number")}</Th><Th>{t("cnt.warehouse")}</Th><Th>{t("fs.date")}</Th><Th className="text-end">{t("cnt.progress")}</Th>
            <Th className="text-end">{t("cnt.gain")}</Th><Th className="text-end">{t("cnt.loss")}</Th><Th>{t("decl.status")}</Th>
          </tr></THead>
          <TBody>
            {counts.data.map((c) => (
              <tr key={c.id} className={`cursor-pointer hover:bg-surface-2 ${open === c.id ? "bg-surface-2" : ""}`} onClick={() => setOpen(c.id)}>
                <Td className="font-medium">{c.number}</Td><Td>{c.warehouse_name}</Td><Td>{c.count_date}</Td>
                <Td className="text-end">{c.counted_count} / {c.line_count}</Td>
                <Td className="text-end">{c.status === "validated" ? formatTnd(Number(c.total_gain)) : "—"}</Td>
                <Td className="text-end">{c.status === "validated" ? formatTnd(Number(c.total_loss)) : "—"}</Td>
                <Td><Badge tone={TONE[c.status]}>{t(`cnt.st.${c.status}`)}</Badge></Td>
              </tr>
            ))}
            {counts.data.length === 0 && <tr><Td colSpan={7} className="text-text-3">{t("cnt.none")}</Td></tr>}
          </TBody>
        </Table>
      )}

      {open !== null && <CountPanel id={open} />}
      <StartDialog open={starting} onClose={() => setStarting(false)}
        onStarted={(c) => { setStarting(false); setOpen(c.id); qc.invalidateQueries({ queryKey: ["inventory-counts"] }); }} />
    </div>
  );
}

function StartDialog({ open, onClose, onStarted }: { open: boolean; onClose: () => void; onStarted: (c: InventoryCount) => void }) {
  const { t } = useI18n();
  const warehouses = useQuery({ queryKey: ["warehouses", "zones"], queryFn: listWarehousesAndZones, enabled: open });
  const categories = useQuery({ queryKey: ["categories"], queryFn: listCategories, enabled: open });
  const [warehouse, setWarehouse] = useState("");
  const [date, setDate] = useState(today());
  const [cats, setCats] = useState<number[]>([]);
  const [error, setError] = useState("");
  const start = useMutation({
    mutationFn: () => startCount({ warehouse_id: Number(warehouse), count_date: date, category_ids: cats }),
    onSuccess: onStarted,
    onError: (e) => setError(errText(e, t("fs.error"))),
  });
  useEffect(() => {
    if (!warehouse && warehouses.data?.length) {
      setWarehouse(String((warehouses.data.find((w: any) => w.is_default) ?? warehouses.data[0]).id));
    }
  }, [warehouses.data, warehouse]);

  return (
    <Dialog open={open} onClose={onClose} title={t("cnt.start")}>
      <div className="space-y-4">
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5">
            <Label htmlFor="cnt-wh">{t("cnt.warehouse")}</Label>
            <Select id="cnt-wh" value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              {(warehouses.data ?? []).map((w: any) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cnt-date">{t("fs.date")}</Label>
            <Input id="cnt-date" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
          </div>
        </div>
        <div className="space-y-1.5">
          <Label>{t("cnt.categories")}</Label>
          <div className="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
            {(categories.data ?? []).map((c) => (
              <label key={c.id} className="flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs">
                <input type="checkbox" checked={cats.includes(c.id)}
                  onChange={() => setCats((x) => (x.includes(c.id) ? x.filter((i) => i !== c.id) : [...x, c.id]))} />{c.name}
              </label>
            ))}
          </div>
          <p className="text-xs text-text-3">{t("cnt.categoriesHint")}</p>
        </div>
        <p className="rounded-md bg-surface-2 p-2 text-xs text-text-2">{t("cnt.freezeWarning")}</p>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>{t("common.cancel")}</Button>
          <Button disabled={!warehouse || start.isPending} onClick={() => start.mutate()}><ClipboardCheck className="h-4 w-4" /> {t("cnt.startNow")}</Button>
        </div>
      </div>
    </Dialog>
  );
}

function CountPanel({ id }: { id: number }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["inventory-count", id], queryFn: () => getCount(id) });
  const [edits, setEdits] = useState<Record<number, { counted_qty: string; note: string }>>({});
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [blind, setBlind] = useState(true);
  useEffect(() => { setEdits({}); setMsg(null); }, [id]);

  const refresh = () => { qc.invalidateQueries({ queryKey: ["inventory-counts"] }); qc.invalidateQueries({ queryKey: ["inventory-count", id] }); };
  const fail = (e: unknown) => setMsg({ ok: false, text: errText(e, t("fs.error")) });
  const save = useMutation({
    mutationFn: () => recordCount(id, Object.entries(edits).map(([lid, v]) => ({ id: Number(lid), counted_qty: v.counted_qty === "" ? null : v.counted_qty, note: v.note }))),
    onSuccess: () => { setEdits({}); setMsg({ ok: true, text: t("cnt.saved") }); refresh(); },
    onError: fail,
  });
  const validate = useMutation({
    mutationFn: (zero: boolean) => validateCount(id, zero),
    onSuccess: () => { setMsg({ ok: true, text: t("cnt.validatedOk") }); refresh(); },
    onError: fail,
  });
  const cancel = useMutation({ mutationFn: () => cancelCount(id), onSuccess: refresh, onError: fail });
  const busy = save.isPending || validate.isPending || cancel.isPending;

  if (q.isLoading || !q.data) return <TableSkeleton rows={6} />;
  const c = q.data;
  const counting = c.status === "counting";
  const dirty = Object.keys(edits).length > 0;
  const missing = c.line_count - c.counted_count;
  const val = (lid: number, k: "counted_qty" | "note", fb: string) => edits[lid]?.[k] ?? fb;
  const set = (lid: number, k: "counted_qty" | "note", v: string, line: { counted_qty: string | null; note: string }) =>
    setEdits((e) => {
      const base = e[lid] ?? { counted_qty: qty(line.counted_qty), note: line.note };
      return { ...e, [lid]: { ...base, [k]: v } };
    });

  const onScan = (p: Product) => {
    const line = (c.lines ?? []).find((l) => l.product_id === p.id && !l.lot_id);
    if (!line) return { ok: false, text: `${p.name} ${t("bc.notInCount")}` };
    const n = Number((Number(val(line.id, "counted_qty", qty(line.counted_qty)) || 0) + 1).toFixed(3));
    set(line.id, "counted_qty", String(n), line);
    return { ok: true, text: `${p.name} : ${n}` };
  };

  const onValidate = () => {
    if (dirty) { setMsg({ ok: false, text: t("cnt.saveFirst") }); return; }
    if (missing > 0) {
      if (window.confirm(t("cnt.zeroConfirm").replace("{n}", String(missing)))) validate.mutate(true);
      return;
    }
    if (window.confirm(t("cnt.validateConfirm"))) validate.mutate(false);
  };

  return (
    <section className="erp-card space-y-4 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 className="font-semibold">{c.number} — {c.warehouse_name} <Badge tone={TONE[c.status]}>{t(`cnt.st.${c.status}`)}</Badge></h3>
          <p className="text-xs text-text-3">{c.count_date} · {c.counted_count} / {c.line_count} {t("cnt.counted")}
            {c.status === "validated" && <> · {t("cnt.gain")} {formatTnd(Number(c.total_gain))} · {t("cnt.loss")} {formatTnd(Number(c.total_loss))}</>}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <label className="flex items-center gap-1 text-xs text-text-2"><input type="checkbox" checked={blind} onChange={(e) => setBlind(e.target.checked)} />{t("cnt.blind")}</label>
          <Button size="sm" variant="secondary" onClick={() => downloadSheet(c, blind)}><Printer className="h-4 w-4" /> {t("cnt.sheet")}</Button>
          {counting && <>
            <Button size="sm" disabled={busy || !dirty} onClick={() => save.mutate()}><Save className="h-4 w-4" /> {t("common.save")}</Button>
            <Button size="sm" disabled={busy} onClick={onValidate}><CheckCircle2 className="h-4 w-4" /> {t("cnt.validate")}</Button>
            <Button size="sm" variant="ghost" disabled={busy} onClick={() => window.confirm(t("cnt.cancelConfirm")) && cancel.mutate()}><XCircle className="h-4 w-4" /> {t("cnt.cancel")}</Button>
          </>}
        </div>
      </div>
      {counting && <p className="text-xs text-text-3">{t("cnt.frozenNote")}</p>}
      {counting && <ScanField onProduct={onScan} hint={t("bc.countHint")} disabled={busy} />}
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}

      <Table>
        <THead><tr>
          <Th>{t("cnt.product")}</Th><Th>{t("cnt.lot")}</Th><Th className="text-end">{t("cnt.book")}</Th>
          <Th className="text-end">{t("cnt.countedQty")}</Th><Th className="text-end">{t("cnt.difference")}</Th>
          {c.status === "validated" && <Th className="text-end">{t("cnt.value")}</Th>}<Th>{t("cnt.note")}</Th>
        </tr></THead>
        <TBody>
          {(c.lines ?? []).map((l) => {
            const counted = val(l.id, "counted_qty", qty(l.counted_qty));
            const diff = c.status === "validated" ? Number(l.difference) : counted === "" ? null : Number(counted) - Number(l.book_qty);
            return (
              <tr key={l.id} className={l.lot_id ? "text-text-2" : ""}>
                <Td className={l.lot_id ? "ps-8 text-xs" : "font-medium"}>{l.lot_id ? "↳" : <>{l.product_name} <span className="text-xs text-text-3">{l.sku}</span></>}</Td>
                <Td className="text-xs">{l.lot_number ?? ""}{l.expiry_date ? ` · ${l.expiry_date}` : ""}</Td>
                <Td className="text-end">{qty(l.book_qty)} <span className="text-xs text-text-3">{l.unit}</span></Td>
                <Td className="text-end">
                  {counting
                    ? <Input className="ms-auto h-8 w-28 text-end" type="number" min="0" step="0.001" aria-label={t("cnt.countedQty")}
                        value={counted} onChange={(e) => set(l.id, "counted_qty", e.target.value, l)} />
                    : qty(l.counted_qty)}
                </Td>
                <Td className={`text-end ${diff ? (diff > 0 ? "text-positive" : "text-danger") : ""}`}>{diff === null ? "" : (diff > 0 ? "+" : "") + Number(diff.toFixed(3))}</Td>
                {c.status === "validated" && <Td className="text-end">{l.lot_id ? "" : formatTnd(Number(l.value))}</Td>}
                <Td>
                  {counting
                    ? <Input className="h-8 min-w-[8rem]" aria-label={t("cnt.note")} value={val(l.id, "note", l.note)} onChange={(e) => set(l.id, "note", e.target.value, l)} />
                    : <span className="text-xs">{l.note}</span>}
                </Td>
              </tr>
            );
          })}
        </TBody>
      </Table>
    </section>
  );
}
