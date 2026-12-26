import { amount } from "@/lib/tnLabels";
import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Wrench } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { PageHead } from "@/components/ui/page-head";
import { Segmented } from "@/components/ui/segmented";
import { TableSkeleton } from "@/components/ui/skeleton";
import { useAuth } from "@/features/auth/AuthContext";
import { EquipmentDialog, EquipmentForm } from "@/features/maintenance/EquipmentDialog";
import { ReportDialog, RequestDialog } from "@/features/maintenance/RequestDialog";
import { useCardFilter } from "@/components/ui/filter-bar";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import * as mt from "@/api/maintenance";

type Tab = "open" | "mine" | "equipment" | "closed" | "retired";
export const STATUS_TONE: Record<mt.MaintenanceRequest["status"], string> = { reported: "amber", in_progress: "manager", done: "green", cancelled: "neutral" };

/** Breakdowns, planned services and the equipment they are about. */
export default function MaintenancePage() {
  const { t } = useI18n();
  const manager = useAuth().user!.role !== "employee";
  const [tab, setTab] = useState<Tab>("open");
  const [open, setOpen] = useState<{ request?: number; equipment?: number; report?: boolean; add?: boolean }>({});
  const onEquipment = tab === "equipment" || tab === "retired";
  const requestsQ = useQuery({
    queryKey: ["maintenance", "requests", tab], enabled: !onEquipment,
    queryFn: () => mt.listRequests({ status: tab === "closed" ? "closed" : "open", ...(tab === "mine" && { mine: 1 as const }) }),
  });
  const equipmentQ = useQuery({
    queryKey: ["maintenance", "equipment", tab], enabled: onEquipment,
    queryFn: () => mt.listEquipment({ status: tab === "retired" ? "retired" : "active" }),
  });
  const requests = useCardFilter(requestsQ.data, (r) => [r.title, r.number, r.equipment_name, r.description, r.assigned_to_email, r.supplier_name], [
    { key: "equipment", label: t("mt.equipment"), get: (r) => r.equipment_name },
    { key: "kind", label: t("flt.kind"), get: (r) => r.kind, name: (v) => t(`mt.kind.${v}`) },
    { key: "status", label: t("common.status"), get: (r) => r.status, name: (v) => t(`mt.st.${v}`) },
  ]);
  const equipment = useCardFilter(equipmentQ.data, (e) => [e.name, e.number, e.serial_number, e.category, e.location, e.employee_name], [
    { key: "category", label: t("field.category"), get: (e) => e.category },
    { key: "location", label: t("mt.location"), get: (e) => e.location },
    { key: "state", label: t("common.status"), get: (e) => (e.is_down ? "down" : "working"), name: (v) => t(`mt.${v}`) },
  ]);
  const q = onEquipment ? equipmentQ : requestsQ;
  const tabs: Tab[] = ["open", "mine", "equipment", "closed", "retired"];
  const close = () => setOpen({});
  const request = requestsQ.data?.find((r) => r.id === open.request);

  return (
    <div className="space-y-4">
      <PageHead title={t("nav.maintenance")} sub={t("mt.sub")}>
        <div className="flex flex-wrap gap-2">
          {manager && <Button variant="outline" onClick={() => setOpen({ add: true })}>{t("mt.addEquipment")}</Button>}
          <Button onClick={() => setOpen({ report: true })}>{t("mt.report")}</Button>
        </div>
      </PageHead>
      <div className="overflow-x-auto whitespace-nowrap">
        <Segmented id="maintenance" value={tab} onChange={setTab} options={tabs.map((v) => ({ value: v, label: t(`mt.tab.${v}`) }))} />
      </div>
      {onEquipment ? equipment.bar : requests.bar}

      {q.isLoading ? <TableSkeleton rows={4} />
        : q.isError ? <p className="text-sm text-danger">{t("docs.actionFailed")}</p>
        : q.data?.length === 0 ? <EmptyState icon={Wrench} title={t(onEquipment ? "mt.noEquipment" : "mt.noRequest")} hint={t(onEquipment ? "mt.noEquipmentHint" : "mt.noRequestHint")} />
        : onEquipment ? (
          <div className="grid gap-3 md:grid-cols-2">
            {equipment.rows.map((e) => (
              <button key={e.id} type="button" className="text-start" onClick={() => setOpen({ equipment: e.id })}>
                <Card className="h-full">
                  <CardContent className="space-y-1 p-4 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                      <strong className="flex-1">{e.name}</strong>
                      {e.status === "active" && <Badge tone={e.is_down ? "red" : "green"}>{t(e.is_down ? "mt.down" : "mt.working")}</Badge>}
                    </div>
                    <div className="text-text-2">{[e.category, e.location, e.employee_name].filter(Boolean).join(" · ") || "—"}</div>
                    <div className="text-xs text-text-3">
                      {e.number}{e.next_service && <> · {t("mt.nextService")} <bdi>{e.next_service}</bdi></>}{e.under_warranty && <> · {t("mt.warrantyUntil")} <bdi>{e.warranty_until}</bdi></>}
                    </div>
                  </CardContent>
                </Card>
              </button>
            ))}
          </div>
        ) : (
          <div className="space-y-3">
            {requests.rows.map((r) => <RequestCard key={r.id} r={r} onOpen={() => setOpen({ request: r.id })} />)}
          </div>
        )}

      {request && <RequestDialog key={request.id} request={request} manager={manager} onClose={close} />}
      {open.equipment && <EquipmentDialog id={open.equipment} manager={manager} onClose={close} />}
      {open.report && <ReportDialog manager={manager} onClose={close} />}
      {open.add && <EquipmentForm onClose={close} />}
    </div>
  );
}

export function RequestCard({ r, onOpen }: { r: mt.MaintenanceRequest; onOpen?: () => void }) {
  const { t, lang } = useI18n();
  return (
    <Card>
      <CardContent className="flex flex-wrap items-center gap-3 p-4 text-sm">
        <div className="min-w-[14rem] flex-1 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <strong>{r.equipment_name} — {r.title}</strong>
            <Badge tone={STATUS_TONE[r.status]}>{t(`mt.st.${r.status}`)}</Badge>
            {r.urgent && <Badge tone="red">{t("mt.urgent")}</Badge>}
            {r.stopped && r.status !== "done" && r.status !== "cancelled" && <Badge tone="red">{t("mt.down")}</Badge>}
            {r.is_late && <Badge tone="red">{t("mt.late")}</Badge>}
          </div>
          <div className="text-text-2">
            {t(`mt.kind.${r.kind}`)}{r.due_date && <> · {t("mt.for")} <bdi>{r.due_date}</bdi></>}
            {(r.assigned_to_email || r.supplier_name) && <> · {[r.assigned_to_email, r.supplier_name].filter(Boolean).join(", ")}</>}
          </div>
          <div className="text-xs text-text-3">
            <bdi>{r.number}</bdi> · <bdi>{dayLabel(r.created_at, lang)}</bdi>{r.reported_by_email && <> · <bdi>{r.reported_by_email}</bdi></>}
            {!!r.total_cost && <> · {t("mt.cost")} <bdi>{amount(r.total_cost)} DT</bdi></>}
          </div>
          {r.resolution && <div className="text-text-2">{r.resolution}</div>}
        </div>
        {onOpen && <Button size="sm" variant="outline" onClick={onOpen}>{t("mt.open")}</Button>}
      </CardContent>
    </Card>
  );
}
