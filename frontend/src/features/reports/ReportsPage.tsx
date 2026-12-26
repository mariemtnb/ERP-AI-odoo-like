import { ActivityReport } from "@/features/activity/ActivityReport";
import type { ReportKind } from "@/api/activity";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { amount } from "@/lib/tnLabels";
import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Download, FileSearch } from "lucide-react";
import { downloadReportPdf, getReport } from "@/api/reports";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { Segmented } from "@/components/ui/segmented";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { cn } from "@/lib/utils";
import { PeriodPicker } from "@/components/ui/period-picker";
import { useI18n } from "@/lib/i18n";
import { isValid, thisMonth } from "@/lib/period";

type Money = "sales" | "purchases" | "stock";
const ACTIVITY = ["customers", "suppliers", "employees", "production", "maintenance", "parts", "remarks"] as const satisfies readonly ReportKind[];
type Kind = Money | (typeof ACTIVITY)[number];
const isActivity = (k: Kind): k is (typeof ACTIVITY)[number] => (ACTIVITY as readonly string[]).includes(k);


export default function ReportsPage() {
  const { t } = useI18n();
  const kinds: { key: Kind; label: string }[] = [
    { key: "sales", label: t("rep.kind.sales") },
    { key: "purchases", label: t("rep.kind.purchases") },
    { key: "stock", label: t("rep.kind.stock") },
    ...ACTIVITY.map((key) => ({ key, label: t(`act.title.${key}`) })),
  ];
  const [kind, setKind] = useState<Kind>("sales");
  const [period, setPeriod] = useState(thisMonth);
  const { from, to } = period;
  const dated = kind !== "stock";
  const params = dated ? { from, to } : {};

  const { data, isLoading } = useQuery({
    queryKey: ["report", kind, from, to],
    queryFn: () => getReport(kind as Money, params),
    enabled: !isActivity(kind) && (!dated || isValid(period)),
  });

  const tabs = <Segmented id="report-kind" options={kinds.map((k) => ({ value: k.key, label: k.label }))} value={kind} onChange={setKind} />;
  if (isActivity(kind)) {
    return (
      <div className="space-y-6">
        {tabs}
        <ActivityReport key={kind} kind={kind} params={{ from, to }} enabled={isValid(period)} tools={<PeriodPicker value={period} onChange={setPeriod} modes={["month", "quarter", "year", "dates"]} />} />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      {tabs}
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div className="flex flex-wrap items-end gap-4">
          {dated && (
            <PeriodPicker value={period} onChange={setPeriod} modes={["month", "quarter", "year", "dates"]} />
          )}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <PrintLangSelect />
          <Button onClick={() => downloadReportPdf(kind, params)}>
            <Download className="h-4 w-4" /> {t("rep.exportPdf")}
          </Button>
        </div>
      </div>

      {isLoading || !data ? (
        <TableSkeleton rows={6} />
      ) : data.rows.length === 0 ? (
        <EmptyState
          icon={FileSearch}
          title={t("rep.empty")}
          hint={t("rep.emptyHint")}
        />
      ) : kind === "stock" ? (
        <>
          <Table>
            <THead>
              <tr>
                <Th>{t("products.sku")}</Th><Th>{t("field.product")}</Th><Th>{t("products.category")}</Th>
                <Th className="text-right">{t("rep.quantity")}</Th>
                <Th className="text-right">{t("rep.minLevel")}</Th>
                <Th className="text-right">{t("rep.stockValue")}</Th>
              </tr>
            </THead>
            <TBody>
              {data.rows.map((r: any) => (
                <tr key={r.sku}>
                  <Td className="font-mono text-xs">{r.sku}</Td>
                  <Td className={r.low ? "text-danger" : undefined}>{r.name}</Td>
                  <Td className="text-text-2">{r.category}</Td>
                  <Td className={cn("text-right", r.low && "text-danger")}>{Number(r.quantity)}</Td>
                  <Td className="text-right text-text-2">{Number(r.min_level)}</Td>
                  <Td className="text-right">{amount(r.value)}</Td>
                </tr>
              ))}
            </TBody>
          </Table>
          <p className="text-right text-sm text-text-2">
            {data.count} {t("rep.productsSuffix")} · {t("rep.totalStockValue")}{" "}
            <span className="font-semibold">{amount(data.total)}</span>
          </p>
        </>
      ) : (
        <>
          <Table>
            <THead>
              <tr>
                <Th>{t("docs.col.number")}</Th><Th>{t("common.date")}</Th><Th>{t("rep.partner")}</Th><Th>{t("common.status")}</Th>
                <Th className="text-right">{t("common.total")}</Th>
              </tr>
            </THead>
            <TBody>
              {data.rows.map((r: any) => (
                <tr key={r.number} className={r.status === "cancelled" ? "opacity-50" : undefined}>
                  <Td className="font-mono text-xs">{r.number}</Td>
                  <Td className="text-text-2">{r.date}</Td>
                  <Td>{r.customer}</Td>
                  <Td className="text-text-2">{t(`status.${r.status}`)}</Td>
                  <Td className="text-right">{amount(r.total)}</Td>
                </tr>
              ))}
            </TBody>
          </Table>
          <p className="text-right text-sm text-text-2">
            {data.count} {t("rep.docsSuffix")} · {t("rep.totalLabel")}{" "}
            <span className="font-semibold">{amount(data.total)}</span>
          </p>
        </>
      )}
    </div>
  );
}
