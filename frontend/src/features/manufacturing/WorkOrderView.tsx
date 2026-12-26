import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Printer } from "lucide-react";
import { getWorkOrder, planOptions, produce, toggleStep, workOrderAction, type WorkOrderDetail } from "@/api/manufacturing";
import { saveFile } from "@/api/payAutomation";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { RemarkButton } from "@/features/remarks/RemarkButton";
import { apiError } from "@/lib/apiError";
import { dayLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { amount, formatTnd } from "@/lib/tnLabels";
import { PlanForm } from "./PlanForm";
import { Progress, WO_TONE } from "./WorkOrders";

/** One work order: its plan, materials, steps, what was made, and what it cost. */
export function WorkOrderView({ id }: { id: number }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["work-order", id], queryFn: () => getWorkOrder(id) });
  const [panel, setPanel] = useState<"plan" | "produce" | null>(null);
  const [fileError, setFileError] = useState("");
  const done = (w: WorkOrderDetail) => { qc.setQueryData(["work-order", id], w); for (const k of ["work-orders", "needs", "products", "activity"]) qc.invalidateQueries({ queryKey: [k] }); setPanel(null); };
  const act = useMutation({ mutationFn: (a: "start" | "complete" | "cancel" | "close") => workOrderAction(id, a), onSuccess: done });
  const step = useMutation({ mutationFn: (i: number) => toggleStep(id, i), onSuccess: (w) => { const p = panel; done(w); setPanel(p); } });
  if (!q.data) return q.error ? <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p> : <TableSkeleton rows={4} />;
  const w = q.data;
  const open = w.status === "draft" || w.status === "in_progress";
  const started = Number(w.produced_qty) + Number(w.scrap_qty) > 0;
  const error = act.error || step.error;
  if (panel === "plan") return <PlanForm order={w} onDone={done} />;
  return (
    <div className="space-y-5 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2"><strong className="text-base">{w.number} — {w.product_name}</strong><Badge tone={WO_TONE[w.status]}>{t(`act.wo_status.${w.status}`)}</Badge>
          {w.late && <Badge tone="red">{t("mfg.late")}</Badge>}{w.priority !== "normal" && <Badge tone={w.priority === "high" ? "red" : "neutral"}>{t(`act.priority.${w.priority}`)}</Badge>}</div>
        <div className="flex flex-wrap items-center gap-2"><RemarkButton type="work_order" id={w.id} name={w.number} /><PrintLangSelect />
          <Button size="sm" variant="outline" onClick={() => saveFile(`/work-orders/${id}/pdf`, `${w.number}.pdf`).then(() => setFileError("")).catch((e) => setFileError(e.message || t("common.requestFailed")))}><Printer className="h-4 w-4" /> {t("mfg.print")}</Button></div>
      </div>
      <dl className="grid grid-cols-2 gap-3 rounded-lg bg-surface-2 p-4 sm:grid-cols-4">
        {([["mfg.progress", <Progress value={w.progress} />], ["docs.qty", `${Number(w.produced_qty)} / ${Number(w.quantity)}`], ["mfg.start_date", w.planned_start ? dayLabel(w.planned_start, lang) : "—"], ["mfg.end_date", w.planned_end ? dayLabel(w.planned_end, lang) : "—"],
          ["mfg.workshop", w.workshop || "—"], ["mfg.machine", w.equipment_name ?? "—"], ["mfg.person", w.employee_name ?? "—"], ["mfg.scrap", Number(w.scrap_qty)]] as const).map(([k, v]) => (
          <div key={k}><dt className="text-xs text-text-3">{t(k)}</dt><dd className="mt-0.5 font-medium">{v}</dd></div>
        ))}
        {w.notes && <div className="col-span-full"><dt className="text-xs text-text-3">{t("mfg.notes")}</dt><dd className="mt-0.5">{w.notes}</dd></div>}
      </dl>
      {(error || fileError) && <p role="alert" className="text-danger">{fileError || apiError(error, t("docs.actionFailed"))}</p>}
      {open && panel !== "produce" && (
        <div className="flex flex-wrap gap-2">
          <Button size="sm" onClick={() => setPanel("produce")}>{t("mfg.record")}</Button>
          {w.status === "draft" && <Button size="sm" variant="outline" onClick={() => act.mutate("start")}>{t("mfg.start")}</Button>}
          <Button size="sm" variant="outline" disabled={act.isPending} onClick={() => { if (window.confirm(t("mfg.confirmFinish").replace("{n}", String(w.remaining)))) act.mutate("complete"); }}>{t("mfg.finish")}</Button>
          <Button size="sm" variant="ghost" onClick={() => setPanel("plan")}>{t("mfg.edit")}</Button>
          {started ? <Button size="sm" variant="ghost" onClick={() => { if (window.confirm(t("mfg.confirmClose"))) act.mutate("close"); }}>{t("mfg.close")}</Button>
            : <Button size="sm" variant="ghost" onClick={() => act.mutate("cancel")}>{t("mfg.cancelOrder")}</Button>}
        </div>
      )}
      {panel === "produce" && <ProduceForm order={w} onDone={done} onCancel={() => setPanel(null)} />}
      {w.steps.length > 0 && (
        <section className="space-y-2"><h3 className="font-semibold">{t("mfg.steps")}</h3>
          {w.steps.map((s, i) => (
            <label key={i} className="flex items-center gap-3 rounded-lg bg-surface-2 px-3 py-2">
              <input type="checkbox" checked={!!s.done_at} disabled={!open || step.isPending} onChange={() => step.mutate(i)} />
              <span className="flex-1">{s.name}{s.minutes ? <span className="ms-2 text-xs text-text-3">{s.minutes} min</span> : null}</span>
              {s.done_at && <span className="text-xs text-text-3">{t("mfg.stepBy")} {s.done_by} · {dayLabel(s.done_at.slice(0, 10), lang)}</span>}
            </label>
          ))}
        </section>
      )}
      <section className="space-y-2"><h3 className="font-semibold">{t("mfg.materials")}</h3>
        <Table filter={false}><THead><tr><Th>{t("field.product")}</Th><Th className="text-end">{t("mfg.required")}</Th><Th className="text-end">{t("pr.stock")}</Th></tr></THead>
          <TBody>{w.requirements.map((r) => <tr key={r.component}><Td>{r.name} <span className="text-xs text-text-3">{r.sku}</span></Td><Td className="text-end tnum">{r.required}</Td><Td className={`text-end tnum ${open && !started && r.in_stock < r.required ? "text-danger" : ""}`}>{r.in_stock}</Td></tr>)}</TBody></Table>
      </section>
      {w.logs.length > 0 && (
        <section className="space-y-2"><h3 className="font-semibold">{t("mfg.logs")}</h3>
          <Table filter={false}><THead><tr><Th>{t("rmk.date")}</Th><Th>{t("mfg.person")}</Th><Th className="text-end">{t("mfg.good")}</Th><Th className="text-end">{t("mfg.scrap")}</Th><Th className="text-end">{t("mfg.hours")}</Th><Th className="text-end">{t("mfg.material")}</Th><Th className="text-end">{t("mfg.labour")}</Th><Th className="text-end">{t("mfg.overhead")}</Th><Th className="text-end">{t("mfg.totalCost")}</Th></tr></THead>
            <TBody>{w.logs.map((l) => <tr key={l.id}><Td className="whitespace-nowrap">{dayLabel(l.log_date, lang)}{l.note && <div className="text-xs text-text-3">{l.note}</div>}</Td><Td>{l.employee_name ?? "—"}</Td><Td className="text-end">{Number(l.good_qty)}</Td><Td className="text-end">{Number(l.scrap_qty)}</Td><Td className="text-end">{Number(l.hours)}</Td>
              {[l.material_cost, l.labour_cost, l.overhead_cost, l.total_cost].map((n, i) => <Td key={i} className="whitespace-nowrap text-end tnum">{amount(n)}</Td>)}</tr>)}</TBody></Table>
        </section>
      )}
      <div className="flex flex-wrap gap-x-6 gap-y-1 text-text-2">
        {started && <span>{t("mfg.totalCost")} : <strong className="text-text">{formatTnd(w.costs.total)}</strong></span>}
        {started && w.costs.unit != null && <span>{t("mfg.unitCost")} : <strong className="text-text">{formatTnd(w.costs.unit)}</strong></span>}
        {w.standard?.unit != null && <span>{t("mfg.standard")} : <strong className="text-text">{formatTnd(w.standard.unit)}</strong></span>}
      </div>
    </div>
  );
}

function ProduceForm({ order: w, onDone, onCancel }: { order: WorkOrderDetail; onDone: (w: WorkOrderDetail) => void; onCancel: () => void }) {
  const { t } = useI18n();
  const people = useQuery({ queryKey: ["plan-options"], queryFn: planOptions });
  const [f, setF] = useState({ log_date: today(), good_qty: String(w.remaining), scrap_qty: "0", hours: "", labour_cost: "", overhead_cost: "", employee: String(w.employee ?? ""), note: "" });
  const units = (Number(f.good_qty) || 0) + (Number(f.scrap_qty) || 0);
  const planned = (n?: number) => (w.standard && n !== undefined ? t("mfg.planned").replace("{n}", amount(n * units)) : undefined);
  const save = useMutation({
    mutationFn: () => produce(w.id, {
      log_date: f.log_date, good_qty: Number(f.good_qty), scrap_qty: Number(f.scrap_qty) || 0, hours: Number(f.hours) || 0, employee: Number(f.employee) || null, note: f.note,
      // Left empty, the planned cost is used.
      ...(f.labour_cost !== "" ? { labour_cost: Number(f.labour_cost) } : {}), ...(f.overhead_cost !== "" ? { overhead_cost: Number(f.overhead_cost) } : {}),
    }),
    onSuccess: onDone,
  });
  const num = (k: "good_qty" | "scrap_qty" | "hours" | "labour_cost" | "overhead_cost", label: string, placeholder?: string) => (
    <div className="space-y-1.5"><Label htmlFor={`pd-${k}`}>{label}</Label><Input id={`pd-${k}`} type="number" min={0} step="0.001" placeholder={placeholder} required={k === "good_qty"} value={f[k]} onChange={(e) => setF((x) => ({ ...x, [k]: e.target.value }))} /></div>
  );
  return (
    <form className="space-y-4 rounded-lg bg-surface-2 p-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-4">
        <div className="space-y-1.5"><Label htmlFor="pd-date">{t("rmk.date")}</Label><Input id="pd-date" type="date" required max={today()} value={f.log_date} onChange={(e) => setF((x) => ({ ...x, log_date: e.target.value }))} /></div>
        {num("good_qty", t("mfg.good"))}{num("scrap_qty", t("mfg.scrap"))}{num("hours", t("mfg.hours"))}
        {num("labour_cost", t("mfg.labour"), planned(w.standard?.labour))}{num("overhead_cost", t("mfg.overhead"), planned(w.standard?.overhead))}
        <div className="space-y-1.5"><Label htmlFor="pd-who">{t("mfg.person")}</Label><Select id="pd-who" value={f.employee} onChange={(e) => setF((x) => ({ ...x, employee: e.target.value }))}><option value="">—</option>{(people.data?.employees ?? []).map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="pd-note">{t("pr.note")}</Label><Input id="pd-note" maxLength={255} value={f.note} onChange={(e) => setF((x) => ({ ...x, note: e.target.value }))} /></div>
      </div>
      {save.error && <p role="alert" className="text-danger">{apiError(save.error, t("docs.actionFailed"))}</p>}
      <div className="flex justify-end gap-2"><Button type="button" size="sm" variant="ghost" onClick={onCancel}>{t("common.cancel")}</Button><Button type="submit" size="sm" loading={save.isPending} disabled={units <= 0}>{t("mfg.record")}</Button></div>
    </form>
  );
}
