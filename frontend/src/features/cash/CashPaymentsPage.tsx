import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Download } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { downloadCashCsv, getCashPayments } from "@/api/cashPayments";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

/** Cash payments from the legal limit: the fine on expenses, the identity of clients. */
export default function CashPaymentsPage() {
  const { t } = useI18n();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const q = useQuery({ queryKey: ["cash-payments", year], queryFn: () => getCashPayments(year) });

  return (
    <div className="space-y-6">
      <PageHead title={t("cash.title")} sub={t("cash.sub").replace("{limit}", formatTnd(q.data?.limit ?? 5000))}>
        <Select className="w-28" aria-label={t("tej.year")} value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
          {[thisYear, thisYear - 1, thisYear - 2].map((y) => <option key={y} value={y}>{y}</option>)}
        </Select>
        <Button variant="secondary" onClick={() => downloadCashCsv(year)}><Download className="h-4 w-4" /> CSV</Button>
      </PageHead>

      {q.isLoading || !q.data ? <TableSkeleton rows={6} /> : (
        <>
          <section className="space-y-2">
            <h3 className="font-semibold">{t("cash.suppliers")}</h3>
            <p className="text-xs text-text-3">{t("cash.suppliersHint")}</p>
            <Table>
              <THead><tr><Th>{t("fs.date")}</Th><Th>{t("cash.document")}</Th><Th>{t("cash.party")}</Th><Th className="text-end">{t("cash.amount")}</Th><Th className="text-end">{t("cash.fine")}</Th></tr></THead>
              <TBody>
                {q.data.suppliers.map((r) => (
                  <tr key={r.payment_id}><Td>{r.date}</Td><Td>{r.number}</Td><Td>{r.party ?? "—"}</Td>
                    <Td className="text-end">{formatTnd(r.amount)}</Td><Td className="text-end text-danger">{formatTnd(r.fine)}</Td></tr>
                ))}
                {q.data.suppliers.length === 0 && <tr><Td colSpan={5} className="text-text-3">{t("cash.none")}</Td></tr>}
                {q.data.suppliers.length > 0 && <tr className="font-medium"><Td colSpan={3}>{t("cash.total")}</Td>
                  <Td className="text-end">{formatTnd(q.data.suppliers_total)}</Td><Td className="text-end">{formatTnd(q.data.fines_total)}</Td></tr>}
              </TBody>
            </Table>
          </section>

          <section className="space-y-2">
            <h3 className="font-semibold">{t("cash.customers")}</h3>
            <p className="text-xs text-text-3">{t("cash.customersHint")}</p>
            <Table>
              <THead><tr><Th>{t("fs.date")}</Th><Th>{t("cash.document")}</Th><Th>{t("cash.party")}</Th><Th>{t("cash.identity")}</Th>
                <Th className="text-end">{t("cash.amount")}</Th><Th className="text-end">{t("cash.penalty")}</Th></tr></THead>
              <TBody>
                {q.data.customers.map((r) => (
                  <tr key={`${r.kind}${r.id}`}>
                    <Td>{r.date}</Td><Td>{r.number} <span className="text-xs text-text-3">{r.kind === "pos" ? t("cash.pos") : ""}</span></Td>
                    <Td>{r.party ?? "—"}</Td>
                    <Td>{r.identified ? <span className="text-xs">{r.identity}</span> : <Badge tone="red">{t("cash.notIdentified")}</Badge>}</Td>
                    <Td className="text-end">{formatTnd(r.amount)}</Td>
                    <Td className="text-end">{r.penalty > 0 ? <span className="text-danger">{formatTnd(r.penalty)}</span> : "—"}</Td>
                  </tr>
                ))}
                {q.data.customers.length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("cash.none")}</Td></tr>}
                {q.data.customers.length > 0 && <tr className="font-medium"><Td colSpan={4}>{t("cash.total")}</Td>
                  <Td className="text-end">{formatTnd(q.data.customers_total)}</Td><Td className="text-end">{formatTnd(q.data.penalties_total)}</Td></tr>}
              </TBody>
            </Table>
          </section>
        </>
      )}
    </div>
  );
}
