import { amount } from "@/lib/tnLabels";
import { useState, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { listProducts } from "@/api/catalog";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import * as mt from "@/api/maintenance";

export const errorOf = (e: unknown, fallback: string) => {
  const d = (e as any)?.response?.data;
  return d?.detail ?? (d && typeof d === "object" ? Object.values(d.errors ?? d).flat().filter((x) => typeof x === "string").join(" ") : "") ?? fallback;
};
export function Field({ label, children }: { label: string; children: ReactNode }) {
  return <label className="block text-xs text-text-3">{label}{children}</label>;
}
export function Pick({ value, onChange, items, label }: { value: string; onChange: (v: string) => void; items?: mt.Choice[]; label: string }) {
  const { t } = useI18n();
  return (
    <Field label={label}>
      <Select value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">{t("common.none")}</option>
        {(items ?? []).map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
      </Select>
    </Field>
  );
}
export const useRefresh = () => {
  const qc = useQueryClient();
  return () => { for (const key of ["maintenance", "products", "movements"]) qc.invalidateQueries({ queryKey: [key] }); };
};

/** Anyone: "this does not work". Managers may also ask for a one-off service. */
export function ReportDialog({ manager, equipment, onClose }: { manager: boolean; equipment?: number; onClose: () => void }) {
  const { t } = useI18n();
  const refresh = useRefresh();
  const list = useQuery({ queryKey: ["maintenance", "equipment", "equipment", ""], queryFn: () => mt.listEquipment({ status: "active" }) });
  const [f, setF] = useState({ equipment: equipment ? String(equipment) : "", kind: "breakdown", title: "", description: "", due_date: "", urgent: false, stopped: false });
  const set = (k: keyof typeof f, v: string | boolean) => setF((x) => ({ ...x, [k]: v }));
  const service = f.kind === "service";
  const save = useMutation({
    mutationFn: () => mt.reportRequest({ ...f, equipment: Number(f.equipment), stopped: f.stopped && !service, due_date: f.due_date || null }),
    onSuccess: () => { refresh(); onClose(); },
  });

  return (
    <Dialog open onClose={onClose} title={t("mt.report")}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <Field label={t("mt.equipment")}>
          <Select required value={f.equipment} onChange={(e) => set("equipment", e.target.value)}>
            <option value="">—</option>
            {(list.data ?? []).map((e) => <option key={e.id} value={e.id}>{e.name}{e.location && ` (${e.location})`}</option>)}
          </Select>
        </Field>
        {list.data?.length === 0 && <p className="text-sm text-text-2">{t("mt.noEquipmentHint")}</p>}
        {manager && (
          <Field label={t("mt.kind")}>
            <Select value={f.kind} onChange={(e) => set("kind", e.target.value)}>
              <option value="breakdown">{t("mt.kind.breakdown")}</option><option value="service">{t("mt.kind.service")}</option>
            </Select>
          </Field>
        )}
        <Field label={t(service ? "mt.whatToDo" : "mt.whatIsWrong")}><Input required maxLength={150} value={f.title} onChange={(e) => set("title", e.target.value)} /></Field>
        <Field label={t("mt.details")}><Input maxLength={2000} value={f.description} onChange={(e) => set("description", e.target.value)} /></Field>
        {service
          ? <Field label={t("mt.dueDate")}><Input type="date" value={f.due_date} onChange={(e) => set("due_date", e.target.value)} /></Field>
          : <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.stopped} onChange={(e) => set("stopped", e.target.checked)} />{t("mt.stopped")}</label>}
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.urgent} onChange={(e) => set("urgent", e.target.checked)} />{t("mt.urgent")}</label>
        {save.isError && <p role="alert" className="text-sm text-danger">{errorOf(save.error, t("docs.actionFailed"))}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button type="submit" loading={save.isPending}>{t("mt.send")}</Button>
        </div>
      </form>
    </Dialog>
  );
}

/** Follow one request: who does it, start, costs, finish. */
export function RequestDialog({ request, manager, onClose }: { request: mt.MaintenanceRequest; manager: boolean; onClose: () => void }) {
  const { t } = useI18n();
  const refresh = useRefresh();
  const [r, setR] = useState(request);
  const isOpen = r.status === "reported" || r.status === "in_progress";
  const options = useQuery({ queryKey: ["maintenance", "options"], queryFn: mt.maintenanceOptions, enabled: manager });
  const [who, setWho] = useState({ user: String(r.assigned_to ?? ""), supplier: String(r.supplier ?? ""), due: r.due_date ?? "" });
  const [resolution, setResolution] = useState("");
  const [cancelling, setCancelling] = useState(false);
  const act = useMutation({
    mutationFn: (fn: () => Promise<mt.MaintenanceRequest>) => fn(),
    onSuccess: (next) => { setR(next); setCancelling(false); refresh(); },
  });
  const changed = who.user !== String(r.assigned_to ?? "") || who.supplier !== String(r.supplier ?? "") || who.due !== (r.due_date ?? "");

  return (
    <Dialog open onClose={onClose} title={`${r.equipment_name} — ${r.title}`}>
      <div className="space-y-4 text-sm">
        <div className="flex flex-wrap items-center gap-2 text-text-2">
          <span>{r.number} · {t(`mt.kind.${r.kind}`)} · {t(`mt.st.${r.status}`)}</span>
          {r.under_warranty && isOpen && <Badge tone="green">{t("mt.underWarranty")}</Badge>}
        </div>
        {r.description && <p>{r.description}</p>}
        {r.resolution && <p>{t("mt.done")}: {r.resolution}</p>}

        {manager && isOpen && (
          <section className="space-y-2 border-t border-[color:var(--border)] pt-3">
            <div className="grid gap-3 sm:grid-cols-3">
              <Pick label={t("mt.assignee")} value={who.user} onChange={(v) => setWho({ ...who, user: v })} items={options.data?.users} />
              <Pick label={t("mt.repairer")} value={who.supplier} onChange={(v) => setWho({ ...who, supplier: v })} items={options.data?.suppliers} />
              <Field label={t("mt.dueDate")}><Input type="date" value={who.due} onChange={(e) => setWho({ ...who, due: e.target.value })} /></Field>
            </div>
            {changed && <div className="flex justify-end"><Button size="sm" variant="outline" disabled={act.isPending}
              onClick={() => act.mutate(() => mt.assignRequest(r.id, { user: Number(who.user) || null, supplier: Number(who.supplier) || null, due_date: who.due || null }))}>{t("common.save")}</Button></div>}
          </section>
        )}

        {manager && r.status !== "cancelled" && <Costs r={r} bills={options.data?.bills ?? []} busy={act.isPending} run={(fn) => act.mutateAsync(fn)} />}

        {act.isError && <p role="alert" className="text-danger">{errorOf(act.error, t("docs.actionFailed"))}</p>}
        {isOpen && (cancelling ? (
          <div className="space-y-2 border-t border-[color:var(--border)] pt-3">
            <p>{t(r.kind === "service" ? "mt.cancelService" : "mt.cancelBreakdown")}</p>
            <div className="flex justify-end gap-2">
              <Button size="sm" variant="ghost" onClick={() => setCancelling(false)}>{t("mt.keep")}</Button>
              <Button size="sm" variant="destructive" disabled={act.isPending} onClick={() => act.mutate(() => mt.moveRequest(r.id, "cancel"))}>{t("mt.cancelRequest")}</Button>
            </div>
          </div>
        ) : (
          <div className="space-y-2 border-t border-[color:var(--border)] pt-3">
            {r.can_work && <Field label={t("mt.whatWasDone")}><Input maxLength={2000} value={resolution} onChange={(e) => setResolution(e.target.value)} /></Field>}
            <div className="flex flex-wrap justify-end gap-2">
              {manager && <Button variant="ghost" onClick={() => { act.reset(); setCancelling(true); }}>{t("mt.cancelRequest")}</Button>}
              {r.can_work && r.status === "reported" && <Button variant="outline" disabled={act.isPending} onClick={() => act.mutate(() => mt.moveRequest(r.id, "start"))}>{t("mt.start")}</Button>}
              {r.can_work && <Button disabled={act.isPending} onClick={() => act.mutate(() => mt.moveRequest(r.id, "finish", { resolution }))}>{t("mt.finish")}</Button>}
            </div>
          </div>
        ))}
      </div>
    </Dialog>
  );
}

function Costs({ r, bills, busy, run }: { r: mt.MaintenanceRequest; bills: mt.Options["bills"]; busy: boolean; run: (fn: () => Promise<mt.MaintenanceRequest>) => Promise<unknown> }) {
  const { t } = useI18n();
  const blank = { label: "", amount: "", bill: "", product: "", quantity: "1" };
  const [kind, setKind] = useState<"bill" | "part" | "note" | null>(null);
  const [f, setF] = useState(blank);
  const products = useQuery({ queryKey: ["products", "all"], queryFn: () => listProducts({ page_size: 100, is_active: "true" }), enabled: kind === "part" });
  const ok = kind === "bill" ? !!f.bill && Number(f.amount) > 0 : kind === "part" ? !!f.product && Number(f.quantity) > 0 : !!f.label.trim() && Number(f.amount) > 0;
  const add = () => run(() => mt.addCost(r.id,
    kind === "bill" ? { vendor_bill: Number(f.bill), amount: Number(f.amount) }
      : kind === "part" ? { product: Number(f.product), quantity: Number(f.quantity) }
      : { label: f.label, amount: Number(f.amount) })).then(() => { setKind(null); setF(blank); }, () => undefined);

  return (
    <section className="space-y-2 border-t border-[color:var(--border)] pt-3">
      <div className="flex justify-between"><strong>{t("mt.costs")}</strong><strong>{amount(r.total_cost ?? 0)} DT</strong></div>
      {r.costs?.map((c) => (
        <div key={c.id} className="flex items-center gap-2">
          <span className="flex-1">{c.label}{c.product && <span className="text-text-3"> × {Number(c.quantity)}</span>}</span>
          <span>{amount(c.amount)}</span>
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => { void run(() => mt.removeCost(c.id)).catch(() => undefined); }}>{t("mt.remove")}</Button>
        </div>
      ))}
      {kind === null ? (
        <div className="flex flex-wrap gap-2">
          {(["bill", "part", "note"] as const).map((k) => <Button key={k} size="sm" variant="outline" onClick={() => setKind(k)}>{t(`mt.add.${k}`)}</Button>)}
        </div>
      ) : (
        <div className="space-y-2">
          <p className="text-xs text-text-3">{t(`mt.addHint.${kind}`)}</p>
          <div className="flex flex-wrap items-end gap-2">
            {kind === "bill" && <Select aria-label={t("mt.add.bill")} value={f.bill} onChange={(e) => setF({ ...f, bill: e.target.value, amount: String(bills.find((b) => String(b.id) === e.target.value)?.left ?? "") })}>
              <option value="">—</option>{bills.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>}
            {kind === "part" && <Select aria-label={t("mt.add.part")} value={f.product} onChange={(e) => setF({ ...f, product: e.target.value })}>
              <option value="">—</option>{products.data?.results.map((p) => <option key={p.id} value={p.id}>{p.name} ({Number(p.quantity_in_stock)})</option>)}
            </Select>}
            {kind === "note" && <Input className="min-w-[10rem] flex-1" maxLength={200} placeholder={t("mt.costLabel")} aria-label={t("mt.costLabel")} value={f.label} onChange={(e) => setF({ ...f, label: e.target.value })} />}
            {kind === "part"
              ? <Input type="number" className="w-28" min="0.001" step="0.001" aria-label={t("inv.quantity")} value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} />
              : <Input type="number" className="w-36" min="0.001" step="0.001" placeholder={t("mt.amount")} aria-label={t("mt.amount")} value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} />}
            <Button size="sm" variant="ghost" onClick={() => { setKind(null); setF(blank); }}>{t("common.cancel")}</Button>
            <Button size="sm" disabled={!ok || busy} onClick={add}>{t("common.add")}</Button>
          </div>
        </div>
      )}
    </section>
  );
}
