import { useMutation, useQueryClient } from "@tanstack/react-query";
import { updateWarehouse } from "@/api/crm";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import type { Warehouse } from "@/types";

/** How many steps each warehouse receives and delivers in. */
export function RoutesCard({ warehouses }: { warehouses: Warehouse[] }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const save = useMutation({
    mutationFn: ({ id, ...input }: { id: number; reception_steps?: number; delivery_steps?: number }) => updateWarehouse(id, input),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["warehouses"] }),
  });

  return (
    <Card>
      <CardHeader><CardTitle>{t("wt.routes")}</CardTitle></CardHeader>
      <CardContent className="space-y-3 text-sm">
        <p className="text-text-2">{t("wt.routesHint")}</p>
        {warehouses.filter((w) => w.is_active).map((w) => (
          <div key={w.id} className="grid items-end gap-3 border-t border-[color:var(--border)] pt-3 sm:grid-cols-3">
            <strong className="self-center">{w.name}</strong>
            {(["reception", "delivery"] as const).map((way) => (
              <label key={way} className="text-xs text-text-3">{t(`wt.${way}`)}
                <Select value={w[`${way}_steps`]} disabled={save.isPending}
                  onChange={(e) => save.mutate({ id: w.id, [`${way}_steps`]: Number(e.target.value) })}>
                  {[1, 2, 3].map((n) => <option key={n} value={n}>{t(`wt.${way}.${n}`)}</option>)}
                </Select>
              </label>
            ))}
          </div>
        ))}
        {save.isError && <p role="alert" className="text-danger">{(save.error as any)?.response?.data?.detail ?? t("docs.actionFailed")}</p>}
      </CardContent>
    </Card>
  );
}
