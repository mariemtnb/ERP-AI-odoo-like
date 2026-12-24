import { Fragment, useEffect, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { listAccounts } from "@/api/accounting";
import { budgetAction, budgetFromPreviousYear, createBudget, deleteBudget, getBudget, listBudgets, saveBudget, type BudgetReport, type BudgetRow } from "@/api/planning";
import { useAuth } from "@/features/auth/AuthContext";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;
const varianceClass = (n: number) => (Math.abs(n) < 0.001 ? "" : n > 0 ? "text-[color:var(--emerald-400)]" : "text-danger");

export default function BudgetsPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const admin = ["admin", "super_admin"].includes(useAuth().user!.role);
  const list = useQuery({ queryKey: ["budgets"], queryFn: listBudgets });
  const [chosen, setChosen] = useState<number | null>(null);
  const [asOf, setAsOf] = useState("");
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [error, setError] = useState("");
  const id = chosen ?? list.data?.[0]?.id ?? null;
  const q = useQuery({ queryKey: ["budget", id, asOf], queryFn: () => getBudget(id!, asOf || undefined), enabled: id !== null });
  const refresh = () => { setError(""); qc.invalidateQueries({ queryKey: ["budgets"] }); qc.invalidateQueries({ queryKey: ["budget"] }); };
  const run = useMutation({ mutationFn: (fn: () => Promise<unknown>) => fn(), onSuccess: refresh, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  const b = q.data;

  return (
    <div className="space-y-6">
      <PageHead title={t("bg.title")} sub={t("bg.sub")}>
        <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" /> {t("bg.new")}</Button>
      </PageHead>
      {list.isLoading ? <TableSkeleton rows={4} /> : !list.data?.length ? <p className="text-text-3">{t("bg.none")}</p> : (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <div className="space-y-1"><Label htmlFor="bg-choice">{t("bg.budget")}</Label>
              <Select id="bg-choice" value={id ?? ""} onChange={(e) => { setChosen(Number(e.target.value)); setAsOf(""); setError(""); }}>
                {list.data.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></div>
            <div className="space-y-1"><Label htmlFor="bg-asof">{t("bg.asOf")}</Label>
              <Input id="bg-asof" type="date" value={asOf || b?.as_of || ""} min={b?.starts_on} max={b?.ends_on} onChange={(e) => setAsOf(e.target.value)} /></div>
            {b && <Badge tone={b.status === "approved" ? "green" : "sky"}>{t(`bg.st.${b.status}`)}</Badge>}
            {b && <div className="ms-auto flex flex-wrap gap-2">
              {b.status === "draft" && <>
                <Button variant="outline" onClick={() => { setError(""); setConfirmDelete(true); }}>{t("bg.delete")}</Button>
                <Button variant="outline" onClick={() => setEditing(true)}>{t("bg.edit")}</Button>
                {admin && <Button disabled={run.isPending} onClick={() => run.mutate(() => budgetAction(b.id, "approve"))}>{t("bg.approve")}</Button>}
              </>}
              {b.status === "approved" && admin && <Button variant="outline" disabled={run.isPending} onClick={() => run.mutate(() => budgetAction(b.id, "reopen"))}>{t("bg.reopen")}</Button>}
            </div>}
          </div>
          {error && <p role="alert" className="text-sm text-danger">{error}</p>}
          {!b ? <TableSkeleton rows={6} /> : <Report b={b} />}
        </>
      )}
      {creating && <CreateDialog onClose={() => setCreating(false)} onCreated={(r) => { refresh(); setChosen(r.id); setAsOf(""); setCreating(false); setEditing(true); }} />}
      {editing && b && b.status === "draft" && <EditDialog key={b.id} b={b} onClose={() => setEditing(false)} onSaved={() => { refresh(); setEditing(false); }} />}
      {confirmDelete && b && (
        <Dialog open onClose={() => setConfirmDelete(false)} title={t("bg.delete")}>
          <p className="text-sm">{t("bg.deleteHint")} <strong>{b.name}</strong></p>
          <div className="mt-4"><Button onClick={() => { setConfirmDelete(false); run.mutate(async () => { await deleteBudget(b.id); setChosen(null); }); }}>{t("bg.delete")}</Button></div>
        </Dialog>
      )}
    </div>
  );
}

function Report({ b }: { b: BudgetReport }) {
  const { t } = useI18n();
  const [open, setOpen] = useState<number | null>(null);
  const figures = (f: { budget: number; planned: number; actual: number }, sign: 1 | -1) => {
    const variance = sign * (f.actual - f.planned);
    return <><Td className="text-end">{formatTnd(f.budget)}</Td><Td className="text-end">{formatTnd(f.planned)}</Td><Td className="text-end">{formatTnd(f.actual)}</Td>
      <Td className={`text-end ${varianceClass(variance)}`}>{formatTnd(variance)}</Td></>;
  };
  return (
    <div className="space-y-2">
      <Table>
        <THead><tr><Th>{t("bg.account")}</Th><Th className="text-end">{t("bg.total")}</Th><Th className="text-end">{t("bg.planned")}</Th>
          <Th className="text-end">{t("bg.actual")}</Th><Th className="text-end">{t("bg.variance")}</Th><Th className="text-end">{t("bg.used")}</Th></tr></THead>
        <TBody>
          {(["income", "expense"] as const).map((type) => (
            <Fragment key={type}>
              <tr><Td colSpan={6} className="font-semibold">{t(`bg.${type}`)}</Td></tr>
              {b.rows.filter((r) => r.type === type).map((r) => (
                <Fragment key={r.account_id}>
                  <tr>
                    <Td><button type="button" className="text-start hover:underline" aria-expanded={open === r.account_id} onClick={() => setOpen(open === r.account_id ? null : r.account_id)}>
                      <span className="text-text-3">{r.code}</span> {r.name}</button></Td>
                    {figures(r, type === "income" ? 1 : -1)}
                    <Td className="text-end">{r.used_pct === null ? <span className="text-text-3">{t("bg.unplanned")}</span>
                      : type === "expense" && r.used_pct > 100 ? <Badge tone="red">{r.used_pct} %</Badge> : `${r.used_pct} %`}</Td>
                  </tr>
                  {open === r.account_id && <tr><Td colSpan={6}><Months months={b.months} r={r} /></Td></tr>}
                </Fragment>
              ))}
              <tr className="font-medium"><Td>{t(`bg.total.${type}`)}</Td>{figures(b.totals[type], type === "income" ? 1 : -1)}<Td /></tr>
            </Fragment>
          ))}
          <tr className="font-semibold"><Td>{t("bg.result")}</Td>{figures(b.totals.result, 1)}<Td /></tr>
        </TBody>
      </Table>
      <p className="text-xs text-text-3">{t("bg.help")}</p>
    </div>
  );
}

function Months({ months, r }: { months: string[]; r: BudgetRow }) {
  const { t } = useI18n();
  return (
    <div className="w-0 min-w-full overflow-x-auto">
      <table className="text-xs"><tbody>
        <tr><td />{months.map((m) => <th key={m} scope="col" className="px-2 py-1 text-end font-normal text-text-3">{m}</th>)}</tr>
        <tr><th scope="row" className="pe-3 text-start font-normal text-text-3">{t("bg.budget")}</th>{months.map((m) => <td key={m} className="whitespace-nowrap px-2 py-1 text-end">{formatTnd(r.monthly_budget[m] ?? 0)}</td>)}</tr>
        <tr><th scope="row" className="pe-3 text-start font-normal text-text-3">{t("bg.actual")}</th>{months.map((m) => <td key={m} className="whitespace-nowrap px-2 py-1 text-end">{formatTnd(r.monthly_actual[m] ?? 0)}</td>)}</tr>
      </tbody></table>
    </div>
  );
}

function CreateDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (b: BudgetReport) => void }) {
  const { t } = useI18n();
  const year = new Date().getFullYear() + (new Date().getMonth() >= 9 ? 1 : 0);
  const [f, setF] = useState({ name: `Budget ${year}`, starts_on: `${year}-01-01`, ends_on: `${year}-12-31` });
  const [error, setError] = useState("");
  const save = useMutation({ mutationFn: () => createBudget(f), onSuccess: onCreated, onError: (e) => setError(errText(e, t("common.requestFailed"))) });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Dialog open onClose={onClose} title={t("bg.new")}>
      <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(); }}>
        <div className="space-y-1"><Label htmlFor="bg-name">{t("bg.name")}</Label><Input id="bg-name" value={f.name} onChange={set("name")} required maxLength={120} /></div>
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1"><Label htmlFor="bg-from">{t("bg.from")}</Label><Input id="bg-from" type="date" value={f.starts_on} onChange={set("starts_on")} required /></div>
          <div className="space-y-1"><Label htmlFor="bg-to">{t("bg.to")}</Label><Input id="bg-to" type="date" value={f.ends_on} onChange={set("ends_on")} required /></div>
        </div>
        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        <Button type="submit" disabled={save.isPending}>{t("bg.create")}</Button>
      </form>
    </Dialog>
  );
}

/** One line per account: a yearly amount shared equally, or month by month. */
function EditDialog({ b, onClose, onSaved }: { b: BudgetReport; onClose: () => void; onSaved: () => void }) {
  const { t } = useI18n();
  const accounts = useQuery({ queryKey: ["accounts"], queryFn: listAccounts });
  type Line = { account_id: number; amounts: Record<string, string> };
  const text = (o: Record<string, number>) => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, String(v)]));
  const [lines, setLines] = useState<Line[]>(() => b.rows.filter((r) => Object.keys(r.monthly_budget).length > 0).map((r) => ({ account_id: r.account_id, amounts: text(r.monthly_budget) })));
  const [pct, setPct] = useState("0");
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: () => saveBudget(b.id, lines.map((l) => ({ account_id: l.account_id, amounts: Object.fromEntries(Object.entries(l.amounts).map(([k, v]) => [k, Number(v) || 0])) }))),
    onSuccess: onSaved, onError: (e) => setError(errText(e, t("common.requestFailed"))),
  });
  const previous = useMutation({
    mutationFn: () => budgetFromPreviousYear(b.id, Number(pct) || 0),
    onSuccess: (r) => { if (!r.length) { setError(t("bg.noPrevious")); return; } setError(""); setLines(r.map((l) => ({ account_id: l.account_id, amounts: text(l.amounts) }))); },
    onError: (e) => setError(errText(e, t("common.requestFailed"))),
  });
  const change = (i: number, amounts: Record<string, string>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, amounts } : l)));
  /** Equal months; the last one takes the rounding. */
  const spread = (total: number) => {
    const n = b.months.length;
    const each = Math.floor((total / n) * 1000) / 1000;
    return Object.fromEntries(b.months.map((m, k) => [m, String(k === n - 1 ? Math.round((total - each * (n - 1)) * 1000) / 1000 : each)]));
  };
  const usable = (accounts.data ?? []).filter((a) => a.type === "income" || a.type === "expense");
  const left = usable.filter((a) => !lines.some((l) => l.account_id === a.id));
  return (
    <Dialog open onClose={onClose} title={`${t("bg.edit")} — ${b.name}`} className="max-w-6xl">
      <div className="space-y-4">
        <div className="flex flex-wrap items-end gap-3">
          <div className="space-y-1"><Label htmlFor="bg-pct">{t("bg.pct")}</Label><Input id="bg-pct" type="number" step="0.1" value={pct} onChange={(e) => setPct(e.target.value)} className="w-28" /></div>
          <Button variant="outline" disabled={previous.isPending} onClick={() => previous.mutate()}>{t("bg.fromPrevious")}</Button>
          <div className="ms-auto space-y-1"><Label htmlFor="bg-add">{t("bg.addAccount")}</Label>
            <Select id="bg-add" value="" onChange={(e) => e.target.value && setLines((ls) => [...ls, { account_id: Number(e.target.value), amounts: {} }])}>
              <option value="">…</option>{left.map((a) => <option key={a.id} value={a.id}>{a.code} {a.name}</option>)}</Select></div>
        </div>
        <div className="max-h-[26rem] overflow-auto">
          <table className="text-sm">
            <thead><tr><th scope="col" className="p-1 text-start">{t("bg.account")}</th><th scope="col" className="p-1 text-end">{t("bg.total")}</th>
              {b.months.map((m) => <th key={m} scope="col" className="p-1 text-end font-normal text-text-3">{m}</th>)}<th /></tr></thead>
            <tbody>
              {lines.map((l, i) => {
                const a = usable.find((x) => x.id === l.account_id);
                const name = a ? `${a.code} ${a.name}` : `#${l.account_id}`;
                return (
                  <tr key={l.account_id}>
                    <td className="min-w-[12rem] p-1">{name}</td>
                    <td className="p-1"><YearTotal label={`${name} — ${t("bg.total")}`} total={Object.values(l.amounts).reduce((s, v) => s + (Number(v) || 0), 0)} onTotal={(v) => change(i, spread(v))} /></td>
                    {b.months.map((m) => (
                      <td key={m} className="p-1"><Input aria-label={`${name} — ${m}`} type="number" min="0" step="0.001" className="w-24 text-end" value={l.amounts[m] ?? ""}
                        onChange={(e) => change(i, { ...l.amounts, [m]: e.target.value })} /></td>
                    ))}
                    <td className="p-1"><Button size="sm" variant="ghost" aria-label={`${t("bg.remove")} ${name}`} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}>×</Button></td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          {lines.length === 0 && <p className="p-2 text-sm text-text-3">{t("bg.noLines")}</p>}
        </div>
        <p className="text-xs text-text-3">{t("bg.editHelp")}</p>
        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        <Button disabled={save.isPending} onClick={() => save.mutate()}>{t("bg.save")}</Button>
      </div>
    </Dialog>
  );
}

function YearTotal({ label, total, onTotal }: { label: string; total: number; onTotal: (v: number) => void }) {
  const shown = String(Math.round(total * 1000) / 1000);
  const [v, setV] = useState(shown);
  useEffect(() => setV(shown), [shown]);
  const commit = () => { if (v !== shown && Number(v) >= 0) onTotal(Number(v) || 0); else setV(shown); };
  return <Input aria-label={label} type="number" min="0" step="0.001" className="w-28 text-end font-medium" value={v} onChange={(e) => setV(e.target.value)} onBlur={commit}
    onKeyDown={(e) => { if (e.key === "Enter") commit(); }} />;
}
