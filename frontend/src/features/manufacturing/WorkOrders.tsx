import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Factory, Plus } from "lucide-react";
import { listWorkOrders, type WorkOrder } from "@/api/manufacturing";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { RemarkButton } from "@/features/remarks/RemarkButton";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { PlanForm } from "./PlanForm";
import { WorkOrderView } from "./WorkOrderView";

export const WO_TONE: Record<WorkOrder["status"], string> = { draft: "neutral", in_progress: "amber", done: "green", cancelled: "red" };
const PRIORITY = { high: 0, normal: 1, low: 2 };

export function Progress({ value }: { value: number }) {
  return <span className="flex items-center gap-2"><span className="h-1.5 w-20 overflow-hidden rounded-full bg-surface-3"><span className="block h-full rounded-full" style={{ width: `${value}%`, background: "var(--emerald-500)" }} /></span><span className="tnum whitespace-nowrap text-xs text-text-3">{value} %</span></span>;
}

export function WorkOrders() {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["work-orders"], queryFn: listWorkOrders });
  const [open, setOpen] = useState<number | "new" | null>(null);
  const list = useListFilter(q.data, {
    q: (w, v) => matchesText(v, w.number, w.product_name, w.workshop, w.employee_name, w.equipment_name),
    status: (w, v) => (v === "late" ? w.late : w.status === v),
    workshop: (w, v) => w.workshop === v,
  });
  // Open orders first, urgent ones on top.
  const done = (w: WorkOrder) => (w.status === "done" || w.status === "cancelled" ? 1 : 0);
  const rows = [...list.rows].sort((a, b) => done(a) - done(b) || (done(a) ? b.id - a.id : PRIORITY[a.priority] - PRIORITY[b.priority] || (a.planned_end ?? "9").localeCompare(b.planned_end ?? "9")));
  const add = <Button onClick={() => setOpen("new")}><Plus className="h-4 w-4" /> {t("mfg.new")}</Button>;
  if (q.isLoading) return <TableSkeleton rows={5} />;
  return (
    <>
      <FilterBar {...list.bar} defs={[
        { key: "q", type: "search", label: t("flt.search") },
        { key: "status", type: "select", label: t("common.status"), options: [...["draft", "in_progress", "done", "cancelled"].map((v) => ({ value: v, label: t(`act.wo_status.${v}`) })), { value: "late", label: t("mfg.late") }] },
        { key: "workshop", type: "select", label: t("mfg.workshop"), options: optionsOf(q.data, (w) => w.workshop) },
      ]}>{add}</FilterBar>
      {!q.data?.length ? <EmptyState icon={Factory} title={t("mfg.noWO")} action={add} /> : (
        <Table filter={false}>
          <THead><tr><Th>{t("mfg.col.wo")}</Th><Th>{t("field.product")}</Th><Th className="text-end">{t("docs.qty")}</Th><Th>{t("mfg.progress")}</Th><Th>{t("mfg.start_date")}</Th><Th>{t("mfg.end_date")}</Th><Th>{t("mfg.workshop")}</Th><Th>{t("mfg.person")}</Th><Th>{t("common.status")}</Th><Th /></tr></THead>
          <TBody>{rows.map((w) => (
            <tr key={w.id} className="cursor-pointer" onClick={() => setOpen(w.id)}>
              <Td className="whitespace-nowrap"><button type="button" className="font-medium hover:underline">{w.number}</button>{w.priority === "high" && <Badge tone="red" className="ms-2">{t("act.priority.high")}</Badge>}</Td>
              <Td>{w.product_name}</Td><Td className="text-end tnum">{Number(w.quantity)}</Td><Td><Progress value={w.progress} /></Td>
              <Td className="whitespace-nowrap">{w.planned_start ? dayLabel(w.planned_start, lang) : "—"}</Td>
              <Td className="whitespace-nowrap">{w.planned_end ? dayLabel(w.planned_end, lang) : "—"}{w.late && <Badge tone="red" className="ms-2">{t("mfg.late")}</Badge>}</Td>
              <Td>{w.workshop || "—"}</Td><Td>{w.employee_name ?? "—"}</Td>
              <Td><Badge tone={WO_TONE[w.status]}>{t(`act.wo_status.${w.status}`)}</Badge></Td>
              <Td><RemarkButton compact type="work_order" id={w.id} name={w.number} /></Td>
            </tr>))}</TBody>
        </Table>
      )}
      <WorkOrderDialog open={open} onClose={() => setOpen(null)} onOpen={setOpen} />
    </>
  );
}

export function WorkOrderDialog({ open, onClose, onOpen }: { open: number | "new" | null; onClose: () => void; onOpen: (id: number) => void }) {
  const { t } = useI18n();
  return (
    <Dialog open={open !== null} onClose={onClose} title={open === "new" ? t("mfg.new") : t("mfg.col.wo")} className="max-w-4xl">
      {open === "new" ? <PlanForm onDone={(w) => onOpen(w.id)} /> : open !== null && <WorkOrderView key={open} id={open} />}
    </Dialog>
  );
}
