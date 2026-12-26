import { amount } from "@/lib/tnLabels";
import { useState } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { RequestCard } from "@/features/maintenance/MaintenancePage";
import { errorOf, Field, Pick, ReportDialog, useRefresh } from "@/features/maintenance/RequestDialog";
import { useI18n } from "@/lib/i18n";
import * as mt from "@/api/maintenance";

/** One piece of equipment: what it is, its services, its history and what it costs. */
export function EquipmentDialog({ id, manager, onClose }: { id: number; manager: boolean; onClose: () => void }) {
  const { t } = useI18n();
  const refresh = useRefresh();
  const q = useQuery({ queryKey: ["maintenance", "detail", id], queryFn: () => mt.getEquipment(id) });
  const [mode, setMode] = useState<"view" | "edit" | "report" | "retire">("view");
  const act = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: () => { setMode("view"); refresh(); } });
  const e = q.data;

  if (e && mode === "edit") return <EquipmentForm equipment={e} onClose={() => setMode("view")} />;
  if (e && mode === "report") return <ReportDialog manager={manager} equipment={e.id} onClose={() => setMode("view")} />;
  const facts: [string, string | null | undefined][] = e ? [
    ["mt.category", e.category], ["mt.serial", e.serial_number], ["mt.location", e.location], ["mt.user", e.employee_name],
    ["mt.seller", e.supplier_name], ["mt.purchaseDate", e.purchase_date], ["mt.warranty", e.warranty_until],
  ] : [];

  return (
    <Dialog open onClose={onClose} title={e ? `${e.name} — ${e.number}` : t("common.loading")}>
      {q.isError && <p className="text-sm text-danger">{t("docs.actionFailed")}</p>}
      {e && (
        <div className="space-y-4 text-sm">
          <div className="flex flex-wrap gap-2">
            {e.status === "retired" ? <Badge>{t("mt.retired")}</Badge> : <Badge tone={e.is_down ? "red" : "green"}>{t(e.is_down ? "mt.down" : "mt.working")}</Badge>}
            {e.under_warranty && <Badge tone="green">{t("mt.underWarranty")}</Badge>}
          </div>
          <dl className="grid grid-cols-2 gap-2">
            {facts.filter(([, v]) => v).map(([k, v]) => <div key={k}><dt className="text-xs text-text-3">{t(k)}</dt><dd><bdi>{v}</bdi></dd></div>)}
          </dl>
          {e.notes && <p className="text-text-2">{e.notes}</p>}

          {e.summary && (
            <section className="grid grid-cols-2 gap-2 border-t border-[color:var(--border)] pt-3">
              <Fact label={t("mt.totalCost")} value={`${amount(e.summary.total_cost)} DT`} />
              <Fact label={t("mt.yearCost")} value={`${amount(e.summary.year_cost)} DT`} />
              <Fact label={t("mt.breakdowns")} value={String(e.summary.breakdowns)} />
              <Fact label={t("mt.daysStopped")} value={String(e.summary.days_stopped)} />
              {e.summary.cost_ratio !== null && <p className="col-span-2 text-text-2">{t("mt.ratio")} {e.summary.cost_ratio} %{e.summary.cost_ratio >= 50 && <> — <strong>{t("mt.replace")}</strong></>}</p>}
            </section>
          )}

          <section className="space-y-2 border-t border-[color:var(--border)] pt-3">
            <strong>{t("mt.plans")}</strong>
            {e.plans.length === 0 && <p className="text-text-3">{t("mt.noPlan")}</p>}
            {e.plans.map((p) => (
              <div key={p.id} className={`flex flex-wrap items-center gap-2 ${p.is_active ? "" : "opacity-60"}`}>
                <span className="flex-1">{p.name} — {t("mt.every")} {p.every} {t(`mt.unit.${p.unit}`)} · {p.is_active ? <>{t("mt.nextService")} <bdi>{p.next_date}</bdi></> : t("mt.paused")}</span>
                {manager && e.status === "active" && <Button size="sm" variant="ghost" disabled={act.isPending} onClick={() => act.mutate(() => mt.updatePlan(p.id, { is_active: !p.is_active }))}>{t(p.is_active ? "mt.pause" : "mt.resume")}</Button>}
              </div>
            ))}
            {manager && e.status === "active" && <PlanForm equipment={e.id} busy={act.isPending} onAdd={(input) => act.mutateAsync(() => mt.addPlan(e.id, input))} />}
          </section>

          {e.requests.length > 0 && <section className="space-y-2 border-t border-[color:var(--border)] pt-3">
            <strong>{t("mt.history")}</strong>
            {e.requests.map((r) => <RequestCard key={r.id} r={r} />)}
          </section>}

          {act.isError && <p role="alert" className="text-danger">{errorOf(act.error, t("docs.actionFailed"))}</p>}
          {mode === "retire" ? (
            <div className="space-y-2 border-t border-[color:var(--border)] pt-3">
              <p>{t("mt.retireHint")}</p>
              <div className="flex justify-end gap-2">
                <Button size="sm" variant="ghost" onClick={() => setMode("view")}>{t("common.cancel")}</Button>
                <Button size="sm" variant="destructive" loading={act.isPending} onClick={() => act.mutate(() => mt.retireEquipment(e.id))}>{t("mt.retire")}</Button>
              </div>
            </div>
          ) : e.status === "active" && (
            <div className="flex flex-wrap justify-end gap-2">
              {manager && <Button variant="ghost" onClick={() => { act.reset(); setMode("retire"); }}>{t("mt.retire")}</Button>}
              {manager && <Button variant="outline" onClick={() => setMode("edit")}>{t("common.edit")}</Button>}
              <Button onClick={() => setMode("report")}>{t("mt.report")}</Button>
            </div>
          )}
        </div>
      )}
    </Dialog>
  );
}

function Fact({ label, value }: { label: string; value: string }) {
  return <div><div className="text-xs text-text-3">{label}</div><strong><bdi>{value}</bdi></strong></div>;
}

function PlanForm({ busy, onAdd }: { equipment: number; busy: boolean; onAdd: (p: Omit<mt.Plan, "id" | "is_active">) => Promise<unknown> }) {
  const { t } = useI18n();
  const blank = { name: "", every: "6", unit: "month" as mt.Plan["unit"], next_date: "", remind_days: "7" };
  const [f, setF] = useState<typeof blank | null>(null);
  if (!f) return <Button size="sm" variant="outline" onClick={() => setF(blank)}>{t("mt.addPlan")}</Button>;
  return (
    <form className="space-y-2" onSubmit={(e) => {
      e.preventDefault();
      onAdd({ name: f.name, every: Number(f.every), unit: f.unit, next_date: f.next_date, remind_days: Number(f.remind_days) }).then(() => setF(null), () => undefined);
    }}>
      <Field label={t("mt.whatToDo")}><Input required maxLength={120} placeholder={t("mt.planExample")} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
      <div className="grid grid-cols-2 gap-2">
        <Field label={t("mt.everyLabel")}><Input required type="number" min="1" max="1000" value={f.every} onChange={(e) => setF({ ...f, every: e.target.value })} /></Field>
        <Field label={t("mt.unit")}><Select value={f.unit} onChange={(e) => setF({ ...f, unit: e.target.value as mt.Plan["unit"] })}>
          <option value="month">{t("mt.unit.month")}</option><option value="day">{t("mt.unit.day")}</option></Select></Field>
        <Field label={t("mt.firstDate")}><Input required type="date" value={f.next_date} onChange={(e) => setF({ ...f, next_date: e.target.value })} /></Field>
        <Field label={t("mt.remind")}><Input required type="number" min="0" max="180" value={f.remind_days} onChange={(e) => setF({ ...f, remind_days: e.target.value })} /></Field>
      </div>
      <div className="flex justify-end gap-2">
        <Button size="sm" type="button" variant="ghost" onClick={() => setF(null)}>{t("common.cancel")}</Button>
        <Button size="sm" type="submit" loading={busy}>{t("common.add")}</Button>
      </div>
    </form>
  );
}

export function EquipmentForm({ equipment, onClose }: { equipment?: mt.EquipmentDetail; onClose: () => void }) {
  const { t } = useI18n();
  const refresh = useRefresh();
  const options = useQuery({ queryKey: ["maintenance", "options"], queryFn: mt.maintenanceOptions });
  const [f, setF] = useState({
    name: equipment?.name ?? "", category: equipment?.category ?? "", serial_number: equipment?.serial_number ?? "", location: equipment?.location ?? "",
    fixed_asset: String(equipment?.fixed_asset ?? ""), employee: String(equipment?.employee ?? ""), supplier: String(equipment?.supplier ?? ""),
    purchase_date: equipment?.purchase_date ?? "", purchase_cost: equipment?.summary?.purchase_cost ?? "", warranty_until: equipment?.warranty_until ?? "", notes: equipment?.notes ?? "",
  });
  const set = (k: keyof typeof f) => (v: string) => setF((x) => ({ ...x, [k]: v }));
  // An accounting asset already knows its name, date and price.
  const pickAsset = (v: string) => {
    const a = options.data?.assets.find((x) => String(x.id) === v);
    setF((x) => ({ ...x, fixed_asset: v, ...(a && { name: x.name || a.name, category: x.category || a.category, purchase_date: x.purchase_date || (a.date ?? ""), purchase_cost: x.purchase_cost || a.cost }) }));
  };
  const save = useMutation({
    mutationFn: () => mt.saveEquipment(equipment?.id ?? null, {
      name: f.name, category: f.category, serial_number: f.serial_number, location: f.location, notes: f.notes,
      fixed_asset: Number(f.fixed_asset) || null, employee: Number(f.employee) || null, supplier: Number(f.supplier) || null,
      purchase_date: f.purchase_date || null, warranty_until: f.warranty_until || null, purchase_cost: f.purchase_cost === "" ? null : Number(f.purchase_cost),
    }),
    onSuccess: () => { refresh(); onClose(); },
  });
  const text = (k: "name" | "category" | "serial_number" | "location" | "notes", label: string, max: number) =>
    <Field label={t(label)}><Input required={k === "name"} maxLength={max} value={f[k]} onChange={(e) => set(k)(e.target.value)} /></Field>;

  return (
    <Dialog open onClose={onClose} title={equipment ? equipment.name : t("mt.addEquipment")}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <Pick label={t("mt.asset")} value={f.fixed_asset} onChange={pickAsset} items={options.data?.assets} />
        <div className="grid gap-3 sm:grid-cols-2">
          {text("name", "field.name", 120)}{text("category", "mt.category", 60)}
          {text("serial_number", "mt.serial", 80)}{text("location", "mt.location", 120)}
          <Pick label={t("mt.user")} value={f.employee} onChange={set("employee")} items={options.data?.employees} />
          <Pick label={t("mt.seller")} value={f.supplier} onChange={set("supplier")} items={options.data?.suppliers} />
          <Field label={t("mt.purchaseDate")}><Input type="date" value={f.purchase_date} onChange={(e) => set("purchase_date")(e.target.value)} /></Field>
          <Field label={t("mt.purchaseCost")}><Input type="number" min="0" step="0.001" value={f.purchase_cost} onChange={(e) => set("purchase_cost")(e.target.value)} /></Field>
          <Field label={t("mt.warranty")}><Input type="date" value={f.warranty_until} onChange={(e) => set("warranty_until")(e.target.value)} /></Field>
          {text("notes", "mt.notes", 2000)}
        </div>
        {save.isError && <p role="alert" className="text-sm text-danger">{errorOf(save.error, t("docs.actionFailed"))}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button type="submit" loading={save.isPending}>{t("common.save")}</Button>
        </div>
      </form>
    </Dialog>
  );
}
