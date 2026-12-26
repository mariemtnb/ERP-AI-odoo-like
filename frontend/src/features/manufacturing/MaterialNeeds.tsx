import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { PackageCheck } from "lucide-react";
import { materialNeeds } from "@/api/manufacturing";
import { EmptyState } from "@/components/ui/empty-state";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { RequestSelected } from "@/features/purchaserequests/RequestSelected";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";

/** What the open work orders still need, and what is missing for them. */
export function MaterialNeeds() {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["needs"], queryFn: materialNeeds });
  const [picked, setPicked] = useState<number[]>([]);
  if (!q.data) return <TableSkeleton rows={4} />;
  if (!q.data.length) return <EmptyState icon={PackageCheck} title={t("mfg.noNeeds")} />;
  return (
    <div className="space-y-4">
      <RequestSelected reason={t("mfg.tab.needs")} lines={q.data.filter((n) => picked.includes(n.product)).map((n) => ({ product: n.product, quantity: n.missing }))} onDone={() => setPicked([])} />
      <Table filter={false}>
        <THead><tr><Th>{t("sc.select")}</Th><Th>{t("field.product")}</Th><Th className="text-end">{t("mfg.required")}</Th><Th className="text-end">{t("pr.stock")}</Th><Th className="text-end">{t("act.col.incoming")}</Th><Th className="text-end">{t("mfg.missing")}</Th><Th>{t("mfg.forOrders")}</Th><Th>{t("mfg.start_date")}</Th></tr></THead>
        <TBody>{q.data.map((n) => (
          <tr key={n.product}>
            <Td>{n.missing > 0 && <input type="checkbox" aria-label={`${t("sc.select")} ${n.name}`} checked={picked.includes(n.product)} onChange={(e) => setPicked((p) => (e.target.checked ? [...p, n.product] : p.filter((x) => x !== n.product)))} />}</Td>
            <Td><span className="font-medium">{n.name}</span> <span className="text-xs text-text-3">{n.sku}</span></Td>
            <Td className="text-end tnum">{n.needed}</Td><Td className="text-end tnum">{n.in_stock}</Td><Td className="text-end tnum">{n.incoming}</Td>
            <Td className={`text-end tnum font-semibold ${n.missing > 0 ? "text-danger" : ""}`}>{n.missing || "—"}</Td><Td className="text-xs">{n.orders.join(", ")}</Td><Td>{n.first_date ? dayLabel(n.first_date, lang) : "—"}</Td>
          </tr>))}</TBody>
      </Table>
    </div>
  );
}
