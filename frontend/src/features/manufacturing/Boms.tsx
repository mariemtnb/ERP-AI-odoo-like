import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Trash2 } from "lucide-react";
import { listBoms, saveBom, type Bom } from "@/api/manufacturing";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { useCardFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ProductPick, type Pick } from "@/components/ui/search-pick";
import { TableSkeleton } from "@/components/ui/skeleton";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

/** What each product is made of, how, and what it should cost. */
export function Boms() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["boms"], queryFn: listBoms });
  const [edit, setEdit] = useState<Bom | "new" | null>(null);
  const list = useCardFilter(q.data, (b) => [b.product_name, b.sku, ...b.components.map((c) => c.component_name)]);
  if (q.isLoading) return <TableSkeleton rows={4} />;
  return (
    <div className="space-y-4">
      <Button onClick={() => setEdit("new")}><Plus className="h-4 w-4" /> {t("mfg.newBom")}</Button>
      {list.bar}
      <div className="grid gap-4 lg:grid-cols-2">
        {list.rows.map((b) => (
          <article key={b.id} className={`space-y-3 rounded-xl bg-surface p-4 text-sm shadow-2 ${b.is_active ? "" : "opacity-60"}`}>
            <header className="flex items-start justify-between gap-2">
              <div><strong>{b.product_name}</strong> <span className="text-text-3">· {t("mfg.batchOf")} {Number(b.output_quantity)}</span>{!b.is_active && <Badge tone="red" className="ms-2">{t("common.inactive")}</Badge>}</div>
              <Button size="icon" variant="ghost" aria-label={t("mfg.editBom")} onClick={() => setEdit(b)}><Pencil className="h-4 w-4" /></Button>
            </header>
            <ul className="space-y-1">{b.components.map((c) => <li key={c.component} className="flex justify-between gap-3"><span>{c.component_name}</span><span className="text-text-3">{Number(c.quantity)} {t("mfg.perBatch")} · {Number(c.in_stock)} {t("mfg.inStock")}</span></li>)}</ul>
            {b.steps.length > 0 && <p className="text-xs text-text-3">{t("mfg.steps")} : {b.steps.map((s) => s.name).join(" → ")}</p>}
            <p className="border-t border-border pt-2 text-text-2">{t("mfg.standard")} : <strong className="text-text">{b.cost.unit != null ? formatTnd(b.cost.unit) : "—"}</strong>
              <span className="ms-2 text-xs text-text-3">{t("mfg.material")} {formatTnd(b.cost.material)} · {t("mfg.labour")} {formatTnd(b.cost.labour)} · {t("mfg.overhead")} {formatTnd(b.cost.overhead)}</span></p>
          </article>
        ))}
      </div>
      {q.data?.length === 0 && <p className="text-text-3">{t("mfg.noBoms")}</p>}
      <Dialog open={edit !== null} onClose={() => setEdit(null)} title={t(edit === "new" || !edit ? "mfg.newBomTitle" : "mfg.editBom")} className="max-w-3xl">
        {edit && <BomForm key={edit === "new" ? 0 : edit.id} bom={edit === "new" ? undefined : edit} onDone={() => setEdit(null)} />}
      </Dialog>
    </div>
  );
}

function BomForm({ bom, onDone }: { bom?: Bom; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [product, setProduct] = useState<Pick | null>(bom ? { id: bom.product, name: bom.product_name ?? "" } : null);
  const [f, setF] = useState({ output: String(Number(bom?.output_quantity ?? 1)), labour: String(Number(bom?.labour_cost ?? 0)), overhead: String(Number(bom?.overhead_cost ?? 0)), active: bom?.is_active ?? true });
  const [parts, setParts] = useState<{ id: number; name: string; quantity: string }[]>(bom?.components.map((c) => ({ id: c.component, name: c.component_name ?? "", quantity: String(Number(c.quantity)) })) ?? []);
  const [steps, setSteps] = useState<{ name: string; minutes: string }[]>(bom?.steps.map((s) => ({ name: s.name, minutes: s.minutes ? String(s.minutes) : "" })) ?? []);
  const save = useMutation({
    mutationFn: () => saveBom(bom?.id ?? null, {
      ...(bom ? {} : { product: product!.id }), output_quantity: Number(f.output) || 1, labour_cost: Number(f.labour) || 0, overhead_cost: Number(f.overhead) || 0, is_active: f.active,
      components: parts.map((p) => ({ component: p.id, quantity: Number(p.quantity) })), steps: steps.filter((s) => s.name.trim()).map((s) => ({ name: s.name.trim(), minutes: Number(s.minutes) || null })),
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["boms"] }); qc.invalidateQueries({ queryKey: ["needs"] }); onDone(); },
  });
  const change = <T,>(rows: T[], i: number, part: Partial<T>) => rows.map((r, j) => (j === i ? { ...r, ...part } : r));
  const num = (k: "output" | "labour" | "overhead", label: string) => <div className="space-y-1.5"><Label htmlFor={`bm-${k}`}>{label}</Label><Input id={`bm-${k}`} type="number" min={0} step="0.001" value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} /></div>;
  return (
    <form className="space-y-5 text-sm" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      {bom ? <p className="font-semibold">{bom.product_name}</p> : <div className="space-y-1.5"><Label htmlFor="bm-product">{t("mfg.finishedProduct")}</Label><ProductPick id="bm-product" value={product} onChange={setProduct} not={parts.map((p) => p.id)} /></div>}
      <div className="grid gap-4 sm:grid-cols-3">{num("output", t("mfg.unitsPerBatch"))}{num("labour", t("mfg.labour"))}{num("overhead", t("mfg.overhead"))}</div>
      <p className="text-xs text-text-3">{t("mfg.costsHint")}</p>
      <section className="space-y-2"><h3 className="font-semibold">{t("mfg.components")}</h3>
        {parts.map((p, i) => (
          <div key={p.id} className="flex items-center gap-2"><span className="flex-1">{p.name}</span>
            <Input className="w-32" type="number" required min={0.001} step="0.001" aria-label={`${t("mfg.qtyPerBatch")} ${p.name}`} placeholder={t("mfg.qtyPerBatch")} value={p.quantity} onChange={(e) => setParts(change(parts, i, { quantity: e.target.value }))} />
            <Button type="button" size="icon" variant="ghost" aria-label={t("rmk.delete")} onClick={() => setParts(parts.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button></div>
        ))}
        <ProductPick key={parts.length} id="bm-part" label={t("mfg.addComponent")} value={null} not={[...parts.map((p) => p.id), ...(product ? [product.id] : [])]} onChange={(p) => p && setParts([...parts, { id: p.id, name: p.name, quantity: "1" }])} />
      </section>
      <section className="space-y-2"><h3 className="font-semibold">{t("mfg.steps")}</h3>
        {steps.map((s, i) => (
          <div key={i} className="flex items-center gap-2"><span className="w-5 text-text-3">{i + 1}</span>
            <Input className="flex-1" maxLength={120} aria-label={`${t("mfg.stepName")} ${i + 1}`} placeholder={t("mfg.stepName")} value={s.name} onChange={(e) => setSteps(change(steps, i, { name: e.target.value }))} />
            <Input className="w-28" type="number" min={0} aria-label={`${t("mfg.minutes")} ${i + 1}`} placeholder={t("mfg.minutes")} value={s.minutes} onChange={(e) => setSteps(change(steps, i, { minutes: e.target.value }))} />
            <Button type="button" size="icon" variant="ghost" aria-label={t("rmk.delete")} onClick={() => setSteps(steps.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button></div>
        ))}
        <Button type="button" size="sm" variant="outline" onClick={() => setSteps([...steps, { name: "", minutes: "" }])}><Plus className="h-4 w-4" /> {t("mfg.addStep")}</Button>
      </section>
      <label className="flex items-center gap-2"><input type="checkbox" checked={f.active} onChange={(e) => setF({ ...f, active: e.target.checked })} /> {t("mfg.activeBom")}</label>
      {save.error && <p role="alert" className="text-danger">{apiError(save.error, t("mfg.bomError"))}</p>}
      <div className="flex justify-end"><Button type="submit" loading={save.isPending} disabled={!product || !parts.length}>{t("mfg.save")}</Button></div>
    </form>
  );
}
