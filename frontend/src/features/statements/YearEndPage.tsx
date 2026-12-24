import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Download, FileArchive, FileText, Save } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  NOTE_KEYS, downloadIncomeStatement, downloadLiasse, downloadNotes, downloadPack, getNotes, getYearEnd, saveNote,
  type NoteKey,
} from "@/api/yearEnd";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

export default function YearEndPage() {
  const { t } = useI18n();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear - (new Date().getMonth() < 6 ? 1 : 0));
  const [tab, setTab] = useState<"statements" | "notes" | "filing">("statements");
  const q = useQuery({ queryKey: ["year-end", year], queryFn: () => getYearEnd(year) });

  return (
    <div className="space-y-6">
      <PageHead title={t("ye.title")} sub={t("ye.sub")}>
        <Select className="w-28" aria-label={t("tej.year")} value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
          {[thisYear, thisYear - 1, thisYear - 2, thisYear - 3].map((y) => <option key={y} value={y}>{y}</option>)}
        </Select>
      </PageHead>

      <Segmented<"statements" | "notes" | "filing"> id="ye-tabs" value={tab} onChange={setTab}
        options={(["statements", "notes", "filing"] as const).map((k) => ({ value: k, label: t(`ye.tab.${k}`) }))} />

      {q.isLoading || !q.data ? <TableSkeleton rows={8} /> : (
        <>
          {tab === "statements" && (
            <section className="space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-text-2">{t("ye.isSub")} — {q.data.start} → {q.data.end}</p>
                <Button size="sm" variant="secondary" onClick={() => downloadIncomeStatement(year)}><FileText className="h-4 w-4" /> PDF</Button>
              </div>
              <Table>
                <THead><tr><Th>{t("ye.heading")}</Th><Th className="text-end">{year}</Th><Th className="text-end">{year - 1}</Th></tr></THead>
                <TBody>
                  {q.data.income_statement.map((r) => (
                    <tr key={r.code} className={r.total ? "bg-surface-2 font-medium" : ""}>
                      <Td className={r.total ? "" : "ps-8"}>{r.label} <span className="text-xs text-text-3">{r.code}</span></Td>
                      <Td className="text-end">{formatTnd(r.n)}</Td>
                      <Td className="text-end">{formatTnd(r.p)}</Td>
                    </tr>
                  ))}
                </TBody>
              </Table>
              <p className="text-xs text-text-3">{t("ye.isNote")} <Link to="/statements" className="underline">{t("nav.statements")}</Link></p>
            </section>
          )}

          {tab === "notes" && <NotesTab year={year} />}

          {tab === "filing" && <FilingTab year={year} data={q.data} />}
        </>
      )}
    </div>
  );
}

function NotesTab({ year }: { year: number }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["year-end-notes", year], queryFn: () => getNotes(year) });
  const [drafts, setDrafts] = useState<Partial<Record<NoteKey, string>>>({});
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  useEffect(() => setDrafts({}), [year]);
  const save = useMutation({
    mutationFn: (k: NoteKey) => saveNote(year, k, drafts[k] ?? ""),
    onSuccess: (n, k) => { qc.setQueryData(["year-end-notes", year], n); setDrafts((d) => { const x = { ...d }; delete x[k]; return x; }); setMsg({ ok: true, text: t("cnt.saved") }); },
    onError: (e) => setMsg({ ok: false, text: errText(e, t("fs.error")) }),
  });
  if (q.isLoading || !q.data) return <TableSkeleton rows={5} />;
  const n = q.data;

  return (
    <section className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-text-2">{t("ye.notesSub")}</p>
        <Button size="sm" variant="secondary" onClick={() => downloadNotes(year)}><FileText className="h-4 w-4" /> PDF</Button>
      </div>
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}
      {NOTE_KEYS.map((k) => (
        <div key={k} className="space-y-1.5">
          <div className="flex items-center justify-between">
            <Label htmlFor={`note-${k}`}>{t(`ye.note.${k}`)}</Label>
            {drafts[k] !== undefined && <Button size="sm" disabled={save.isPending} onClick={() => save.mutate(k)}><Save className="h-3.5 w-3.5" /> {t("common.save")}</Button>}
          </div>
          <textarea id={`note-${k}`} rows={k === "policies" ? 6 : 3}
            className="w-full rounded-md border border-border bg-surface-2 p-2 text-sm"
            value={drafts[k] ?? n.texts[k]} onChange={(e) => setDrafts((d) => ({ ...d, [k]: e.target.value }))} />
        </div>
      ))}
      <div className="grid gap-3 sm:grid-cols-4">
        <Stat label={t("ye.generated.assets")} value={String(n.fixed_assets.rows.length)} />
        <Stat label={t("ye.generated.provisions")} value={String(n.provisions.length)} />
        <Stat label={t("ye.generated.debts")} value={String(n.debts.length)} />
        <Stat label={t("ye.generated.commitments")} value={formatTnd(n.commitments.discounted_bills + n.commitments.leasing_rents)} />
      </div>
      <p className="text-xs text-text-3">{t("ye.generatedHint")}</p>
    </section>
  );
}

function FilingTab({ year, data }: { year: number; data: Awaited<ReturnType<typeof getYearEnd>> }) {
  const { t } = useI18n();
  const [nature, setNature] = useState<"P" | "D">("D");
  const [act, setAct] = useState(0);
  const [msg, setMsg] = useState("");
  const balanced = Math.abs(data.checks.total_assets - data.checks.total_liabilities) < 0.0005;
  const ok = !data.liasse_error && data.files.every((f) => f.errors.length === 0);

  return (
    <section className="space-y-5">
      <div className="grid gap-3 sm:grid-cols-3">
        <Stat label={t("ye.check.balance")} value={`${formatTnd(data.checks.total_assets)}`} tone={balanced ? "green" : "red"} sub={balanced ? t("fs.balanced") : formatTnd(data.checks.total_assets - data.checks.total_liabilities)} />
        <Stat label={t("ye.check.cash")} value={formatTnd(data.checks.cash_change)} sub={`${t("ye.check.cashOther")} ${formatTnd(data.checks.cash_other)}`} />
        <Stat label={t("ye.check.unit")} value={t(`ye.unit.${data.unit}`)} sub={<Link to="/settings/localization" className="underline">{t("ei.changeSettings")}</Link>} />
      </div>
      {data.unmapped.length > 0 && <p className="text-sm text-amber-500">{t("ye.unmapped")} {data.unmapped.join(", ")}</p>}

      <div className="erp-card space-y-3 p-4">
        <h3 className="font-semibold">{t("ye.liasse")}</h3>
        <p className="text-xs text-text-3">{t("ye.liasseHint")}</p>
        {data.liasse_error ? (
          <p className="text-sm text-danger">
            {data.liasse_error_code === "matricule" ? t("ye.mfIncomplete") : data.liasse_error}{" "}
            <Link to="/settings/localization" className="underline">{t("ei.changeSettings")}</Link>
          </p>
        ) : (
          <Table>
            <THead><tr><Th>{t("ye.form")}</Th><Th>{t("ye.file")}</Th><Th>{t("decl.status")}</Th></tr></THead>
            <TBody>
              {data.files.map((f) => (
                <tr key={f.form}>
                  <Td>{f.form} — {f.label}</Td>
                  <Td className="font-mono text-xs">{f.filename}</Td>
                  <Td>{f.errors.length === 0 ? <Badge tone="green">{t("ye.valid")}</Badge>
                    : <span className="text-xs text-danger">{f.errors.slice(0, 2).join(" · ")}</span>}</Td>
                </tr>
              ))}
            </TBody>
          </Table>
        )}
        <div className="flex flex-wrap items-end gap-3">
          <div className="space-y-1.5">
            <Label htmlFor="ye-nature">{t("ye.nature")}</Label>
            <Select id="ye-nature" value={nature} onChange={(e) => setNature(e.target.value as "P" | "D")}>
              <option value="D">{t("ye.nature.D")}</option><option value="P">{t("ye.nature.P")}</option>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="ye-act">{t("ye.act")}</Label>
            <Select id="ye-act" value={String(act)} onChange={(e) => setAct(Number(e.target.value))}>
              {[0, 1, 2].map((a) => <option key={a} value={a}>{t(`ye.act.${a}`)}</option>)}
            </Select>
          </div>
          <Button disabled={!ok} onClick={() => downloadLiasse(year, nature, act).catch((e) => setMsg(errText(e, t("fs.error"))))}>
            <Download className="h-4 w-4" /> {t("ye.downloadLiasse")}
          </Button>
        </div>
        {msg && <p className="text-sm text-danger">{msg}</p>}
      </div>

      <div className="erp-card space-y-3 p-4">
        <h3 className="font-semibold">{t("ye.rne")}</h3>
        <p className="text-xs text-text-3">{t("ye.rneHint").replace("{date}", data.deadlines.rne)}</p>
        <Button variant="secondary" onClick={() => downloadPack(year)}><FileArchive className="h-4 w-4" /> {t("ye.downloadPack")}</Button>
      </div>
      <p className="text-xs text-text-3">{t("ye.f6005")}</p>
    </section>
  );
}

function Stat({ label, value, sub, tone }: { label: string; value: string; sub?: React.ReactNode; tone?: string }) {
  return (
    <div className="erp-card space-y-1 p-4">
      <div className="flex items-center justify-between"><span className="text-xs uppercase text-text-3">{label}</span>{tone && <Badge tone={tone}>{tone === "green" ? "✓" : "!"}</Badge>}</div>
      <p className="text-sm font-medium">{value}</p>
      {sub && <p className="text-xs text-text-3">{sub}</p>}
    </div>
  );
}
