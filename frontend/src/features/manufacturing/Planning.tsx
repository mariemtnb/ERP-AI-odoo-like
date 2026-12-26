import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { listWorkOrders, type WorkOrder } from "@/api/manufacturing";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { dayLabel, isoDay, localeOf, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { Progress, WorkOrderDialog, WO_TONE } from "./WorkOrders";

const at = (iso: string, days = 0) => { const [y, m, d] = iso.split("-").map(Number); return new Date(y, m - 1, d + days); };
const monday = (iso: string) => { const d = at(iso); return isoDay(at(iso, -((d.getDay() + 6) % 7))); };

/** The workshop's week: each order on the days it is planned for. */
export function Planning() {
  const { t, lang } = useI18n();
  const [week, setWeek] = useState(monday(today()));
  const [open, setOpen] = useState<number | null>(null);
  const q = useQuery({ queryKey: ["work-orders"], queryFn: listWorkOrders });
  const days = Array.from({ length: 7 }, (_, i) => isoDay(at(week, i)));
  const alive = (q.data ?? []).filter((w) => w.status !== "cancelled");
  const span = (w: WorkOrder) => [w.planned_start ?? w.planned_end!, w.planned_end ?? w.planned_start!];
  const rows = alive.filter((w) => (w.planned_start || w.planned_end) && span(w)[0] <= days[6] && span(w)[1] >= days[0]).sort((a, b) => span(a)[0].localeCompare(span(b)[0]));
  const undated = alive.filter((w) => !w.planned_start && !w.planned_end && w.status !== "done");
  const place = (w: WorkOrder) => { const [a, b] = span(w); const from = Math.max(0, days.findIndex((d) => d >= a)); const to = b > days[6] ? 6 : days.lastIndexOf(b); return { gridColumn: `${from + 1} / ${Math.max(from, to) + 2}` }; };
  const card = (w: WorkOrder, style = {}) => (
    <button key={w.id} type="button" style={style} onClick={() => setOpen(w.id)} className="min-w-0 rounded-lg bg-surface-3 p-2.5 text-start text-xs shadow-1 hover:ring-1 hover:ring-accent">
      <span className="flex flex-wrap items-center gap-1.5"><strong className="truncate">{w.product_name}</strong><Badge tone={w.late ? "red" : WO_TONE[w.status]}>{w.late ? t("mfg.late") : t(`act.wo_status.${w.status}`)}</Badge></span>
      <span className="mt-1 block truncate text-text-3">{w.number} · {Number(w.quantity)}{w.workshop && ` · ${w.workshop}`}{w.employee_name && ` · ${w.employee_name}`}</span>
      <span className="mt-1.5 block"><Progress value={w.progress} /></span>
    </button>
  );
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center gap-2">
        <Button variant="outline" aria-label={t("per.previous")} onClick={() => setWeek(isoDay(at(week, -7)))}><ChevronLeft className="h-4 w-4 rtl:rotate-180" /></Button>
        <strong className="min-w-[14rem] text-center text-sm">{t("mfg.week").replace("{d}", dayLabel(week, lang))}</strong>
        <Button variant="outline" aria-label={t("per.next")} onClick={() => setWeek(isoDay(at(week, 7)))}><ChevronRight className="h-4 w-4 rtl:rotate-180" /></Button>
        <Button variant="ghost" onClick={() => setWeek(monday(today()))}>{t("mfg.week1")}</Button>
      </div>
      <div className="overflow-x-auto rounded-xl bg-surface p-3 shadow-2">
        <div className="grid min-w-[56rem] grid-cols-7 gap-2">
          {days.map((d) => <div key={d} className={`rounded-md py-1.5 text-center text-xs ${d === today() ? "bg-accent/15 font-semibold text-accent-strong" : "text-text-3"}`}>{at(d).toLocaleDateString(localeOf(lang), { weekday: "short", day: "numeric", month: "short" })}</div>)}
          {rows.map((w) => <div key={w.id} className="col-span-7 grid grid-cols-7 gap-2">{card(w, place(w))}</div>)}
          {!rows.length && <p className="col-span-7 py-8 text-center text-sm text-text-3">{t("mfg.nothing")}</p>}
        </div>
      </div>
      {undated.length > 0 && <section className="space-y-2"><h3 className="text-sm font-semibold">{t("mfg.noDate")}</h3><div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">{undated.map((w) => card(w))}</div></section>}
      <WorkOrderDialog open={open} onClose={() => setOpen(null)} onOpen={setOpen} />
    </div>
  );
}
