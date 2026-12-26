import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { listBoms, planOptions, saveWorkOrder, type WorkOrderDetail } from "@/api/manufacturing";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

/** What to make, how many, when, where and by whom. */
export function PlanForm({ order, onDone }: { order?: WorkOrderDetail; onDone: (w: WorkOrderDetail) => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const boms = useQuery({ queryKey: ["boms"], queryFn: listBoms, enabled: !order });
  const options = useQuery({ queryKey: ["plan-options"], queryFn: planOptions });
  const [f, setF] = useState({
    bom: "", quantity: order ? String(Number(order.quantity)) : "", planned_start: order?.planned_start ?? "", planned_end: order?.planned_end ?? "", priority: order?.priority ?? "normal",
    workshop: order?.workshop ?? "", equipment: String(order?.equipment ?? ""), employee: String(order?.employee ?? ""), notes: order?.notes ?? "",
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const bom = boms.data?.find((b) => b.id === Number(f.bom));
  const save = useMutation({
    mutationFn: () => saveWorkOrder(order?.id ?? null, {
      ...(order ? {} : { bom: Number(f.bom) }), quantity: Number(f.quantity), planned_start: f.planned_start || null, planned_end: f.planned_end || null, priority: f.priority,
      workshop: f.workshop, equipment: Number(f.equipment) || null, employee: Number(f.employee) || null, notes: f.notes,
    }),
    onSuccess: (w) => { qc.invalidateQueries({ queryKey: ["work-orders"] }); qc.invalidateQueries({ queryKey: ["needs"] }); qc.setQueryData(["work-order", w.id], w); onDone(w); },
  });
  const field = (k: "planned_start" | "planned_end" | "workshop" | "quantity", label: string, props = {}) => (
    <div className="space-y-1.5"><Label htmlFor={`wo-${k}`}>{label}</Label><Input id={`wo-${k}`} value={f[k]} onChange={set(k)} {...props} /></div>
  );
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-2">
        {order ? <p className="self-end pb-2 text-sm font-medium">{order.product_name}</p> : (
          <div className="space-y-1.5"><Label htmlFor="wo-bom">{t("mfg.bomLabel")}</Label>
            <Select id="wo-bom" required value={f.bom} onChange={set("bom")}><option value="">{t("mfg.selectBom")}</option>
              {(boms.data ?? []).filter((b) => b.is_active).map((b) => <option key={b.id} value={b.id}>{b.product_name}</option>)}</Select></div>
        )}
        {field("quantity", t("mfg.qtyToProduce"), { type: "number", required: true, min: 0.001, step: "0.001" })}
        {field("planned_start", t("mfg.start_date"), { type: "date" })}
        {field("planned_end", t("mfg.end_date"), { type: "date", min: f.planned_start || undefined })}
        {field("workshop", t("mfg.workshop"), { maxLength: 80 })}
        <div className="space-y-1.5"><Label htmlFor="wo-prio">{t("rmk.priority")}</Label>
          <Select id="wo-prio" value={f.priority} onChange={set("priority")}>{["low", "normal", "high"].map((p) => <option key={p} value={p}>{t(`act.priority.${p}`)}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="wo-machine">{t("mfg.machine")}</Label>
          <Select id="wo-machine" value={f.equipment} onChange={set("equipment")}><option value="">—</option>{(options.data?.equipment ?? []).map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="wo-person">{t("mfg.person")}</Label>
          <Select id="wo-person" value={f.employee} onChange={set("employee")}><option value="">—</option>{(options.data?.employees ?? []).map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</Select></div>
      </div>
      <div className="space-y-1.5"><Label htmlFor="wo-notes">{t("mfg.notes")}</Label><Input id="wo-notes" maxLength={500} value={f.notes} onChange={set("notes")} /></div>
      {bom?.cost.unit != null && <p className="text-sm text-text-2">{t("mfg.standard")} : <strong>{formatTnd(bom.cost.unit)}</strong>{Number(f.quantity) > 0 && <> · {t("mfg.totalCost")} : <strong>{formatTnd(bom.cost.unit * Number(f.quantity))}</strong></>}</p>}
      {save.error && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("mfg.createWOError"))}</p>}
      <div className="flex justify-end"><Button type="submit" loading={save.isPending}>{t(order ? "mfg.save" : "mfg.createWO")}</Button></div>
    </form>
  );
}
