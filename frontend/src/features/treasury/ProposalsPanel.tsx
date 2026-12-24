import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Sparkles } from "lucide-react";
import { acceptProposals, listProposals } from "@/api/bankingTools";
import { Button } from "@/components/ui/button";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

/** Bank lines with one certain explanation, confirmed together. Nothing is matched without the click. */
export function ProposalsPanel({ accountId, onChanged }: { accountId: number; onChanged: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [skipped, setSkipped] = useState<number[]>([]);
  const [error, setError] = useState("");
  const { data } = useQuery({ queryKey: ["match-proposals", accountId], queryFn: () => listProposals(accountId), enabled: !!accountId });
  const rows = data ?? [];
  const chosen = rows.filter((p) => !skipped.includes(p.transaction.id));

  const accept = useMutation({
    mutationFn: () => acceptProposals(accountId, chosen),
    onSuccess: (r) => {
      setError(r.errors.map((e) => e.detail).join(" "));
      qc.invalidateQueries({ queryKey: ["match-proposals"] });
      onChanged();
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("rec.couldNotMatch")),
  });

  if (!rows.length) return error ? <p className="text-sm text-danger">{error}</p> : null;

  return (
    <div className="erp-card space-y-3 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="flex items-center gap-2 text-sm font-medium"><Sparkles className="h-4 w-4" /> {t("bt.prop.title")}</p>
        <Button size="sm" onClick={() => accept.mutate()} disabled={!chosen.length || accept.isPending}>
          {t("bt.prop.accept")} ({chosen.length})
        </Button>
      </div>
      <p className="text-xs text-text-3">{t("bt.prop.hint")}</p>
      <ul className="max-h-72 space-y-1 overflow-y-auto text-sm">
        {rows.map(({ transaction: tx, suggestion: s }) => (
          <li key={tx.id} className="rounded-md bg-surface-2 p-2">
            <label className="flex items-start gap-2">
              <input type="checkbox" className="mt-1" checked={!skipped.includes(tx.id)}
                onChange={(e) => setSkipped((v) => (e.target.checked ? v.filter((x) => x !== tx.id) : [...v, tx.id]))} />
              <span className="flex-1">
                {tx.operation_date} · {tx.label || tx.reference || "—"}
                <span className="block text-xs text-text-3">→ {s.label}{s.date ? ` · ${s.date}` : ""}</span>
              </span>
              <span className={tx.direction === "credit" ? "text-positive" : "text-danger"}>{formatTnd(tx.amount)}</span>
            </label>
          </li>
        ))}
      </ul>
      {error && <p className="text-sm text-danger">{error}</p>}
    </div>
  );
}
