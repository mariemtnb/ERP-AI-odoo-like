import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { REMARK_KINDS, SUBJECTS, remarkPeople, remarkSubjects, saveRemark, type Remark, type Subject } from "@/api/activity";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SearchPick, type Pick } from "@/components/ui/search-pick";
import { Select } from "@/components/ui/select";
import { useAuth } from "@/features/auth/AuthContext";
import { apiError } from "@/lib/apiError";
import { today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { useSession } from "@/lib/session";

/** The module a restricted role needs before it may write about each kind of record. */
export const SUBJECT_MODULE: Record<Subject, string> = { customer: "sales", supplier: "purchasing", purchase: "purchasing", product: "inventory", employee: "hr", work_order: "manufacturing" };
export const useIsManager = () => { const { user } = useAuth(); return !!user && user.role !== "employee" && ["admin", "manager", "super_admin"].includes(user.role); };

export function RemarkForm({ remark, subject, onDone }: { remark?: Remark; subject?: { type: Subject; id: number; name: string }; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const session = useSession();
  const manager = useIsManager();
  const fixed = remark ? { type: remark.subject_type, id: remark.subject_id, name: remark.subject_name } : subject;
  const [type, setType] = useState<Subject>(fixed?.type ?? "customer");
  const [picked, setPicked] = useState<Pick | null>(fixed ? { id: fixed.id, name: fixed.name } : null);
  const [f, setF] = useState({
    kind: remark?.kind ?? "remark", priority: remark?.priority ?? "normal", title: remark?.title ?? "", body: remark?.body ?? "",
    remark_date: remark?.remark_date ?? today(), due_date: remark?.due_date ?? "", assigned_to: String(remark?.assigned_to ?? ""),
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const people = useQuery({ queryKey: ["remark-people"], queryFn: remarkPeople, enabled: manager });
  // An employee writes about staff only to report on their own work.
  const reportOnly = !manager && type === "employee";
  const kind = reportOnly ? "report" : f.kind;
  const save = useMutation({
    mutationFn: () => saveRemark(remark?.id ?? null, {
      ...f, kind, due_date: f.due_date || null, ...(manager ? { assigned_to: Number(f.assigned_to) || null } : { assigned_to: undefined }),
      ...(remark ? {} : { subject_type: type, subject_id: picked!.id }),
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["remarks"] }); onDone(); },
  });
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); if (picked) save.mutate(); }}>
      {!fixed && (
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="rm-type">{t("rmk.about")}</Label>
            <Select id="rm-type" value={type} onChange={(e) => { setType(e.target.value as Subject); setPicked(null); }}>
              {SUBJECTS.filter((s) => session.module(SUBJECT_MODULE[s]) || s === "employee").map((s) => <option key={s} value={s}>{t(`act.subject.${s}`)}</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label htmlFor="rm-which">{t("rmk.which")}</Label>
            <SearchPick key={type} id="rm-which" cacheKey={["remark", type]} load={(s) => remarkSubjects(type, s)} value={picked} onChange={setPicked} /></div>
        </div>
      )}
      {fixed && <p className="text-sm text-text-2">{t(`act.subject.${fixed.type}`)} : <strong>{fixed.name}</strong></p>}
      {reportOnly && <p className="text-xs text-text-3">{t("rmk.myReport")}</p>}
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="rm-kind">{t("rmk.kind")}</Label>
          <Select id="rm-kind" value={kind} disabled={reportOnly} onChange={set("kind")}>{REMARK_KINDS.map((k) => <option key={k} value={k}>{t(`act.kind.${k}`)}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="rm-prio">{t("rmk.priority")}</Label>
          <Select id="rm-prio" value={f.priority} onChange={set("priority")}>{["low", "normal", "high"].map((k) => <option key={k} value={k}>{t(`act.priority.${k}`)}</option>)}</Select></div>
      </div>
      <div className="space-y-1.5"><Label htmlFor="rm-title">{t("rmk.title")}</Label><Input id="rm-title" required maxLength={160} value={f.title} onChange={set("title")} /></div>
      <div className="space-y-1.5"><Label htmlFor="rm-body">{t("rmk.body")}</Label>
        <textarea id="rm-body" rows={4} maxLength={5000} value={f.body} onChange={set("body")} className="w-full rounded-md bg-surface-2 px-3.5 py-2.5 text-sm text-text shadow-[inset_0_0_0_1px_hsl(var(--stroke-soft))]" /></div>
      <div className="grid gap-4 sm:grid-cols-3">
        <div className="space-y-1.5"><Label htmlFor="rm-date">{t("rmk.date")}</Label><Input id="rm-date" type="date" required value={f.remark_date} onChange={set("remark_date")} /></div>
        <div className="space-y-1.5"><Label htmlFor="rm-due">{t("rmk.due")}</Label><Input id="rm-due" type="date" value={f.due_date} onChange={set("due_date")} /></div>
        {manager && <div className="space-y-1.5"><Label htmlFor="rm-who">{t("rmk.assign")}</Label>
          <Select id="rm-who" value={f.assigned_to} onChange={set("assigned_to")}><option value="">{t("rmk.nobody")}</option>{(people.data ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></div>}
      </div>
      {save.error && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("common.requestFailed"))}</p>}
      <div className="flex justify-end"><Button type="submit" loading={save.isPending} disabled={!picked}>{t("mfg.save")}</Button></div>
    </form>
  );
}
