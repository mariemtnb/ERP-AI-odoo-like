import { useMutation, useQueryClient } from "@tanstack/react-query";
import { createRequest } from "@/api/activity";
import { Button } from "@/components/ui/button";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";

/** Turns what a plan says is missing into one purchase request. */
export function RequestSelected({ lines, reason, onDone }: { lines: { product: number; quantity: number }[]; reason: string; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const m = useMutation({ mutationFn: () => createRequest({ reason, needed_by: null, lines }), onSuccess: () => { qc.invalidateQueries({ queryKey: ["purchase-requests"] }); onDone(); } });
  return (
    <div className="flex flex-wrap items-center gap-3">
      <Button disabled={!lines.length} loading={m.isPending} onClick={() => m.mutate()}>{t("sc.request").replace("{n}", String(lines.length))}</Button>
      {m.data && !lines.length && <span role="status" className="text-sm text-text-2">{t("sc.created").replace("{n}", m.data.number)}</span>}
      {m.error && <span role="alert" className="text-sm text-danger">{apiError(m.error, t("common.requestFailed"))}</span>}
    </div>
  );
}
