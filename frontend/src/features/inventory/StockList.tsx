import { useQuery } from "@tanstack/react-query";
import { ArrowLeftRight, Boxes } from "lucide-react";
import { listStock } from "@/api/catalog";
import { listWarehouses } from "@/api/crm";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, Pager } from "@/components/ui/filter-bar";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { ProductThumb } from "@/features/products/ProductImage";
import { specText } from "@/features/products/specs";
import { useProductFilter } from "@/features/products/useProductFilter";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

/** Where the stock is: every product with its picture, specifications, quantity and place. */
export function StockList({ onMove }: { onMove?: (product: number) => void }) {
  const { t } = useI18n();
  const filter = useProductFilter();
  const params = { ...filter.params, is_active: "true", page_size: 50 };
  const { data, isLoading } = useQuery({ queryKey: ["products", "stock", params], queryFn: () => listStock(params), placeholderData: (p) => p });
  const { data: warehouses = [] } = useQuery({ queryKey: ["warehouses"], queryFn: listWarehouses });
  if (isLoading || !data) return <TableSkeleton rows={8} />;

  return (
    <div>
      <dl className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {[[t("stk.refs"), String(data.count)], [t("stk.pieces"), data.totals.pieces.toLocaleString("fr-TN")], [t("stk.toReorder"), String(data.totals.low)], [t("stk.value"), formatTnd(data.totals.value)]].map(([k, v]) => (
          <div key={k} className="rounded-xl bg-surface p-4 shadow-2 ring-1 ring-inset ring-white/[0.045]"><dt className="text-xs text-text-3">{k}</dt><dd className="mt-1 text-xl font-semibold tabular-nums">{v}</dd></div>
        ))}
      </dl>
      <FilterBar {...filter.bar} count={data.count} defs={[...filter.defs, { key: "warehouse", type: "select", label: t("inv.warehouse"), options: warehouses.map((w) => ({ value: String(w.id), label: w.name })) }]} />
      {data.results.length === 0 ? <EmptyState icon={Boxes} title={t("stk.none")} /> : (
        <Table filter={false}>
          <THead><tr><Th>{t("img.col")}</Th><Th>{t("field.product")}</Th><Th>{t("stk.specs")}</Th><Th className="text-end">{t("stk.qty")}</Th><Th>{t("stk.level")}</Th><Th className="text-end">{t("stk.min")}</Th><Th>{t("stk.where")}</Th>{onMove && <Th />}</tr></THead>
          <TBody>
            {data.results.map((p) => {
              const left = Number(p.quantity_in_stock);
              const level = left <= 0 ? "out" : p.is_low_stock ? "low" : "ok";
              return (
                <tr key={p.id}>
                  <Td className="py-2"><ProductThumb product={p} /></Td>
                  <Td><span className="font-medium text-text">{p.name}</span><div className="text-xs text-text-3">{[p.sku, p.category_name].filter(Boolean).join(" · ")}</div></Td>
                  <Td className="max-w-xs text-xs">{specText(p, filter.categories) || "—"}</Td>
                  <Td className="whitespace-nowrap text-end text-base font-semibold text-text">{left} <span className="text-xs font-normal text-text-3">{p.unit}</span></Td>
                  <Td><Badge tone={{ out: "red", low: "amber", ok: "green" }[level]}>{t(`stk.${level}`)}</Badge></Td>
                  <Td className="text-end">{Number(p.min_stock_level)}</Td>
                  <Td className="text-xs">{(p.warehouses ?? []).map((w) => <div key={w.id}>{w.name} : <strong>{Number(w.quantity)}</strong></div>)}{!p.warehouses?.length && "—"}</Td>
                  {onMove && <Td className="text-end"><Button size="icon" variant="ghost" aria-label={t("stk.move")} onClick={() => onMove(p.id)}><ArrowLeftRight className="h-4 w-4" /></Button></Td>}
                </tr>
              );
            })}
          </TBody>
        </Table>
      )}
      <Pager page={filter.page} count={data.count} pageSize={50} onPage={filter.setPage} />
    </div>
  );
}
