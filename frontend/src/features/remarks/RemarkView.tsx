import { useState } from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { deleteRemark, setRemarkStatus, type Remark, type RemarkStatus } from "@/api/activity";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { apiError } from "@/lib/apiError";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { RemarkForm } from "./RemarkForm";

export const STATUS_TONE: Record<RemarkStatus, string> = { open: "amber", in_progress: "sky", resolved: "green" };
export const KIND_TONE: Record<string, string> = { complaint: "red", suggestion: "violet", praise: "green", report: "sky", remark: "neutral" };

/** One remark: read it, answer it, change it. */
export function RemarkView({ remark: r, onChange }: { remark: Remark; onChange: (r: Remark | null) => void }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [answer, setAnswer] = useState(r.resolution);
  const [answering, setAnswering] = useState(false);
  const [editing, setEditing] = useState(false);
  const done = (x: Remark | null) => { qc.invalidateQueries({ queryKey: ["remarks"] }); setAnswering(false); onChange(x); };
  const status = useMutation({ mutationFn: (s: RemarkStatus) => setRemarkStatus(r.id, s, answer), onSuccess: done });
  const remove = useMutation({ mutationFn: () => deleteRemark(r.id), onSuccess: () => done(null) });
  const error = status.error || remove.error;
  if (editing) return <RemarkForm remark={r} onDone={() => onChange(null)} />;
  return (
    <div className="space-y-4 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Badge tone={KIND_TONE[r.kind]}>{t(`act.kind.${r.kind}`)}</Badge><Badge tone={STATUS_TONE[r.status]}>{t(`act.remark_status.${r.status}`)}</Badge>
        {r.priority !== "normal" && <Badge tone={r.priority === "high" ? "red" : "neutral"}>{t("rmk.priority")} : {t(`act.priority.${r.priority}`)}</Badge>}
        {r.late && <Badge tone="red">{t("rmk.late")}</Badge>}
      </div>
      <p className="text-text-2">{t(`act.subject.${r.subject_type}`)} : <strong className="text-text">{r.subject_name}</strong></p>
      <div><p className="text-base font-semibold">{r.title}</p>{r.body && <p className="mt-1 whitespace-pre-wrap text-text-2">{r.body}</p>}</div>
      <p className="text-xs text-text-3">{t("rmk.author")} {r.author ?? "—"} · {dayLabel(r.remark_date, lang)}{r.due_date && ` · ${t("rmk.due")} ${dayLabel(r.due_date, lang)}`}{r.assignee && ` · ${t("rmk.assign")} ${r.assignee}`}</p>
      {r.status === "resolved" && <div className="rounded-lg bg-surface-2 p-3"><p className="text-xs text-text-3">{t("rmk.answer")} · {dayLabel(r.resolved_at, lang)}</p><p className="mt-1 whitespace-pre-wrap">{r.resolution}</p></div>}
      {answering && (
        <div className="space-y-1.5"><Label htmlFor="rm-answer">{t("rmk.answer")}</Label>
          <textarea id="rm-answer" autoFocus rows={3} maxLength={2000} value={answer} onChange={(e) => setAnswer(e.target.value)} className="w-full rounded-md bg-surface-2 px-3.5 py-2.5 text-sm text-text" /></div>
      )}
      {error && <p role="alert" className="text-danger">{apiError(error, t("common.requestFailed"))}</p>}
      <div className="flex flex-wrap justify-end gap-2">
        {r.can_edit && <Button size="sm" variant="ghost" onClick={() => { if (window.confirm(t("rmk.confirmDelete").replace("{n}", r.number))) remove.mutate(); }}>{t("rmk.delete")}</Button>}
        {r.can_edit && r.status !== "resolved" && <Button size="sm" variant="outline" onClick={() => setEditing(true)}>{t("common.edit")}</Button>}
        {r.can_handle && r.status === "open" && <Button size="sm" variant="outline" onClick={() => status.mutate("in_progress")}>{t("rmk.take")}</Button>}
        {r.can_handle && r.status === "resolved" && <Button size="sm" variant="outline" onClick={() => status.mutate("open")}>{t("rmk.reopen")}</Button>}
        {r.can_handle && r.status !== "resolved" && <Button size="sm" loading={status.isPending} disabled={answering && !answer.trim()} onClick={() => (answering ? status.mutate("resolved") : setAnswering(true))}>{t("rmk.resolve")}</Button>}
      </div>
    </div>
  );
}
