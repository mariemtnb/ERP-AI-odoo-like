import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PackageCheck } from "lucide-react";
import { ScanField } from "@/components/ScanField";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { PageHead } from "@/components/ui/page-head";
import { Segmented } from "@/components/ui/segmented";
import { TableSkeleton } from "@/components/ui/skeleton";
import { useAuth } from "@/features/auth/AuthContext";
import { useCardFilter } from "@/components/ui/filter-bar";
import { dateTimeLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import type { Product } from "@/types";
import * as st from "@/api/stockTasks";

type Tab = "all" | st.TaskKind | "reject" | "done";
const KINDS: st.TaskKind[] = ["check", "store", "pick", "pack"];
const TONE: Record<st.TaskKind, string> = { check: "amber", store: "green", pick: "manager", pack: "manager" };
const items = (task: st.StockTask) => task.lines.map((l) => `${l.product_name} × ${Number(l.quantity)}`).join(", ");

/** What the warehouse has to do: check, store, pick, pack, and decide about rejects. */
export default function StockTasksPage() {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const manager = useAuth().user!.role !== "employee";
  const [tab, setTab] = useState<Tab>("all");
  const [active, setActive] = useState<st.StockTask | null>(null);
  const tasksQ = useQuery({
    queryKey: ["stock-tasks", tab],
    queryFn: () => st.listTasks({ status: tab === "done" ? "done" : "open", kind: KINDS.includes(tab as st.TaskKind) ? (tab as st.TaskKind) : undefined }),
  });
  const counts = tasksQ.data?.counts;
  const refresh = () => {
    for (const key of ["stock-tasks", "stock-rejects", "shipments", "deliveries", "movements", "products", "purchases", "sales"]) qc.invalidateQueries({ queryKey: [key] });
  };
  const label = (k: Tab, n?: number) => ({ value: k, label: t(`wt.tab.${k}`) + (n ? ` (${n})` : "") });
  const tasks = tasksQ.data?.results ?? [];
  const list = useCardFilter(tasks, (k) => [k.number, k.source, k.warehouse_name, ...k.lines.map((l) => `${l.product_name} ${l.product_sku}`)], [
    { key: "warehouse", label: t("inv.warehouse"), get: (k) => k.warehouse_name },
    { key: "source", label: t("flt.source"), get: (k) => k.source },
  ]);

  return (
    <div className="space-y-4">
      <PageHead title={t("nav.stockTasks")} sub={t("wt.sub")} />
      <div className="overflow-x-auto whitespace-nowrap">
        <Segmented id="stock-tasks" value={tab} onChange={setTab}
          options={[label("all"), ...KINDS.map((k) => label(k, counts?.[k])), label("reject", counts?.reject), label("done")]} />
      </div>

      {tab === "reject" ? <Rejects manager={manager} onDone={refresh} />
        : tasksQ.isLoading ? <TableSkeleton rows={4} />
        : tasksQ.isError ? <p className="text-sm text-danger">{t("docs.actionFailed")}</p>
        : tasks.length === 0 ? <EmptyState icon={PackageCheck} title={t(tab === "done" ? "wt.noneDone" : "wt.none")} hint={t("wt.noneHint")} />
        : (
          <div className="space-y-3">
            {list.bar}
            {list.rows.map((task) => (
              <Card key={task.id}>
                <CardContent className="flex flex-wrap items-center gap-3 p-4 text-sm">
                  <Badge tone={TONE[task.kind]}>{t(`wt.kind.${task.kind}`)}</Badge>
                  <div className="min-w-[14rem] flex-1">
                    <strong>{items(task)}</strong>
                    <div className="text-text-2">{task.source}</div>
                    <div className="text-xs text-text-3">
                      {task.number} · {task.warehouse_name}
                      {task.packages && <> · {t("wt.packages")}: {task.packages}{Number(task.weight) > 0 && ` · ${Number(task.weight)} kg`}</>}
                    </div>
                  </div>
                  {task.status === "open"
                    ? <Button size="sm" onClick={() => setActive(task)}>{t(`wt.do.${task.kind}`)}</Button>
                    : <span className="text-xs text-text-3">{task.done_by_email}{task.done_at && <> · {dateTimeLabel(task.done_at, lang)}</>}</span>}
                </CardContent>
              </Card>
            ))}
          </div>
        )}

      {active && <TaskDialog key={active.id} task={active} onDone={() => { setActive(null); refresh(); }} onClose={() => setActive(null)} />}
    </div>
  );
}

function TaskDialog({ task, onDone, onClose }: { task: st.StockTask; onDone: () => void; onClose: () => void }) {
  const { t } = useI18n();
  const check = task.kind === "check";
  const [done, setDone] = useState<Record<number, string>>(() => Object.fromEntries(task.lines.map((l) => [l.id, String(Number(l.quantity))])));
  const [rejected, setRejected] = useState<Record<number, string>>({});
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [packages, setPackages] = useState("1");
  const [weight, setWeight] = useState("");
  const handled = (l: st.StockTaskLine) => Number(done[l.id] || 0) + Number(rejected[l.id] || 0);
  const partial = task.lines.some((l) => handled(l) < Number(l.quantity));

  const save = useMutation({
    mutationFn: () => st.completeTask(task.id, {
      lines: task.lines.map((l) => ({
        line: l.id, done: Number(done[l.id] || 0),
        ...(check && { rejected: Number(rejected[l.id] || 0), note: notes[l.id] ?? "" }),
      })),
      ...(task.kind === "pack" && { packages: packages ? Number(packages) : null, weight: weight ? Number(weight) : null }),
    }),
    onSuccess: onDone,
  });

  // +1 on the first line of this product that still has something to handle.
  const onScan = (p: Product) => {
    const lines = task.lines.filter((l) => l.product === p.id);
    if (lines.length === 0) return { ok: false, text: `${p.name} ${t("wt.notInTask")}` };
    const line = lines.find((l) => handled(l) + 1 <= Number(l.quantity));
    if (!line) return { ok: false, text: `${p.name} ${t("wt.allHandled")}` };
    const n = Number((Number(done[line.id] || 0) + 1).toFixed(3));
    setDone((m) => ({ ...m, [line.id]: String(n) }));
    return { ok: true, text: `${p.name} : ${n}` };
  };

  // Rejecting takes from the good quantity, so the two always add up.
  const reject = (l: st.StockTaskLine, v: string) => {
    setRejected((m) => ({ ...m, [l.id]: v }));
    setDone((m) => ({ ...m, [l.id]: String(Math.max(0, Number((Number(l.quantity) - Number(v || 0)).toFixed(3)))) }));
  };

  return (
    <Dialog open onClose={onClose} title={`${t(`wt.kind.${task.kind}`)} — ${task.number}`}>
      <div className="space-y-3">
        <p className="text-sm text-text-2">{task.source}. {t(`wt.hint.${task.kind}`)}</p>
        <ScanField onProduct={onScan} disabled={save.isPending}>
          <Button size="sm" variant="ghost" onClick={() => { setDone({}); setRejected({}); }}>{t("wt.fromZero")}</Button>
        </ScanField>
        {task.lines.map((l) => (
          <div key={l.id} className="space-y-2 border-t border-[color:var(--border)] pt-2">
            <div className="flex flex-wrap items-end gap-3 text-sm">
              <span className="min-w-[10rem] flex-1">{l.product_name}
                <span className="block text-xs text-text-3">{l.product_sku} · {t("wt.expected")}: {Number(l.quantity)}</span></span>
              <label className="text-xs text-text-3">{t(check ? "wt.good" : "docs.qty")}
                <Input type="number" min="0" max={Number(l.quantity)} step="0.001" className="w-24" value={done[l.id] ?? ""}
                  onChange={(e) => setDone((m) => ({ ...m, [l.id]: e.target.value }))} /></label>
              {check && <label className="text-xs text-text-3">{t("wt.rejected")}
                <Input type="number" min="0" max={Number(l.quantity)} step="0.001" className="w-24" value={rejected[l.id] ?? ""}
                  onChange={(e) => reject(l, e.target.value)} /></label>}
            </div>
            {Number(rejected[l.id] || 0) > 0 && (
              <Input value={notes[l.id] ?? ""} maxLength={255} placeholder={t("wt.why")} aria-label={t("wt.why")}
                onChange={(e) => setNotes((m) => ({ ...m, [l.id]: e.target.value }))} />
            )}
          </div>
        ))}
        {task.kind === "pack" && (
          <div className="flex gap-3">
            <label className="flex-1 text-xs text-text-3">{t("wt.packages")}
              <Input type="number" min="1" step="1" value={packages} onChange={(e) => setPackages(e.target.value)} /></label>
            <label className="flex-1 text-xs text-text-3">{t("wt.weight")}
              <Input type="number" min="0" step="0.001" value={weight} onChange={(e) => setWeight(e.target.value)} /></label>
          </div>
        )}
        {partial && <p className="text-xs text-text-3">{t("wt.partial")}</p>}
        {save.isError && <p role="alert" className="text-sm text-danger">{(save.error as any)?.response?.data?.detail ?? t("docs.actionFailed")}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button loading={save.isPending} onClick={() => save.mutate()}>{t(`wt.do.${task.kind}`)}</Button>
        </div>
      </div>
    </Dialog>
  );
}

function Rejects({ manager, onDone }: { manager: boolean; onDone: () => void }) {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["stock-rejects"], queryFn: st.listRejects });
  const [choice, setChoice] = useState<{ line: st.RejectLine; action: st.RejectAction; qty: string } | null>(null);
  const settle = useMutation({
    mutationFn: () => st.settleReject(choice!.line.id, choice!.action, Number(choice!.qty)),
    onSuccess: () => { setChoice(null); onDone(); },
  });

  if (q.isLoading) return <TableSkeleton rows={3} />;
  if (q.isError) return <p className="text-sm text-danger">{t("docs.actionFailed")}</p>;
  if (!q.data?.length) return <EmptyState icon={PackageCheck} title={t("wt.noReject")} hint={t("wt.noRejectHint")} />;
  return (
    <div className="space-y-3">
      <p className="text-sm text-text-2">{t("wt.rejectHint")}</p>
      {q.data.map((l) => (
        <Card key={l.id}>
          <CardContent className="flex flex-wrap items-center gap-3 p-4 text-sm">
            <div className="min-w-[12rem] flex-1">
              <strong>{l.product_name} × {l.pending_reject}</strong>
              <div className="text-xs text-text-3">{l.source} · {l.warehouse_name}</div>
              {l.note && <div className="text-text-2">{l.note}</div>}
            </div>
            {manager && (["return", "scrap", "release"] as const).map((action) => (
              <Button key={action} size="sm" variant="outline"
                onClick={() => { settle.reset(); setChoice({ line: l, action, qty: String(l.pending_reject) }); }}>{t(`wt.act.${action}`)}</Button>
            ))}
          </CardContent>
        </Card>
      ))}
      {choice && (
        <Dialog open onClose={() => setChoice(null)} title={`${t(`wt.act.${choice.action}`)} — ${choice.line.product_name}`}>
          <div className="space-y-3 text-sm">
            <p className="text-text-2">{t(`wt.actHint.${choice.action}`)}</p>
            <label className="block text-xs text-text-3">{t("inv.quantity")}
              <Input type="number" min="0.001" max={choice.line.pending_reject} step="0.001" value={choice.qty}
                onChange={(e) => setChoice({ ...choice, qty: e.target.value })} /></label>
            {settle.isError && <p role="alert" className="text-danger">{(settle.error as any)?.response?.data?.detail ?? t("docs.actionFailed")}</p>}
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setChoice(null)}>{t("common.cancel")}</Button>
              <Button variant={choice.action === "scrap" ? "destructive" : undefined} disabled={!(Number(choice.qty) > 0)} loading={settle.isPending}
                onClick={() => settle.mutate()}>{t(`wt.act.${choice.action}`)}</Button>
            </div>
          </div>
        </Dialog>
      )}
    </div>
  );
}
