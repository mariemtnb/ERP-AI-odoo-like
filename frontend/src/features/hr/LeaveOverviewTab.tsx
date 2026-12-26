import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { FileDown } from "lucide-react";
import { leaveOverview, saveFile } from "@/api/payAutomation";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

/** Leave of the whole staff at a date: earned, taken, left, who is away, and what the unused days are worth. */
export function LeaveOverviewTab() {
  const { t, lang } = useI18n();
  const [asOf, setAsOf] = useState(today());
  const [error, setError] = useState("");
  const q = useQuery({ queryKey: ["leave-overview", asOf], queryFn: () => leaveOverview(asOf), enabled: !!asOf, placeholderData: (p) => p });
  const list = useListFilter(q.data?.rows, {
    q: (r, v) => matchesText(v, r.name, r.code),
    department: (r, v) => r.department === v,
  });
  if (q.isLoading) return <TableSkeleton rows={4} />;
  if (q.error || !q.data) return <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p>;
  const d = q.data;
  const days = (n: number) => (n ? n.toLocaleString(lang === "en" ? "en-GB" : "fr-FR") : "—");
  return (
    <div className="space-y-4">
      <FilterBar {...list.bar} defs={[
        { key: "q", type: "search", label: t("flt.search") },
        { key: "department", type: "select", label: t("pay.department"), options: optionsOf(d.rows, (r) => r.department) },
      ]}>
        <div className="space-y-1.5"><Label htmlFor="lo-date">{t("lo.asOf")}</Label><Input id="lo-date" type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></div>
        <Button variant="secondary" className="self-end" onClick={() => saveFile("/hr/leave/overview", `etat-des-conges-${asOf}.pdf`, { as_of: asOf, export: "pdf" }).then(() => setError("")).catch((e) => setError(e.message || t("common.requestFailed")))}>
          <FileDown className="h-4 w-4" /> {t("lo.print")}</Button>
      </FilterBar>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Table filter={false}>
        <THead><tr>
          <Th>{t("pay.employee")}</Th><Th className="text-end">{t("lo.opening")}</Th><Th className="text-end">{t("lo.accrued")}</Th><Th className="text-end">{t("hr.used")}</Th><Th className="text-end">{t("hr.remaining")}</Th>
          <Th className="text-end">{t("lo.pending")}</Th><Th className="text-end">{t("hr.leaveType.sick")}</Th><Th className="text-end">{t("hr.leaveType.unpaid")}</Th><Th>{t("lo.now")}</Th><Th className="text-end">{t("lo.value")}</Th>
        </tr></THead>
        <TBody>
          {list.rows.map((r) => (
            <tr key={r.employee}>
              <Td className="font-medium">{r.name}<span className="ms-2 text-xs font-normal text-text-3">{r.department}</span></Td>
              <Td className="text-end">{days(r.opening)}</Td><Td className="text-end">{days(r.accrued)}</Td><Td className="text-end">{days(r.used)}</Td>
              <Td className={`text-end font-semibold ${r.remaining < 0 ? "text-danger" : ""}`}>{days(r.remaining)}</Td>
              <Td className="text-end">{days(r.pending)}</Td><Td className="text-end">{days(r.sick)}</Td><Td className="text-end">{days(r.unpaid)}</Td>
              <Td>{r.away_until ? <Badge tone="amber">{t("lo.awayUntil")} {dayLabel(r.away_until, lang)}</Badge> : r.next_start ? `${t("lo.next")} ${dayLabel(r.next_start, lang)}` : "—"}</Td>
              <Td className="text-end">{formatTnd(r.value)}</Td>
            </tr>
          ))}
          {!list.rows.length && <tr><Td colSpan={10} className="text-text-3">{t("pay.noEmployees")}</Td></tr>}
        </TBody>
      </Table>
      <p className="text-xs text-text-3">{t("lo.hint").replace("{n}", days(d.rate))}</p>
    </div>
  );
}
