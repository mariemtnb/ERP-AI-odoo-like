import { useState } from "react";
import { Link } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CheckCircle2, Download, FileCode2, Trash2 } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  buildTejFile, deleteTejDeclaration, downloadTejFile, fileTejDeclaration, getTejMonth, getTejYear, setTejNumber,
  type TejDeclaration, type TejRow,
} from "@/api/tej";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const STATE_TONE: Record<string, string> = { pending: "amber", in_draft: "sky", filed: "green", cancelled: "neutral" };
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;
const today = () => new Date().toISOString().slice(0, 10);

export default function TejPage() {
  const { t } = useI18n();
  const now = new Date();
  const [year, setYear] = useState(now.getFullYear());
  const [month, setMonth] = useState<number | null>(null);
  const q = useQuery({ queryKey: ["tej", year], queryFn: () => getTejYear(year) });

  return (
    <div className="space-y-6">
      <PageHead title={t("tej.title")} sub={t("tej.sub")}>
        <Select className="w-28" aria-label={t("tej.year")} value={String(year)} onChange={(e) => { setYear(Number(e.target.value)); setMonth(null); }}>
          {[now.getFullYear() + 1, now.getFullYear(), now.getFullYear() - 1, now.getFullYear() - 2].filter((y) => y >= 2024)
            .map((y) => <option key={y} value={y}>{y}</option>)}
        </Select>
      </PageHead>

      {q.isLoading || !q.data ? <TableSkeleton rows={12} /> : (
        <Table>
          <THead><tr>
            <Th>{t("tej.month")}</Th><Th>{t("tej.deadline")}</Th><Th className="text-end">{t("tej.certificates")}</Th>
            <Th className="text-end">{t("tej.withheld")}</Th><Th>{t("decl.status")}</Th><Th className="text-end">{t("tej.fineAtRisk")}</Th>
          </tr></THead>
          <TBody>
            {q.data.months.map((m) => (
              <tr key={m.month} className={`cursor-pointer hover:bg-surface-2 ${month === m.month ? "bg-surface-2" : ""}`} onClick={() => setMonth(m.month)}>
                <Td className="font-medium">{m.period}</Td>
                <Td>{m.deadline}</Td>
                <Td className="text-end">{m.total}</Td>
                <Td className="text-end">{formatTnd(m.withholding)}</Td>
                <Td>
                  {m.total === 0 ? <span className="text-text-3">—</span>
                    : m.pending === 0 ? <Badge tone="green">{t("tej.allFiled")}</Badge>
                    : <Badge tone={m.late ? "red" : "amber"}>{m.late ? t("tej.late") : t("tej.toFile")} · {m.pending}</Badge>}
                </Td>
                <Td className="text-end">{m.pending > 0 ? formatTnd(m.fine_at_risk) : "—"}</Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      {month !== null && <MonthPanel year={year} month={month} />}
      <p className="text-xs text-text-3">{t("tej.howto")}</p>
    </div>
  );
}

function MonthPanel({ year, month }: { year: number; month: number }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["tej", year, month], queryFn: () => getTejMonth(year, month) });
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [modify, setModify] = useState<number[]>([]);
  const [cancel, setCancel] = useState<number[]>([]);
  const refresh = () => { qc.invalidateQueries({ queryKey: ["tej"] }); setModify([]); setCancel([]); };
  const fail = (e: unknown) => setMsg({ ok: false, text: errText(e, t("fs.error")) });

  const build = useMutation({
    mutationFn: (act: 0 | 1) => buildTejFile({ year, month, act, modify, cancel }),
    onSuccess: (d) => { setMsg({ ok: true, text: `${t("tej.built")} ${d.filename}` }); refresh(); downloadTejFile(d); },
    onError: fail,
  });
  const file = useMutation({
    mutationFn: ({ d, date, ref }: { d: TejDeclaration; date: string; ref: string }) => fileTejDeclaration(d.id, date, ref),
    onSuccess: () => { setMsg({ ok: true, text: t("tej.filedOk") }); refresh(); },
    onError: fail,
  });
  const remove = useMutation({ mutationFn: (d: TejDeclaration) => deleteTejDeclaration(d.id), onSuccess: refresh, onError: fail });
  const number = useMutation({
    mutationFn: ({ id, n }: { id: number; n: string }) => setTejNumber(id, n),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["tej", year, month] }),
    onError: fail,
  });
  const busy = build.isPending || file.isPending || remove.isPending;

  if (q.isLoading || !q.data) return <TableSkeleton rows={4} />;
  const m = q.data;
  const filedBefore = m.declarations.some((d) => d.status === "filed");
  const draft = m.declarations.find((d) => d.status === "draft");
  const blocked = m.company_issues.length > 0 || m.rows.some((r) => r.state === "pending" && r.issues.length > 0);
  const toggle = (list: number[], set: (v: number[]) => void, id: number) => set(list.includes(id) ? list.filter((x) => x !== id) : [...list, id]);

  return (
    <section className="erp-card space-y-4 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 className="font-semibold">{t("tej.monthTitle")} {String(month).padStart(2, "0")}/{year}</h3>
          <p className="text-xs text-text-3">
            {t("tej.deadline")} {m.deadline} · {m.counts.total} {t("tej.certificates").toLowerCase()} · {t("tej.withheld")} {formatTnd(m.total_withholding)}
            {m.counts.pending > 0 && <> · <span className={m.late ? "text-danger" : ""}>{t("tej.fineAtRisk")} {formatTnd(m.fine_at_risk)}</span></>}
          </p>
        </div>
        {!draft && (
          <div className="flex gap-2">
            {!filedBefore
              ? <Button disabled={busy || blocked || m.counts.pending === 0} onClick={() => build.mutate(0)}><FileCode2 className="h-4 w-4" /> {t("tej.buildInitial")}</Button>
              : <Button disabled={busy || blocked || (m.counts.pending === 0 && modify.length === 0 && cancel.length === 0)} onClick={() => build.mutate(1)}>
                  <FileCode2 className="h-4 w-4" /> {t("tej.buildRect")}</Button>}
          </div>
        )}
      </div>

      {m.company_issues.length > 0 && (
        <p className="text-sm text-danger">{m.company_issues.map((i) => t(`tej.issue.${i}`)).join(" · ")} — <Link to="/settings/localization" className="underline">{t("ei.changeSettings")}</Link></p>
      )}
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}

      <Table>
        <THead><tr>
          <Th>{t("tej.certificate")}</Th><Th>{t("fs.date")}</Th><Th>{t("tej.beneficiary")}</Th><Th>{t("tej.operationCode")}</Th>
          <Th className="text-end">{t("tej.gross")}</Th><Th className="text-end">{t("tej.withheld")}</Th><Th>{t("decl.status")}</Th>
          <Th>{t("tej.tejNumber")}</Th>{filedBefore && !draft && <Th>{t("tej.correct")}</Th>}
        </tr></THead>
        <TBody>
          {m.rows.map((r: TejRow) => (
            <tr key={r.payment_id}>
              <Td className="font-medium">{r.certificate_number}<div className="text-xs text-text-3">{r.payment_number}</div></Td>
              <Td>{r.date}</Td>
              <Td>
                {r.supplier_id ? <Link to="/suppliers" className="hover:underline">{r.supplier_name}</Link> : "—"}
                {r.issues.length > 0 && <div className="max-w-xs text-xs text-danger">{r.issues.map((i) => t(`tej.issue.${i}`)).join(" · ")}</div>}
              </Td>
              <Td className="font-mono text-xs">{r.operation_code ?? "—"}</Td>
              <Td className="text-end">{formatTnd(r.gross)}</Td>
              <Td className="text-end">{formatTnd(r.withholding)}</Td>
              <Td><Badge tone={STATE_TONE[r.state]}>{t(`tej.st.${r.state}`)}</Badge></Td>
              <Td>
                {r.state === "filed"
                  ? <Input className="h-8 w-40 font-mono text-xs" defaultValue={r.tej_number} placeholder="—" aria-label={t("tej.tejNumber")}
                      onBlur={(e) => e.target.value !== r.tej_number && number.mutate({ id: r.payment_id, n: e.target.value })} />
                  : <span className="text-text-3">—</span>}
              </Td>
              {filedBefore && !draft && (
                <Td>
                  {r.state === "filed" && (
                    <div className="flex gap-3 text-xs">
                      <label className="flex items-center gap-1"><input type="checkbox" checked={modify.includes(r.payment_id)}
                        disabled={cancel.includes(r.payment_id)} onChange={() => toggle(modify, setModify, r.payment_id)} />{t("tej.modify")}</label>
                      <label className="flex items-center gap-1"><input type="checkbox" checked={cancel.includes(r.payment_id)}
                        disabled={modify.includes(r.payment_id)} onChange={() => toggle(cancel, setCancel, r.payment_id)} />{t("tej.cancel")}</label>
                    </div>
                  )}
                </Td>
              )}
            </tr>
          ))}
          {m.rows.length === 0 && <tr><Td colSpan={9} className="text-text-3">{t("tej.none")}</Td></tr>}
        </TBody>
      </Table>

      {m.declarations.length > 0 && (
        <div className="space-y-2">
          <h4 className="text-sm font-semibold">{t("tej.files")}</h4>
          {m.declarations.map((d) => <DeclarationLine key={d.id} d={d} busy={busy}
            onFile={(date, ref) => file.mutate({ d, date, ref })} onDelete={() => window.confirm(t("tej.deleteConfirm")) && remove.mutate(d)} />)}
        </div>
      )}
    </section>
  );
}

function DeclarationLine({ d, busy, onFile, onDelete }: { d: TejDeclaration; busy: boolean; onFile: (date: string, ref: string) => void; onDelete: () => void }) {
  const { t } = useI18n();
  const [date, setDate] = useState(today());
  const [ref, setRef] = useState("");

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-border p-2 text-sm">
      <span className="font-mono text-xs">{d.filename}</span>
      <Badge tone={d.act === 0 ? "sky" : "amber"}>{t(d.act === 0 ? "tej.initial" : "tej.rectificative")}</Badge>
      <span className="text-xs text-text-3">
        +{d.added_count} · ~{d.modified_count} · ×{d.cancelled_count} · {formatTnd(Number(d.total_withholding))}
      </span>
      <Button size="sm" variant="ghost" title={t("ei.download")} onClick={() => downloadTejFile(d)}><Download className="h-4 w-4" /></Button>
      {d.status === "filed" ? (
        <Badge tone="green">{t("tej.filedOn")} {d.filed_at}{d.filed_reference ? ` · ${d.filed_reference}` : ""}</Badge>
      ) : (
        <span className="ms-auto flex flex-wrap items-center gap-2">
          <Input type="date" className="h-8 w-36" value={date} max={today()} onChange={(e) => setDate(e.target.value)} aria-label={t("tej.filedAt")} />
          <Input className="h-8 w-40" value={ref} placeholder={t("tej.reference")} onChange={(e) => setRef(e.target.value)} aria-label={t("tej.reference")} />
          <Button size="sm" disabled={busy} onClick={() => onFile(date, ref)}><CheckCircle2 className="h-4 w-4" /> {t("tej.markFiled")}</Button>
          <Button size="sm" variant="ghost" disabled={busy} title={t("tej.delete")} onClick={onDelete}><Trash2 className="h-4 w-4" /></Button>
        </span>
      )}
    </div>
  );
}
