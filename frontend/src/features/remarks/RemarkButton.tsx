import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { MessageSquareText, Plus } from "lucide-react";
import { listRemarks, type Remark, type Subject } from "@/api/activity";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { useSession } from "@/lib/session";
import { RemarkForm } from "./RemarkForm";
import { KIND_TONE, RemarkView, STATUS_TONE } from "./RemarkView";

/** Remarks about one record, from that record: read them and add one. */
export function RemarkButton({ type, id, name, compact }: { type: Subject; id: number; name: string; compact?: boolean }) {
  const { t, lang } = useI18n();
  const s = useSession();
  const [open, setOpen] = useState(false);
  const [view, setView] = useState<Remark | "new" | null>(null);
  const q = useQuery({ queryKey: ["remarks", type, id], queryFn: () => listRemarks({ subject_type: type, subject_id: id }), enabled: open });
  if (!s.feature("remarks") || !s.module("remarks")) return null;
  return (
    // In a clickable row, opening the remarks must not open the row.
    <span onClick={(e) => e.stopPropagation()}>
      <Button type="button" size={compact ? "icon" : "sm"} variant={compact ? "ghost" : "outline"} aria-label={t("rmk.button")} onClick={() => { setView(null); setOpen(true); }}>
        <MessageSquareText className="h-4 w-4" />{!compact && ` ${t("rmk.button")}`}
      </Button>
      <Dialog open={open} onClose={() => (view ? setView(null) : setOpen(false))} title={`${t("rmk.button")} — ${name}`} className="max-w-2xl">
        {view === "new" ? <RemarkForm subject={{ type, id, name }} onDone={() => setView(null)} /> : view ? <RemarkView key={view.id + view.status} remark={view} onChange={setView} /> : (
          <div className="space-y-3">
            <div className="flex justify-end"><Button size="sm" onClick={() => setView("new")}><Plus className="h-4 w-4" /> {t("rmk.new")}</Button></div>
            {(q.data ?? []).map((r) => (
              <button key={r.id} type="button" onClick={() => setView(r)} className="flex w-full items-center justify-between gap-3 rounded-lg bg-surface-2 p-3 text-start text-sm hover:bg-surface-3">
                <span className="min-w-0"><span className="block truncate font-medium">{r.title}</span><span className="text-xs text-text-3">{dayLabel(r.remark_date, lang)} · {r.author}</span></span>
                <span className="flex shrink-0 gap-1.5"><Badge tone={KIND_TONE[r.kind]}>{t(`act.kind.${r.kind}`)}</Badge><Badge tone={STATUS_TONE[r.status]}>{t(`act.remark_status.${r.status}`)}</Badge></span>
              </button>
            ))}
            {q.data?.length === 0 && <p className="py-6 text-center text-sm text-text-3">{t("rmk.empty")}</p>}
          </div>
        )}
      </Dialog>
    </span>
  );
}
