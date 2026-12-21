import { Fragment, useEffect, useMemo, useState, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Download, FileText, Link2, Unlink, Wand2 } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { Segmented } from "@/components/ui/segmented";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  allocateResult, autoLetter, exportStatement, getBalanceSheet, getCashFlow, getGeneralLedger, getJournals, getYearResult,
  letterLines, listLetteringLines, listLetteringPartners, unletter, type BsLine,
} from "@/api/statements";
import { listFiscalYears, setFiscalYearStatus } from "@/api/admin";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/features/auth/AuthContext";

type Tab = "bilan" | "flux" | "gl" | "journals" | "lettering" | "closing";
const today = () => new Date().toLocaleDateString("en-CA");
const yearStart = () => `${new Date().getFullYear()}-01-01`;
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

export default function StatementsPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState<Tab>("bilan");
  return (
    <div className="space-y-6">
      <PageHead title={t("fs.title")} sub={t("fs.sub")} />
      <div className="overflow-x-auto">
        <Segmented<Tab> id="fs-tabs" value={tab} onChange={setTab} options={[
          { value: "bilan", label: t("fs.tab.bilan") }, { value: "flux", label: t("fs.tab.flux") },
          { value: "gl", label: t("fs.tab.gl") }, { value: "journals", label: t("fs.tab.journals") },
          { value: "lettering", label: t("fs.tab.lettering") }, { value: "closing", label: t("fs.tab.closing") },
        ]} />
      </div>
      {tab === "bilan" && <BalanceSheetTab />}
      {tab === "flux" && <CashFlowTab />}
      {tab === "gl" && <LedgerTab />}
      {tab === "journals" && <JournalsTab />}
      {tab === "lettering" && <LetteringTab />}
      {tab === "closing" && <ClosingTab />}
    </div>
  );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
  return <div className="space-y-1"><Label>{label}</Label>{children}</div>;
}

function Period({ from, to, setFrom, setTo }: { from: string; to: string; setFrom: (v: string) => void; setTo: (v: string) => void }) {
  const { t } = useI18n();
  return (
    <>
      <Field label={t("fs.from")}><Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
      <Field label={t("fs.to")}><Input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
    </>
  );
}

function Balanced({ diff }: { diff: number }) {
  const { t } = useI18n();
  return Math.abs(diff) < 0.0005
    ? <Badge tone="green">{t("fs.balanced")}</Badge>
    : <Badge tone="red">{t("fs.gap")} {formatTnd(diff)}</Badge>;
}

// ---------------------------------------------------------------- Bilan
function BalanceSheetTab() {
  const { t } = useI18n();
  const [asOf, setAsOf] = useState(today());
  const q = useQuery({ queryKey: ["fs-bilan", asOf], queryFn: () => getBalanceSheet(asOf) });
  const d = q.data;
  const side = (lines: Record<string, BsLine>, groups: [string, string[]][], total: number, totalLabel: string) => (
    <Table>
      <THead><tr><Th>{totalLabel}</Th><Th className="text-end">{t("decl.amount")}</Th></tr></THead>
      <TBody>
        {groups.map(([g, keys]) => (
          <GroupRows key={g} title={t(`fs.g.${g}`)} total={d!.groups[g]} rows={keys.map((k) => lines[k])} />
        ))}
        <tr className="bg-surface-2 font-semibold"><Td>{t("fs.total")}</Td><Td className="text-end">{formatTnd(total)}</Td></tr>
      </TBody>
    </Table>
  );
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Field label={t("fs.asOf")}><Input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></Field>
        <Button variant="secondary" onClick={() => exportStatement("balance-sheet", { as_of: asOf }, "pdf", `bilan-${asOf}.pdf`)}><FileText className="h-4 w-4" /> PDF</Button>
        {d && <Balanced diff={d.difference} />}
      </div>
      {q.isLoading || !d ? <TableSkeleton rows={8} /> : (
        <div className="grid gap-4 lg:grid-cols-2">
          {side(d.assets, [["non_current_assets", ["intangible", "tangible", "financial_assets", "other_non_current_assets"]],
            ["current_assets", ["inventories", "receivables", "other_current_assets", "investments", "cash"]]], d.total_assets, t("fs.assets"))}
          {side(d.liabilities, [["equity", ["capital", "reserves", "other_equity", "retained", "result_pending", "result"]],
            ["non_current_liabilities", ["loans", "provisions"]], ["current_liabilities", ["suppliers", "other_current_liabilities", "bank_overdrafts"]]],
            d.total_equity_and_liabilities, t("fs.liabilities"))}
        </div>
      )}
      <p className="text-xs text-text-3">{t("fs.bilanNote")}</p>
    </div>
  );
}

function GroupRows({ title, total, rows }: { title: string; total: number; rows: BsLine[] }) {
  const [open, setOpen] = useState<string | null>(null);
  return (
    <>
      <tr className="bg-surface-2/60"><Td className="font-medium">{title}</Td><Td className="text-end font-medium">{formatTnd(total)}</Td></tr>
      {rows.map((r) => (
        <Fragment key={r.label}>
          <tr className={r.accounts.length ? "cursor-pointer" : ""} onClick={() => setOpen(open === r.label ? null : r.label)}>
            <Td className="ps-6">{r.label}</Td><Td className="text-end">{formatTnd(r.amount)}</Td>
          </tr>
          {open === r.label && r.accounts.map((a) => (
            <tr key={r.label + a.code + a.name} className="text-xs text-text-3">
              <Td className="ps-10">{a.code} {a.name}</Td><Td className="text-end">{formatTnd(a.amount)}</Td>
            </tr>
          ))}
        </Fragment>
      ))}
    </>
  );
}

// ---------------------------------------------------------------- Flux
function CashFlowTab() {
  const { t } = useI18n();
  const [from, setFrom] = useState(yearStart());
  const [to, setTo] = useState(today());
  const q = useQuery({ queryKey: ["fs-flux", from, to], queryFn: () => getCashFlow(from, to) });
  const d = q.data;
  const row = (label: string, v: number, strong = false) => (
    <tr className={strong ? "bg-surface-2 font-semibold" : ""}><Td className={strong ? "" : "ps-6"}>{label}</Td><Td className="text-end">{formatTnd(v)}</Td></tr>
  );
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Period from={from} to={to} setFrom={setFrom} setTo={setTo} />
        <Button variant="secondary" onClick={() => exportStatement("cash-flow", { from, to }, "pdf", `flux-${from}-${to}.pdf`)}><FileText className="h-4 w-4" /> PDF</Button>
        {d && <Balanced diff={d.difference} />}
      </div>
      {q.isLoading || !d ? <TableSkeleton rows={10} /> : (
        <div className="max-w-2xl">
          <Table>
            <TBody>
              {row(t("fs.cf.result"), d.operating.result)}
              {row(t("fs.cf.nonCash"), d.operating.non_cash)}
              {row(t("fs.cf.inventories"), d.operating.inventories)}
              {row(t("fs.cf.receivables"), d.operating.receivables)}
              {row(t("fs.cf.otherAssets"), d.operating.other_assets)}
              {row(t("fs.cf.suppliers"), d.operating.suppliers)}
              {row(t("fs.cf.otherLiabilities"), d.operating.other_liabilities)}
              {row(t("fs.cf.operating"), d.operating.total, true)}
              {row(t("fs.cf.fixedAssets"), d.investing.fixed_assets)}
              {row(t("fs.cf.investing"), d.investing.total, true)}
              {row(t("fs.cf.loans"), d.financing.loans)}
              {row(t("fs.cf.equity"), d.financing.equity)}
              {row(t("fs.cf.financing"), d.financing.total, true)}
              {row(t("fs.cf.net"), d.net_change, true)}
              {row(t("fs.cf.open"), d.cash_open)}
              {row(t("fs.cf.close"), d.cash_close, true)}
            </TBody>
          </Table>
        </div>
      )}
    </div>
  );
}

// ---------------------------------------------------------------- Grand livre
function LedgerTab() {
  const { t } = useI18n();
  const [from, setFrom] = useState(yearStart());
  const [to, setTo] = useState(today());
  const [account, setAccount] = useState("");
  const params = { from, to, account: account.trim() || undefined };
  const q = useQuery({ queryKey: ["fs-gl", params], queryFn: () => getGeneralLedger(params) });
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Period from={from} to={to} setFrom={setFrom} setTo={setTo} />
        <Field label={t("fs.account")}><Input value={account} placeholder="411" onChange={(e) => setAccount(e.target.value)} className="w-28" /></Field>
        <Button variant="secondary" onClick={() => exportStatement("general-ledger", params, "pdf", `grand-livre-${from}-${to}.pdf`)}><FileText className="h-4 w-4" /> PDF</Button>
        <Button variant="secondary" onClick={() => exportStatement("general-ledger", params, "csv", `grand-livre-${from}-${to}.csv`)}><Download className="h-4 w-4" /> CSV</Button>
      </div>
      {q.isLoading || !q.data ? <TableSkeleton rows={8} /> : q.data.accounts.length === 0 ? <p className="text-sm text-text-3">{t("fs.empty")}</p> : (
        q.data.accounts.map((a) => (
          <section key={a.code} className="space-y-1">
            <h3 className="font-semibold">{a.code} — {a.name}</h3>
            <Table>
              <THead><tr><Th>{t("fs.date")}</Th><Th>{t("fs.piece")}</Th><Th>{t("fs.label")}</Th><Th className="text-end">{t("fs.debit")}</Th>
                <Th className="text-end">{t("fs.credit")}</Th><Th className="text-end">{t("fs.balance")}</Th><Th>{t("fs.let")}</Th></tr></THead>
              <TBody>
                <tr className="text-text-3"><Td /><Td /><Td>{t("fs.opening")}</Td><Td /><Td /><Td className="text-end">{formatTnd(a.opening)}</Td><Td /></tr>
                {a.lines.map((l) => (
                  <tr key={l.line_id}><Td>{l.date}</Td><Td>{l.number}</Td><Td>{l.label}</Td>
                    <Td className="text-end">{l.debit ? formatTnd(l.debit) : ""}</Td><Td className="text-end">{l.credit ? formatTnd(l.credit) : ""}</Td>
                    <Td className="text-end">{formatTnd(l.balance)}</Td><Td>{l.lettering}</Td></tr>
                ))}
                <tr className="bg-surface-2 font-semibold"><Td colSpan={3}>{t("fs.total")}</Td><Td className="text-end">{formatTnd(a.total_debit)}</Td>
                  <Td className="text-end">{formatTnd(a.total_credit)}</Td><Td className="text-end">{formatTnd(a.closing)}</Td><Td /></tr>
              </TBody>
            </Table>
          </section>
        ))
      )}
    </div>
  );
}

// ---------------------------------------------------------------- Journaux
function JournalsTab() {
  const { t } = useI18n();
  const [from, setFrom] = useState(yearStart());
  const [to, setTo] = useState(today());
  const [journal, setJournal] = useState("");
  const params = { from, to, journal: journal || undefined };
  const q = useQuery({ queryKey: ["fs-journals", params], queryFn: () => getJournals(params) });
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Period from={from} to={to} setFrom={setFrom} setTo={setTo} />
        <Field label={t("fs.journal")}>
          <Select value={journal} onChange={(e) => setJournal(e.target.value)}>
            <option value="">{t("fs.allJournals")}</option>
            {["VT", "AC", "BQ", "CA", "OD", "PA", "CL"].map((j) => <option key={j} value={j}>{j}</option>)}
          </Select>
        </Field>
        <Button variant="secondary" onClick={() => exportStatement("journals", params, "pdf", `journaux-${from}-${to}.pdf`)}><FileText className="h-4 w-4" /> PDF</Button>
        <Button variant="secondary" onClick={() => exportStatement("journals", params, "csv", `journaux-${from}-${to}.csv`)}><Download className="h-4 w-4" /> CSV</Button>
      </div>
      {q.isLoading || !q.data ? <TableSkeleton rows={8} /> : q.data.journals.length === 0 ? <p className="text-sm text-text-3">{t("fs.empty")}</p> : (
        q.data.journals.map((j) => (
          <section key={j.code} className="space-y-1">
            <h3 className="font-semibold">{t("fs.journal")} {j.code} {j.name && `— ${j.name}`}</h3>
            <Table>
              <THead><tr><Th>{t("fs.date")}</Th><Th>{t("fs.piece")}</Th><Th>{t("fs.account")}</Th><Th className="text-end">{t("fs.debit")}</Th><Th className="text-end">{t("fs.credit")}</Th></tr></THead>
              <TBody>
                {j.entries.flatMap((e) => e.lines.map((l, i) => (
                  <tr key={e.number + i} className={i === 0 ? "border-t-2 border-stroke-soft" : ""}>
                    <Td>{i === 0 ? e.date : ""}</Td><Td>{i === 0 ? e.number : ""}</Td>
                    <Td>{l.account} {l.name} <span className="text-xs text-text-3">{l.label || (i === 0 ? e.memo : "")}</span></Td>
                    <Td className="text-end">{l.debit ? formatTnd(l.debit) : ""}</Td><Td className="text-end">{l.credit ? formatTnd(l.credit) : ""}</Td>
                  </tr>
                )))}
                <tr className="bg-surface-2 font-semibold"><Td colSpan={3}>{t("fs.total")}</Td><Td className="text-end">{formatTnd(j.total_debit)}</Td><Td className="text-end">{formatTnd(j.total_credit)}</Td></tr>
              </TBody>
            </Table>
          </section>
        ))
      )}
    </div>
  );
}

// ---------------------------------------------------------------- Lettrage
function LetteringTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const partners = useQuery({ queryKey: ["lettering-partners"], queryFn: listLetteringPartners });
  const [sel, setSel] = useState<string>("");
  const [showAll, setShowAll] = useState(false);
  const [picked, setPicked] = useState<number[]>([]);
  const [msg, setMsg] = useState<string | null>(null);
  const [type, id] = sel ? [sel.split(":")[0], Number(sel.split(":")[1])] : ["", 0];
  const lines = useQuery({ queryKey: ["lettering-lines", sel, showAll], queryFn: () => listLetteringLines(type, id, showAll), enabled: !!sel });
  useEffect(() => { setPicked([]); setMsg(null); }, [sel, showAll]);
  const refresh = () => { qc.invalidateQueries({ queryKey: ["lettering-lines"] }); qc.invalidateQueries({ queryKey: ["lettering-partners"] }); setPicked([]); };
  const sum = useMemo(() => (lines.data ?? []).filter((l) => picked.includes(l.id)).reduce((s, l) => s + l.debit - l.credit, 0), [lines.data, picked]);
  const letter = useMutation({ mutationFn: () => letterLines(picked), onSuccess: (r) => { setMsg(`${t("fs.lettered")} ${r.lettering}`); refresh(); }, onError: (e) => setMsg(errText(e, t("fs.error"))) });
  const auto = useMutation({ mutationFn: () => autoLetter(type, id), onSuccess: (r) => { setMsg(`${t("fs.autoDone")} ${r.matches}`); refresh(); }, onError: (e) => setMsg(errText(e, t("fs.error"))) });
  const undo = useMutation({ mutationFn: (code: string) => unletter(type, id, code), onSuccess: refresh });

  return (
    <div className="space-y-4">
      <p className="text-sm text-text-3">{t("fs.letteringSub")}</p>
      <div className="flex flex-wrap items-end gap-3">
        <Field label={t("fs.partner")}>
          <Select value={sel} onChange={(e) => setSel(e.target.value)} className="min-w-64">
            <option value="">—</option>
            {(partners.data ?? []).map((p) => (
              <option key={`${p.partner_type}:${p.partner_id}`} value={`${p.partner_type}:${p.partner_id}`}>
                {p.name} ({t(`fs.pt.${p.partner_type}`)}) · {p.open_lines} · {formatTnd(p.balance)}
              </option>
            ))}
          </Select>
        </Field>
        {sel && <>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} /> {t("fs.showLettered")}</label>
          <Button variant="secondary" disabled={auto.isPending} onClick={() => auto.mutate()}><Wand2 className="h-4 w-4" /> {t("fs.auto")}</Button>
          <Button disabled={picked.length < 2 || Math.abs(sum) > 0.0005 || letter.isPending} onClick={() => letter.mutate()}><Link2 className="h-4 w-4" /> {t("fs.letter")}</Button>
          {picked.length > 0 && <span className="text-sm">{t("fs.selection")} {formatTnd(sum)}</span>}
        </>}
      </div>
      {msg && <p className="text-sm text-text-2">{msg}</p>}
      {sel && (lines.isLoading || !lines.data ? <TableSkeleton rows={5} /> : (
        <Table>
          <THead><tr><Th /><Th>{t("fs.date")}</Th><Th>{t("fs.piece")}</Th><Th>{t("fs.account")}</Th><Th>{t("fs.label")}</Th>
            <Th className="text-end">{t("fs.debit")}</Th><Th className="text-end">{t("fs.credit")}</Th><Th>{t("fs.let")}</Th></tr></THead>
          <TBody>
            {lines.data.map((l) => (
              <tr key={l.id}>
                <Td>{!l.lettering && <input type="checkbox" checked={picked.includes(l.id)}
                  onChange={(e) => setPicked(e.target.checked ? [...picked, l.id] : picked.filter((x) => x !== l.id))} />}</Td>
                <Td>{l.date}</Td><Td>{l.number}</Td><Td>{l.account}</Td><Td>{l.label}</Td>
                <Td className="text-end">{l.debit ? formatTnd(l.debit) : ""}</Td><Td className="text-end">{l.credit ? formatTnd(l.credit) : ""}</Td>
                <Td>{l.lettering && <button className="inline-flex items-center gap-1 text-xs text-text-3 hover:text-text" title={t("fs.unletter")}
                  onClick={() => undo.mutate(l.lettering!)}>{l.lettering} <Unlink className="h-3 w-3" /></button>}</Td>
              </tr>
            ))}
            {lines.data.length === 0 && <tr><Td colSpan={8} className="text-text-3">{t("fs.allLettered")}</Td></tr>}
          </TBody>
        </Table>
      ))}
    </div>
  );
}

// ---------------------------------------------------------------- Clôture
function ClosingTab() {
  const { t } = useI18n();
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";
  const qc = useQueryClient();
  const years = useQuery({ queryKey: ["fiscal-years"], queryFn: listFiscalYears, enabled: isAdmin });
  const [yearId, setYearId] = useState<number | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const year = years.data?.find((y) => y.id === yearId) ?? null;
  const result = useQuery({ queryKey: ["year-result", yearId], queryFn: () => getYearResult(yearId!), enabled: !!yearId });
  const [reserves, setReserves] = useState("0");
  const [dividends, setDividends] = useState("0");
  const [date, setDate] = useState(today());
  const done = () => { qc.invalidateQueries({ queryKey: ["fiscal-years"] }); qc.invalidateQueries({ queryKey: ["year-result"] }); qc.invalidateQueries({ queryKey: ["fs-bilan"] }); };
  const status = useMutation({ mutationFn: (s: string) => setFiscalYearStatus(yearId!, s), onSuccess: () => { setMsg(null); done(); }, onError: (e) => setMsg(errText(e, t("fs.error"))) });
  const allocate = useMutation({ mutationFn: () => allocateResult(yearId!, { reserves: Number(reserves), dividends: Number(dividends), date }),
    onSuccess: () => { setMsg(t("fs.allocated")); done(); }, onError: (e) => setMsg(errText(e, t("fs.error"))) });

  if (!isAdmin) return <p className="text-sm text-text-3">{t("fs.adminOnly")}</p>;
  const res = result.data?.result ?? 0;
  const retained = res > 0 ? res - Number(reserves || 0) - Number(dividends || 0) : res;
  return (
    <div className="max-w-3xl space-y-4">
      <p className="text-sm text-text-3">{t("fs.closingSub")}</p>
      <Field label={t("fs.year")}>
        <Select value={yearId ?? ""} onChange={(e) => setYearId(e.target.value ? Number(e.target.value) : null)} className="w-60">
          <option value="">—</option>
          {(years.data ?? []).map((y) => <option key={y.id} value={y.id}>{y.name} · {t(`fs.ys.${y.status}`)}</option>)}
        </Select>
      </Field>
      {year && (
        <div className="space-y-4 rounded-lg border border-stroke-soft p-4">
          <div className="flex flex-wrap items-center gap-3">
            <Badge tone={year.status === "open" ? "green" : "amber"}>{t(`fs.ys.${year.status}`)}</Badge>
            <span className="text-sm">{year.starts_on} → {year.ends_on}</span>
            {year.status === "open"
              ? <Button disabled={status.isPending} onClick={() => window.confirm(t("fs.closeConfirm")) && status.mutate("closed")}>{t("fs.close")}</Button>
              : !result.data?.allocation_entry_id && <Button variant="secondary" disabled={status.isPending} onClick={() => status.mutate("open")}>{t("fs.reopen")}</Button>}
          </div>
          {year.status !== "open" && result.data && (
            <div className="space-y-3">
              <p className="font-medium">{t("fs.yearResult")} {formatTnd(res)}</p>
              {result.data.allocation_entry_id ? <Badge tone="green">{t("fs.allocated")}</Badge> : res !== 0 && (
                <>
                  {res > 0 && (
                    <div className="grid gap-3 sm:grid-cols-3">
                      <Field label={t("fs.reserves")}><Input type="number" min={0} step="0.001" value={reserves} onChange={(e) => setReserves(e.target.value)} /></Field>
                      <Field label={t("fs.dividends")}><Input type="number" min={0} step="0.001" value={dividends} onChange={(e) => setDividends(e.target.value)} /></Field>
                      <Field label={t("fs.agoDate")}><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></Field>
                    </div>
                  )}
                  <p className="text-sm">{t("fs.retained")} {formatTnd(retained)}</p>
                  <Button disabled={allocate.isPending || retained < -0.0005} onClick={() => allocate.mutate()}>{t("fs.allocate")}</Button>
                </>
              )}
            </div>
          )}
        </div>
      )}
      {msg && <p className="text-sm text-text-2">{msg}</p>}
    </div>
  );
}
