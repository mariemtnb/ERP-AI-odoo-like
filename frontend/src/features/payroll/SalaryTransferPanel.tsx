import { today } from "@/lib/dates";
import { useState } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { FileDown, FileText } from "lucide-react";
import { downloadSalaryTransfer, previewSalaryTransfer } from "@/api/bankingTools";
import { listBankAccounts } from "@/api/tunisia";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

/** The bank's salary file and the signed order, once every RIB is right. */
export function SalaryTransferPanel({ runId, period }: { runId: number; period: string }) {
  const { t } = useI18n();
  const [chosen, setChosen] = useState("");
  const [date, setDate] = useState(today());
  const [label, setLabel] = useState(`SALAIRE ${period.slice(5, 7)}/${period.slice(0, 4)}`);
  const [error, setError] = useState("");
  const { data: accounts } = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts({ active_only: true }) });
  const accountId = Number(chosen || (accounts?.[0]?.id ?? 0));
  const { data, error: loadError } = useQuery({
    queryKey: ["salary-transfer", runId, accountId],
    queryFn: () => previewSalaryTransfer(runId, accountId),
    enabled: !!accountId,
  });
  const get = useMutation({
    mutationFn: (kind: "file" | "pdf") => downloadSalaryTransfer(runId, { bank_account: accountId, date, label, export: kind }),
    onSuccess: () => setError(""),
    onError: (e: any) => setError(e?.message ?? t("bt.downloadError")),
  });
  const blocked = !data || !data.count || data.problems.length > 0 || get.isPending;

  return (
    <div className="space-y-3 rounded-md bg-surface-2 p-3">
      <p className="text-sm font-medium">{t("bt.sal.title")}</p>
      {accounts && accounts.length === 0 && <p className="text-sm text-text-3">{t("bnk.noAccount")}</p>}
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="space-y-1.5">
          <Label htmlFor="st-account">{t("bt.sal.from")}</Label>
          <Select id="st-account" value={accountId || ""} onChange={(e) => setChosen(e.target.value)}>
            {(accounts ?? []).map((a) => <option key={a.id} value={a.id}>{a.label} · {a.bank_name}</option>)}
          </Select>
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="st-date">{t("bt.sal.date")}</Label>
          <Input id="st-date" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="st-label">{t("bt.sal.label")}</Label>
          <Input id="st-label" value={label} maxLength={60} onChange={(e) => setLabel(e.target.value)} />
        </div>
      </div>
      {data && <p className="text-sm text-text-2">{data.count} {t("bt.sal.transfers")} · <strong>{formatTnd(data.total)}</strong></p>}
      {data && data.problems.length > 0 && (
        <div className="text-sm text-warning">
          <p>{t("bt.sal.fix")}</p>
          <ul className="list-disc ps-5">
            {data.problems.map((p, i) => <li key={i}>{p.who} — {t(`bt.sal.${p.problem}`)}</li>)}
          </ul>
        </div>
      )}
      {(error || loadError) && <p className="text-sm text-danger">{error || ((loadError as any)?.response?.data?.detail ?? t("bt.downloadError"))}</p>}
      <div className="flex flex-wrap gap-2">
        <Button size="sm" disabled={blocked} onClick={() => get.mutate("file")}><FileDown className="h-4 w-4" /> {t("bt.sal.file")}</Button>
        <Button size="sm" variant="secondary" disabled={blocked} onClick={() => get.mutate("pdf")}><FileText className="h-4 w-4" /> {t("bt.sal.order")}</Button>
      </div>
      <p className="text-xs text-text-3">{t("bt.sal.hint")}</p>
    </div>
  );
}
