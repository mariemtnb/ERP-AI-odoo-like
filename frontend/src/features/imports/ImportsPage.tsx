import { useState, type FormEvent, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Ship, Trash2 } from "lucide-react";
import {
  deleteImport, getImport, listImportCandidates, listImports, payCustoms, saveImport, validateImport,
  type ChargeKind, type ImportDetail, type SpreadBasis,
} from "@/api/imports";
import { partnersApi } from "@/api/partners";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PageHead } from "@/components/ui/page-head";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { BankSelect } from "@/features/withholding/PaymentWithWithholdingDialog";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const today = () => new Date().toISOString().slice(0, 10);
const KINDS: ChargeKind[] = ["transport", "transit", "insurance", "other"];
const BASES: SpreadBasis[] = ["value", "weight", "quantity"];

const num = (n: number) => n.toLocaleString("fr-FR", { minimumFractionDigits: 3, maximumFractionDigits: 3 });

const errorOf = (e: any, fallback: string) => {
  const d = e?.response?.data;
  return d?.detail ?? (d?.errors ? Object.values(d.errors).flat().join(" ") : d?.message) ?? fallback;
};

/** Import files: customs declaration, approach costs and landed cost of received orders. */
export default function ImportsPage() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["imports"], queryFn: listImports });
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  const rows = q.data ?? [];

  return (
    <div>
      <PageHead title={t("imp.title")} sub={t("imp.sub")}>
        <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" /> {t("imp.new")}</Button>
      </PageHead>

      {q.isLoading ? <TableSkeleton rows={4} /> : rows.length === 0 ? (
        <EmptyState icon={Ship} title={t("imp.empty")} hint={t("imp.emptyHint")} />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("imp.file")}</Th><Th>{t("imp.order")}</Th><Th>{t("imp.supplier")}</Th><Th>{t("imp.declaration")}</Th>
              <Th className="text-end">{t("imp.customsTotal")}</Th><Th>{t("imp.status")}</Th>
            </tr>
          </THead>
          <TBody>
            {rows.map((r) => (
              <tr key={r.id} className="cursor-pointer" onClick={() => setOpenId(r.id)}>
                <Td><button type="button" className="font-medium text-accent">{r.number}</button></Td>
                <Td>{r.purchase_order_number}</Td>
                <Td>{r.supplier_name}</Td>
                <Td>{r.declaration_number || "—"} {r.declaration_date && <span className="text-xs text-text-3">{r.declaration_date}</span>}</Td>
                <Td className="text-end">{formatTnd(r.customs_total)}</Td>
                <Td>
                  <Badge tone={r.status === "draft" ? "amber" : "green"}>{t(`imp.status.${r.status}`)}</Badge>
                  {r.status === "validated" && r.customs_total > 0 && !r.customs_paid_at && (
                    <Badge tone="amber" className="ms-2">{t("imp.customsUnpaid")}</Badge>
                  )}
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      {creating && <ImportForm onClose={() => setCreating(false)} onSaved={(d) => { setCreating(false); setOpenId(d.id); }} />}
      {openId !== null && <DetailDialog id={openId} onClose={() => setOpenId(null)} />}
    </div>
  );
}

/* ─────────────── form ─────────────── */

type ChargeForm = { kind: ChargeKind; supplier_id: string; invoice_ref: string; invoice_date: string; amount_ht: string; tax_rate: string; basis: SpreadBasis };
type LineForm = { purchase_order_line_id: number; product_name: string | null; quantity: number; foreign_unit_price: string; weight: string };

const HEAD = ["invoice_ref", "invoice_date", "currency_code", "exchange_rate", "declaration_number", "declaration_date", "customs_office", "notes"] as const;
const AMOUNTS = ["customs_value", "customs_duties", "other_taxes", "vat_base", "vat_amount", "income_tax_advance"] as const;
type Field = (typeof HEAD)[number] | (typeof AMOUNTS)[number];

function ImportForm({ file, onClose, onSaved }: { file?: ImportDetail; onClose: () => void; onSaved: (d: ImportDetail) => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const candidates = useQuery({ queryKey: ["import-candidates"], queryFn: listImportCandidates, enabled: !file });
  const suppliers = useQuery({ queryKey: ["suppliers", "active"], queryFn: () => partnersApi("suppliers").list({ is_active: true, page_size: 200 }) });

  const [po, setPo] = useState(file ? String(file.purchase_order_id) : "");
  const [form, setForm] = useState<Record<Field, string>>(() => {
    const out = {} as Record<Field, string>;
    for (const k of [...HEAD, ...AMOUNTS]) out[k] = file && file[k] != null && file[k] !== 0 ? String(file[k]) : "";
    if (!file) out.currency_code = "EUR";
    return out;
  });
  const [lines, setLines] = useState<LineForm[]>(() => (file?.landed.lines ?? []).map((l) => ({
    purchase_order_line_id: l.purchase_order_line_id, product_name: l.product_name, quantity: l.quantity,
    foreign_unit_price: String(l.foreign_unit_price), weight: l.weight ? String(l.weight) : "",
  })));
  const [charges, setCharges] = useState<ChargeForm[]>(() => (file?.charges ?? []).map((c) => ({
    kind: c.kind, supplier_id: String(c.supplier_id), invoice_ref: c.invoice_ref, invoice_date: c.invoice_date,
    amount_ht: String(c.amount_ht), tax_rate: String(c.tax_rate), basis: c.basis,
  })));
  const [error, setError] = useState("");

  const set = (k: Field) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const setLine = (i: number, patch: Partial<LineForm>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const setCharge = (i: number, patch: Partial<ChargeForm>) => setCharges((cs) => cs.map((c, j) => (j === i ? { ...c, ...patch } : c)));

  const pickOrder = (id: string) => {
    setPo(id);
    const o = candidates.data?.find((c) => String(c.id) === id);
    setLines((o?.lines ?? []).map((l) => ({ ...l, foreign_unit_price: "", weight: "" })));
  };

  const save = useMutation({
    mutationFn: () => {
      const body: Record<string, unknown> = {
        purchase_order_id: Number(po),
        lines: lines.map((l) => ({
          purchase_order_line_id: l.purchase_order_line_id, foreign_unit_price: Number(l.foreign_unit_price), weight: Number(l.weight) || 0,
        })),
        charges: charges.map((c) => ({ ...c, supplier_id: Number(c.supplier_id), amount_ht: Number(c.amount_ht), tax_rate: Number(c.tax_rate) || 0 })),
      };
      for (const k of HEAD) body[k] = form[k] || null;
      for (const k of AMOUNTS) body[k] = Number(form[k]) || 0;
      return saveImport(file?.id ?? null, body);
    },
    onSuccess: (d) => {
      qc.setQueryData(["import", d.id], d);
      qc.invalidateQueries({ queryKey: ["imports"] });
      qc.invalidateQueries({ queryKey: ["import-candidates"] });
      onSaved(d);
    },
    onError: (e) => setError(errorOf(e, t("common.requestFailed"))),
  });

  const field = (k: Field, type: "text" | "date" | "number" = "text", extra: Record<string, unknown> = {}) => (
    <div className="space-y-1.5">
      <Label htmlFor={`imp-${k}`}>{t(`imp.${k}`)}</Label>
      <Input id={`imp-${k}`} type={type} value={form[k]} onChange={set(k)} {...(type === "number" ? { step: "any", min: "0" } : {})} {...extra} />
    </div>
  );

  return (
    <Dialog open onClose={onClose} title={file ? `${t("common.edit")} ${file.number}` : t("imp.new")} className="max-w-4xl">
      <form className="space-y-6" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
        <Block title={t("imp.sec.goods")} hint={t("imp.goodsHint")}>
          <div className="grid gap-4 sm:grid-cols-3">
            {!file && (
              <div className="space-y-1.5">
                <Label htmlFor="imp-po">{t("imp.order")}</Label>
                <Select id="imp-po" value={po} onChange={(e) => pickOrder(e.target.value)} required>
                  <option value="">…</option>
                  {(candidates.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.number} — {c.supplier_name}</option>)}
                </Select>
              </div>
            )}
            {field("invoice_ref")}
            {field("invoice_date", "date", { max: today() })}
            {field("currency_code", "text", { required: true, maxLength: 3, list: "imp-currencies" })}
            {field("exchange_rate", "number", { required: true })}
            <datalist id="imp-currencies">{["EUR", "USD", "GBP", "CNY", "TRY", "CHF", "JPY"].map((c) => <option key={c} value={c} />)}</datalist>
          </div>
          {!file && candidates.data?.length === 0 && <p className="text-xs text-warning">{t("imp.noCandidates")}</p>}
          {lines.length > 0 && (
            <Table>
              <THead><tr>
                <Th>{t("imp.product")}</Th><Th className="text-end">{t("imp.quantity")}</Th>
                <Th>{t("imp.foreignPrice")} ({form.currency_code.toUpperCase() || "—"})</Th><Th>{t("imp.weight")}</Th>
              </tr></THead>
              <TBody>
                {lines.map((l, i) => (
                  <tr key={l.purchase_order_line_id}>
                    <Td>{l.product_name}</Td>
                    <Td className="text-end">{l.quantity}</Td>
                    <Td><Input type="number" step="any" min="0" required aria-label={`${t("imp.foreignPrice")} ${l.product_name}`}
                      value={l.foreign_unit_price} onChange={(e) => setLine(i, { foreign_unit_price: e.target.value })} /></Td>
                    <Td><Input type="number" step="any" min="0" aria-label={`${t("imp.weight")} ${l.product_name}`}
                      value={l.weight} onChange={(e) => setLine(i, { weight: e.target.value })} /></Td>
                  </tr>
                ))}
              </TBody>
            </Table>
          )}
        </Block>

        <Block title={t("imp.sec.customs")} hint={t("imp.customsHint")}>
          <div className="grid gap-4 sm:grid-cols-3">
            {field("declaration_number")}
            {field("declaration_date", "date", { max: today() })}
            {field("customs_office")}
            {AMOUNTS.map((k) => <div key={k}>{field(k, "number")}</div>)}
          </div>
        </Block>

        <Block title={t("imp.sec.charges")} hint={t("imp.chargesHint")}>
          {charges.map((c, i) => (
            <div key={i} className="grid items-end gap-2 rounded-lg border p-3 sm:grid-cols-4" style={{ borderColor: "var(--border)" }}>
              <Mini label={t("imp.kind")}>
                <Select aria-label={t("imp.kind")} value={c.kind} onChange={(e) => setCharge(i, { kind: e.target.value as ChargeKind })}>
                  {KINDS.map((k) => <option key={k} value={k}>{t(`imp.kind.${k}`)}</option>)}
                </Select>
              </Mini>
              <Mini label={t("imp.supplier")}>
                <Select aria-label={t("imp.supplier")} value={c.supplier_id} onChange={(e) => setCharge(i, { supplier_id: e.target.value })} required>
                  <option value="">…</option>
                  {(suppliers.data?.results ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                </Select>
              </Mini>
              <Mini label={t("imp.invoice_ref")}><Input aria-label={t("imp.invoice_ref")} value={c.invoice_ref} onChange={(e) => setCharge(i, { invoice_ref: e.target.value })} /></Mini>
              <Mini label={t("imp.invoice_date")}><Input aria-label={t("imp.invoice_date")} type="date" max={today()} required value={c.invoice_date} onChange={(e) => setCharge(i, { invoice_date: e.target.value })} /></Mini>
              <Mini label={t("imp.amountHt")}><Input aria-label={t("imp.amountHt")} type="number" step="0.001" min="0" required value={c.amount_ht} onChange={(e) => setCharge(i, { amount_ht: e.target.value })} /></Mini>
              <Mini label={t("imp.taxRate")}><Input aria-label={t("imp.taxRate")} type="number" step="any" min="0" max="100" value={c.tax_rate} onChange={(e) => setCharge(i, { tax_rate: e.target.value })} /></Mini>
              <Mini label={t("imp.basis")}>
                <Select aria-label={t("imp.basis")} value={c.basis} onChange={(e) => setCharge(i, { basis: e.target.value as SpreadBasis })}>
                  {BASES.map((b) => <option key={b} value={b}>{t(`imp.basis.${b}`)}</option>)}
                </Select>
              </Mini>
              <Button type="button" variant="ghost" size="sm" aria-label={t("common.delete")} onClick={() => setCharges((cs) => cs.filter((_, j) => j !== i))}>
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          ))}
          <Button type="button" variant="outline" size="sm" onClick={() => setCharges((cs) => [...cs, {
            kind: "transport", supplier_id: "", invoice_ref: "", invoice_date: today(), amount_ht: "", tax_rate: "19", basis: "value",
          }])}><Plus className="h-3.5 w-3.5" /> {t("imp.addCharge")}</Button>
        </Block>

        {field("notes")}
        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" className="w-full" disabled={save.isPending || !po || lines.length === 0}>
          {save.isPending ? t("common.saving") : t("imp.saveDraft")}
        </Button>
      </form>
    </Dialog>
  );
}

/* ─────────────── detail ─────────────── */

function DetailDialog({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["import", id], queryFn: () => getImport(id) });
  const [editing, setEditing] = useState(false);
  const [paying, setPaying] = useState(false);
  const [error, setError] = useState("");
  const refresh = () => {
    for (const k of ["imports", "import-candidates", "vendor-bills", "products", "bank-accounts"]) qc.invalidateQueries({ queryKey: [k] });
  };

  const validate = useMutation({
    mutationFn: () => validateImport(id),
    onSuccess: (d) => { qc.setQueryData(["import", id], d); refresh(); },
    onError: (e) => setError(errorOf(e, t("common.requestFailed"))),
  });
  const remove = useMutation({
    mutationFn: () => deleteImport(id),
    onSuccess: () => { refresh(); onClose(); },
    onError: (e) => setError(errorOf(e, t("common.requestFailed"))),
  });

  const f = q.data;
  if (f && editing) return <ImportForm file={f} onClose={() => setEditing(false)} onSaved={() => { setError(""); setEditing(false); }} />;

  return (
    <Dialog open onClose={onClose} title={f?.number ?? "…"} className="max-w-5xl">
      {!f ? <TableSkeleton rows={5} /> : (
        <div className="space-y-5 text-sm">
          <div className="flex flex-wrap items-center gap-3">
            <Badge tone={f.status === "draft" ? "amber" : "green"}>{t(`imp.status.${f.status}`)}</Badge>
            <span>{f.supplier_name} · {f.purchase_order_number}</span>
            <span className="text-text-3">{t("imp.declaration")} {f.declaration_number || "—"} {f.declaration_date ?? ""} {f.customs_office}</span>
            <span className="ms-auto text-text-2">1 {f.currency_code} = {f.exchange_rate} TND</span>
          </div>

          {f.landed.error && <p className="rounded-md border border-warning/40 bg-warning/10 p-3">{f.landed.error}</p>}

          <Block title={`${t("imp.landed")} (TND)`}>
            <Table className="whitespace-nowrap">
              <THead><tr>
                <Th>{t("imp.product")}</Th><Th className="text-end">{t("imp.quantity")}</Th><Th className="text-end">{f.currency_code}</Th>
                <Th className="text-end">{t("imp.goods")}</Th><Th className="text-end">{t("imp.duties")}</Th><Th className="text-end">{t("imp.charges")}</Th>
                <Th className="text-end">{t("imp.unitCost")}</Th><Th className="text-end">{t("imp.orderCost")}</Th>
              </tr></THead>
              <TBody>
                {f.landed.lines.map((l) => (
                  <tr key={l.id}>
                    <Td>{l.product_name}</Td><Td className="text-end">{l.quantity}</Td><Td className="text-end">{l.foreign_unit_price}</Td>
                    <Td className="text-end">{num(l.goods)}</Td><Td className="text-end">{num(l.duties)}</Td><Td className="text-end">{num(l.charges)}</Td>
                    <Td className="text-end font-semibold">{num(l.landed_unit_cost)}</Td><Td className="text-end text-text-3">{num(l.order_unit_cost)}</Td>
                  </tr>
                ))}
                <tr className="font-semibold">
                  <Td>{t("common.total")}</Td><Td /><Td className="text-end">{f.landed.foreign_total}</Td>
                  <Td className="text-end">{num(f.landed.goods_total)}</Td><Td className="text-end">{num(f.landed.duties_total)}</Td>
                  <Td className="text-end">{num(f.landed.charges_total)}</Td><Td className="text-end">{num(f.landed.landed_total)}</Td><Td />
                </tr>
              </TBody>
            </Table>
          </Block>

          <div className="grid gap-4 sm:grid-cols-2">
            <Block title={t("imp.sec.customs")}>
              <Kv rows={[
                [t("imp.customs_value"), f.customs_value], [t("imp.customs_duties"), f.customs_duties], [t("imp.other_taxes"), f.other_taxes],
                [`${t("imp.vat_amount")}${f.landed.vat_effective_rate !== null ? ` (${f.landed.vat_effective_rate} %)` : ""}`, f.vat_amount],
                [t("imp.income_tax_advance"), f.income_tax_advance], [t("imp.customsTotal"), f.customs_total],
              ]} />
              {f.customs_paid_at && <p className="text-xs text-text-3">{t("imp.paidOn")} {f.customs_paid_at} {f.customs_receipt}</p>}
            </Block>
            <Block title={t("imp.sec.charges")}>
              {f.charges.length === 0 ? <p className="text-text-3">—</p> : (
                <Kv rows={f.charges.map((c) => [`${t(`imp.kind.${c.kind}`)} · ${c.supplier_name} (${t(`imp.basis.${c.basis}`)})`, c.amount_ht])} />
              )}
            </Block>
          </div>

          {f.bills.length > 0 && (
            <Block title={t("imp.bills")} hint={t("imp.billsHint")}>
              <ul className="space-y-1">
                {f.bills.map((b) => (
                  <li key={b.id} className="flex justify-between gap-4">
                    <span>{b.number} · {b.supplier_name}</span>
                    <span>{b.currency_code ? `${b.foreign_total} ${b.currency_code} · ` : ""}{formatTnd(Number(b.total_amount))}</span>
                  </li>
                ))}
              </ul>
            </Block>
          )}

          {f.notes && <p className="text-text-2">{f.notes}</p>}
          {error && <p className="text-danger">{error}</p>}
          <div className="flex flex-wrap justify-end gap-2">
            {f.status === "draft" && (
              <>
                <Button variant="ghost" disabled={remove.isPending} onClick={() => { if (window.confirm(t("imp.confirmDelete"))) remove.mutate(); }}>{t("common.delete")}</Button>
                <Button variant="outline" onClick={() => setEditing(true)}>{t("common.edit")}</Button>
                <Button disabled={validate.isPending || !!f.landed.error}
                  onClick={() => { setError(""); if (window.confirm(t("imp.confirmValidate"))) validate.mutate(); }}>
                  {validate.isPending ? t("common.saving") : t("imp.validate")}
                </Button>
              </>
            )}
            {f.status === "validated" && f.customs_total > 0 && !f.customs_paid_at && (
              <Button onClick={() => setPaying(true)}>{t("imp.payCustoms")}</Button>
            )}
          </div>
          {paying && <PayCustomsDialog file={f} onClose={() => setPaying(false)} onPaid={(d) => { qc.setQueryData(["import", id], d); refresh(); setPaying(false); }} />}
        </div>
      )}
    </Dialog>
  );
}

function PayCustomsDialog({ file, onClose, onPaid }: { file: ImportDetail; onClose: () => void; onPaid: (d: ImportDetail) => void }) {
  const { t } = useI18n();
  const [form, setForm] = useState({ paid_at: today(), payment_method: "bank_transfer", bank_account_id: "", receipt: "" });
  const [error, setError] = useState("");
  const bank = form.payment_method === "bank_transfer";
  const pay = useMutation({
    mutationFn: () => payCustoms(file.id, { ...form, bank_account_id: bank ? Number(form.bank_account_id) || null : null }),
    onSuccess: onPaid,
    onError: (e) => setError(errorOf(e, t("common.requestFailed"))),
  });

  return (
    <Dialog open onClose={onClose} title={`${t("imp.payCustoms")} — ${formatTnd(file.customs_total)}`} className="max-w-md">
      <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); pay.mutate(); }}>
        <Mini label={t("common.date")}><Input aria-label={t("common.date")} type="date" max={today()} required value={form.paid_at} onChange={(e) => setForm((f) => ({ ...f, paid_at: e.target.value }))} /></Mini>
        <Mini label={t("wh.method")}>
          <Select aria-label={t("wh.method")} value={form.payment_method} onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))}>
            <option value="bank_transfer">{t("wh.method.transfer")}</option><option value="cash">{t("wh.method.cash")}</option>
          </Select>
        </Mini>
        {bank && <BankSelect value={form.bank_account_id} onChange={(v) => setForm((f) => ({ ...f, bank_account_id: v }))} />}
        <Mini label={t("imp.receipt")}><Input aria-label={t("imp.receipt")} maxLength={60} value={form.receipt} onChange={(e) => setForm((f) => ({ ...f, receipt: e.target.value }))} /></Mini>
        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" className="w-full" disabled={pay.isPending || (bank && !form.bank_account_id)}>{pay.isPending ? t("common.saving") : t("imp.payCustoms")}</Button>
      </form>
    </Dialog>
  );
}

/* ─────────────── bits ─────────────── */

function Block({ title, hint, children }: { title: string; hint?: string; children: ReactNode }) {
  return (
    <section className="space-y-3">
      <div><h3 className="font-semibold">{title}</h3>{hint && <p className="text-xs text-text-3">{hint}</p>}</div>
      {children}
    </section>
  );
}

function Mini({ label, children }: { label: string; children: ReactNode }) {
  return <div className="space-y-1.5"><span className="text-xs text-text-2">{label}</span>{children}</div>;
}

function Kv({ rows }: { rows: [string, number][] }) {
  return (
    <dl className="space-y-1">
      {rows.map(([k, v], i) => <div key={i} className="flex justify-between gap-4"><dt className="text-text-2">{k}</dt><dd className="whitespace-nowrap">{formatTnd(v)}</dd></div>)}
    </dl>
  );
}
