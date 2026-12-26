import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, Plus, Trash2 } from "lucide-react";
import { listProducts, pricingRates } from "@/api/catalog";
import { documentsApi, listAgents } from "@/api/documents";
import { partnersApi } from "@/api/partners";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { useAuth } from "@/features/auth/AuthContext";
import { specText } from "@/features/products/specs";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { toHt, toTtc, type Taxes } from "@/lib/pricing";
import { formatTnd } from "@/lib/tnLabels";
import type { BusinessDoc, Product } from "@/types";

/** Prices are typed before tax; the exact price with tax is kept, because that is what is saved. */
interface Line { product: string; quantity: string; ht: string; ttc: number; discount: string; vat: string }
const emptyLine: Line = { product: "", quantity: "1", ht: "", ttc: 0, discount: "0", vat: "" };
const r3 = (n: number) => Math.round(n * 1000) / 1000;

/** Local "2026-12-24T09:30", for the date and time box. */
const localNow = () => { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16); };

export function NewSaleForm({ onDone }: { onDone: (sale: BusinessDoc) => void }) {
  const { t } = useI18n();
  const { user } = useAuth();
  const qc = useQueryClient();
  const customers = useQuery({ queryKey: ["customers", "all"], queryFn: () => partnersApi("customers").list({ page_size: 100, is_active: "true" }) });
  const products = useQuery({ queryKey: ["products", "all"], queryFn: () => listProducts({ page_size: 100, is_active: "true" }) });
  const rates = useQuery({ queryKey: ["pricing-rates"], queryFn: pricingRates, staleTime: 300_000 });
  const agents = useQuery({ queryKey: ["sale-agents"], queryFn: listAgents });
  const [customer, setCustomer] = useState("");
  const [when, setWhen] = useState(localNow);
  const [agent, setAgent] = useState(String(user!.id));
  const [lines, setLines] = useState<Line[]>([emptyLine]);
  const byId = new Map((products.data?.results ?? []).map((p) => [String(p.id), p]));

  const taxesOf = (p: Product | undefined, vat: string): Taxes => ({ vat: Number(vat || 0), fodec: p?.fodec ? rates.data?.fodec_rate ?? 0 : 0, duty: Number(p?.consumption_duty_rate ?? 0) });
  const patch = (i: number, p: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...p } : l)));
  const choose = (i: number, id: string) => {
    const p = byId.get(id);
    if (!p) return patch(i, { product: id });
    const vat = String(Number(p.tax_rate ?? rates.data?.vat_rate ?? 0));
    patch(i, { product: id, vat, ttc: Number(p.sale_price), ht: String(r3(toHt(Number(p.sale_price), taxesOf(p, vat)))) });
  };

  // Pieces asked for over the whole sale: the same product may be on two lines.
  const asked = (id: string) => lines.reduce((s, l) => s + (l.product === id ? Number(l.quantity || 0) : 0), 0);
  const totals = lines.reduce((s, l) => {
    const taxes = taxesOf(byId.get(l.product), l.vat);
    const ttc = r3(Number(l.quantity || 0) * l.ttc * (1 - Number(l.discount || 0) / 100));
    const base = r3(ttc / (1 + taxes.vat / 100));
    const ht = r3(base / (1 + (taxes.fodec + taxes.duty) / 100));
    return { ht: s.ht + ht, other: s.other + base - ht, vat: s.vat + ttc - base, ttc: s.ttc + ttc };
  }, { ht: 0, other: 0, vat: 0, ttc: 0 });

  const save = useMutation({
    mutationFn: () => documentsApi("sales").create({
      customer: Number(customer), sale_date: when.slice(0, 10), sold_at: new Date(when).toISOString(), agent: Number(agent),
      lines: lines.map((l) => ({ product: Number(l.product), quantity: l.quantity, unit_price: r3(l.ttc), discount_pct: Number(l.discount || 0), tax_rate: Number(l.vat || 0) })),
    }),
    onSuccess: (sale) => { for (const k of ["sales", "products"]) qc.invalidateQueries({ queryKey: [k] }); onDone(sale); },
  });

  return (
    <form className="space-y-5" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-3">
        <div className="space-y-1.5"><Label htmlFor="ns-customer">{t("field.customer")}</Label>
          <Select id="ns-customer" required value={customer} onChange={(e) => setCustomer(e.target.value)}>
            <option value="">{t("docs.select")}</option>{(customers.data?.results ?? []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select></div>
        <div className="space-y-1.5"><Label htmlFor="ns-when">{t("sal.when")}</Label><Input id="ns-when" type="datetime-local" required value={when} onChange={(e) => setWhen(e.target.value)} /></div>
        <div className="space-y-1.5"><Label htmlFor="ns-agent">{t("sal.agent")}</Label>
          <Select id="ns-agent" value={agent} disabled={user!.role === "employee"} onChange={(e) => setAgent(e.target.value)}>
            {(agents.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </Select></div>
      </div>

      <div className="space-y-3">
        {lines.map((l, i) => {
          const p = byId.get(l.product);
          const stock = Number(p?.quantity_in_stock ?? 0);
          const after = r3(stock - asked(l.product));
          return (
            <div key={i} className="rounded-lg bg-surface-2/70 p-3 ring-1 ring-inset ring-stroke-soft">
              <div className="flex items-end gap-2">
                <div className="min-w-0 flex-1 space-y-1.5"><Label htmlFor={`ns-p${i}`}>{t("field.product")}</Label>
                  <Select id={`ns-p${i}`} required value={l.product} onChange={(e) => choose(i, e.target.value)}>
                    <option value="">{t("docs.productPlaceholder")}</option>
                    {(products.data?.results ?? []).map((x) => <option key={x.id} value={x.id}>{x.name} — {x.sku} ({t("stk.left").replace("{n}", String(Number(x.quantity_in_stock)))})</option>)}
                  </Select></div>
                <Button type="button" variant="ghost" size="icon" aria-label={t("sal.removeLine")} disabled={lines.length === 1} onClick={() => setLines(lines.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4 text-danger" /></Button>
              </div>
              <div className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div className="space-y-1.5"><Label htmlFor={`ns-q${i}`}>{t("docs.qty")}{p ? ` (${p.unit})` : ""}</Label><Input id={`ns-q${i}`} type="number" min="0.001" step="0.001" required value={l.quantity} onChange={(e) => patch(i, { quantity: e.target.value })} /></div>
                <div className="space-y-1.5"><Label htmlFor={`ns-h${i}`}>{t("sal.unitHt")}</Label>
                  <Input id={`ns-h${i}`} type="number" min="0" step="0.001" required value={l.ht} onChange={(e) => patch(i, { ht: e.target.value, ttc: r3(toTtc(Number(e.target.value || 0), taxesOf(p, l.vat))) })} /></div>
                <div className="space-y-1.5"><Label htmlFor={`ns-d${i}`}>{t("sal.discount")}</Label><Input id={`ns-d${i}`} type="number" min="0" max="100" step="0.01" value={l.discount} onChange={(e) => patch(i, { discount: e.target.value })} /></div>
                <div className="space-y-1.5"><Label htmlFor={`ns-v${i}`}>{t("sal.vat")}</Label>
                  <Select id={`ns-v${i}`} value={l.vat} onChange={(e) => patch(i, { vat: e.target.value, ttc: r3(toTtc(Number(l.ht || 0), taxesOf(p, e.target.value))) })}>
                    {[...new Set(["19", "13", "7", "0", l.vat])].filter(Boolean).map((v) => <option key={v} value={v}>{v} %</option>)}
                  </Select></div>
                <div className="space-y-1.5"><span className="text-[13px] font-medium text-text-2">{t("sal.lineTtc")}</span>
                  <p className="flex h-10 items-center font-semibold tabular-nums">{formatTnd(Number(l.quantity || 0) * l.ttc * (1 - Number(l.discount || 0) / 100))}</p></div>
              </div>
              {p && (
                <p className={`mt-2 flex flex-wrap items-center gap-x-2 text-xs ${after < 0 ? "font-medium text-danger" : "text-text-3"}`}>
                  {after < 0 && <AlertTriangle className="h-3.5 w-3.5" />}
                  <span>{t(after < 0 ? "sal.tooMany" : "sal.stockAfter").replace("{n}", `${stock} ${p.unit}`).replace("{m}", `${after} ${p.unit}`)}</span>
                  {specText(p) && <span>· {specText(p)}</span>}
                </p>
              )}
            </div>
          );
        })}
        <Button type="button" size="sm" variant="outline" onClick={() => setLines([...lines, emptyLine])}><Plus className="h-4 w-4" /> {t("docs.addLine")}</Button>
      </div>

      <dl className="ms-auto max-w-xs space-y-1 text-sm">
        {([[t("sal.totalHt"), totals.ht], ...(totals.other > 0.0005 ? [[t("sal.otherTaxes"), totals.other]] : []), [t("sal.vatTotal"), totals.vat]] as [string, number][]).map(([k, v]) => (
          <div key={k} className="flex justify-between text-text-2"><dt>{k}</dt><dd className="tabular-nums">{formatTnd(v)}</dd></div>
        ))}
        <div className="flex justify-between border-t border-stroke-soft pt-1 text-base font-semibold"><dt>{t("sal.totalTtc")}</dt><dd className="tabular-nums">{formatTnd(totals.ttc)}</dd></div>
        <p className="text-xs text-text-3">{t("sal.stampLater")}</p>
      </dl>
      {save.isError && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("docs.actionFailed"))}</p>}
      <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("docs.createDraft")}</Button>
    </form>
  );
}
