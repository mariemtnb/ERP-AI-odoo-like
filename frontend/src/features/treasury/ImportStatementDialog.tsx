import { useRef, useState } from "react";
import { useMutation } from "@tanstack/react-query";
import {
  STATEMENT_COLUMNS, importStatement, previewStatement,
  type StatementMapping, type StatementPreview,
} from "@/api/bankingTools";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

/** Import a CSV or Excel statement, correcting which column is which when needed. */
export function ImportStatementDialog({ open, onClose, accounts, onImported }: {
  open: boolean;
  onClose: () => void;
  accounts: { id: number; label: string }[];
  onImported: () => void;
}) {
  const { t } = useI18n();
  const [chosen, setChosen] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [data, setData] = useState<StatementPreview | null>(null);
  // Kept apart from the preview: a second change must not wait for, or undo, the first.
  const [mapping, setMapping] = useState<StatementMapping | null>(null);
  const latest = useRef(0);
  const [editing, setEditing] = useState(false);
  const [save, setSave] = useState(true);
  const [error, setError] = useState("");
  const accountId = chosen || (accounts.length === 1 ? String(accounts[0].id) : "");

  const preview = useMutation({
    mutationFn: (v: { account: string; file: File; mapping?: StatementMapping; seq: number }) => previewStatement(Number(v.account), v.file, v.mapping),
    onSuccess: (d, v) => {
      if (v.seq !== latest.current) return;
      setData(d);
      setError("");
      if (!v.mapping) {
        setMapping(d.mapping);
        setEditing(!!d.problem);
      }
    },
    onError: (e: any, v) => {
      if (v.seq !== latest.current) return;
      setError(e?.response?.data?.detail ?? t("bnk.couldNotRead"));
    },
  });
  const run = useMutation({
    mutationFn: () => importStatement(Number(accountId), file!, mapping!, save),
    onSuccess: () => {
      setError("");
      onImported();
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("bnk.importFailed")),
  });

  function start(account: string, f: File | null) {
    run.reset();
    setData(null);
    setMapping(null);
    latest.current++;
    if (account && f) preview.mutate({ account, file: f, seq: latest.current });
  }
  function change(patch: Partial<StatementMapping>) {
    if (!mapping || !file) return;
    const next = { ...mapping, ...patch };
    setMapping(next);
    preview.mutate({ account: accountId, file, mapping: next, seq: ++latest.current });
  }

  const m = mapping;
  const headers = data?.grid[m?.header_row ?? 0] ?? [];
  const width = Math.max(0, ...(data?.grid ?? []).map((r) => r.length));

  return (
    <Dialog open={open} onClose={onClose} title={t("bnk.importTitle")} className="max-w-3xl">
      <div className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <Label htmlFor="im-account">{t("bnk.bankAccount")}</Label>
            <Select id="im-account" value={accountId} onChange={(e) => { setChosen(e.target.value); start(e.target.value, file); }}>
              <option value="">{t("pay.choose")}</option>
              {accounts.map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="im-file">{t("bt.statementFile")}</Label>
            <input id="im-file" type="file" accept=".csv,.txt,.xlsx" className="block w-full text-sm text-text-2"
              onChange={(e) => { const f = e.target.files?.[0] ?? null; setFile(f); start(accountId, f); }} />
          </div>
        </div>
        <p className="text-xs text-text-3">{t("bt.statementHint")}</p>

        {data && m && (
          <>
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-text-2">
              <span>
                {data.count} {t("bt.linesRead")}
                {data.ignored > 0 && ` · ${data.ignored} ${t("bt.linesIgnored")}`}
                {data.saved_mapping && ` · ${t("bt.savedMapping")}`}
              </span>
              <Button size="sm" variant="ghost" onClick={() => setEditing((v) => !v)}>{t("bt.columns")}</Button>
            </div>
            {data.problem && <p className="text-sm text-warning">{t("bt.mapColumns")}</p>}

            {editing && (
              <div className="space-y-3 rounded-md bg-surface-2 p-3">
                <div className="grid gap-3 sm:grid-cols-3">
                  <div className="space-y-1.5">
                    <Label htmlFor="im-row">{t("bt.headerRow")}</Label>
                    <Select id="im-row" value={m.header_row} onChange={(e) => change({ header_row: Number(e.target.value) })}>
                      {data.grid.map((r, i) => <option key={i} value={i}>{i + 1} · {r.filter(Boolean).join(" | ").slice(0, 50)}</option>)}
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label htmlFor="im-dates">{t("bt.dateFormat")}</Label>
                    <Select id="im-dates" value={m.date_format} onChange={(e) => change({ date_format: e.target.value as StatementMapping["date_format"] })}>
                      <option value="auto">{t("bt.dateAuto")}</option>
                      <option value="dmy">31/12/2026</option>
                      <option value="mdy">12/31/2026</option>
                      <option value="ymd">2026-12-31</option>
                    </Select>
                  </div>
                  {STATEMENT_COLUMNS.map((c) => (
                    <div key={c} className="space-y-1.5">
                      <Label htmlFor={`im-${c}`}>{t(`bt.col.${c}`)}</Label>
                      <Select id={`im-${c}`} value={m.columns[c] ?? ""}
                        onChange={(e) => change({ columns: { ...m.columns, [c]: e.target.value === "" ? null : Number(e.target.value) } })}>
                        <option value="">—</option>
                        {Array.from({ length: width }, (_, i) => (
                          <option key={i} value={i}>{i + 1} · {headers[i] || t("bt.noHeader")}</option>
                        ))}
                      </Select>
                    </div>
                  ))}
                </div>
                <label className="flex items-center gap-2 text-sm text-text-2">
                  <input type="checkbox" checked={m.inverted} onChange={(e) => change({ inverted: e.target.checked })} />
                  {t("bt.inverted")}
                </label>
                <label className="flex items-center gap-2 text-sm text-text-2">
                  <input type="checkbox" checked={save} onChange={(e) => setSave(e.target.checked)} />
                  {t("bt.saveMapping")}
                </label>
              </div>
            )}

            {data.rows.length > 0 && (
              <Table>
                <THead>
                  <tr>
                    <Th>{t("common.date")}</Th><Th>{t("bnk.labelCol")}</Th><Th>{t("bnk.reference")}</Th>
                    <Th className="text-right">{t("subs.amount")}</Th>
                  </tr>
                </THead>
                <TBody>
                  {data.rows.slice(0, 6).map((r, i) => (
                    <tr key={i}>
                      <Td className="whitespace-nowrap">{r.operation_date}</Td><Td>{r.label}</Td><Td>{r.reference}</Td>
                      <Td className={`text-right ${r.amount < 0 ? "text-danger" : "text-positive"}`}>{formatTnd(r.amount)}</Td>
                    </tr>
                  ))}
                </TBody>
              </Table>
            )}
          </>
        )}

        {run.data && (
          <p className="rounded-md bg-surface-2 p-3 text-sm text-positive">
            {t("bnk.importedPrefix")} {run.data.imported} {t("bnk.linesWord")}
            {run.data.skipped > 0 && ` · ${run.data.skipped} ${t("bnk.skippedWord")}`}. {t("bt.nextReconcile")}
          </p>
        )}
        {error && <p className="text-sm text-danger">{error}</p>}

        <Button className="w-full" onClick={() => run.mutate()}
          disabled={!accountId || !file || !data?.count || !!run.data || run.isPending || preview.isPending}>
          {run.isPending ? t("bnk.importing") : t("bnk.import")}
        </Button>
        <p className="text-xs text-text-3">{t("bnk.reimportSafe")}</p>
      </div>
    </Dialog>
  );
}
