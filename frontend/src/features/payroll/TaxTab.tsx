import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { getTaxes, getTaxSteps, type TaxYear } from "@/api/payAutomation";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { PeriodPicker } from "@/components/ui/period-picker";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { monthLabel, percentLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { thisMonth, isValid } from "@/lib/period";
import { amount, formatTnd } from "@/lib/tnLabels";

/** Income tax and social contributions of everyone, for a month, a quarter or a year, and how each is found. */
export function TaxTab() {
  const { t, lang } = useI18n();
  const [period, setPeriod] = useState(thisMonth);
  const [open, setOpen] = useState<{ id: number; name: string } | null>(null);
  const q = useQuery({ queryKey: ["pay-taxes", period.from, period.to], queryFn: () => getTaxes(period.from, period.to), enabled: isValid(period) });
  const d = q.data;
  const oneMonth = period.mode === "month";
  const year = period.mode === "year";
  const pay = d ? ([["tx.pay.cnss", d.to_pay.cnss], ["tx.pay.cnrps", d.to_pay.cnrps], ["tx.pay.tax", d.to_pay.tax], ["tx.pay.tfp", d.to_pay.tfp], ["tx.pay.foprolos", d.to_pay.foprolos]] as const).filter(([k, v]) => k !== "tx.pay.cnrps" || v > 0) : [];

  const short = year && !!d?.rows.some((r) => r.months < 12);

  return (
    <div className="space-y-6">
      <PeriodPicker value={period} onChange={setPeriod} modes={["month", "quarter", "year"]} />
      {q.isLoading && <TableSkeleton rows={5} />}
      {q.error && <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p>}
      {d && (
        <>
          {d.estimated && <p className="text-sm text-warning">{t("tx.estimated")}</p>}
          {d.draft && <p className="text-sm text-warning">{t("tx.draft")}</p>}
          {short && <p className="max-w-3xl text-sm text-warning">{t("tx.short")}</p>}
          <section>
            <h2 className="mb-2 font-semibold">{t("tx.toPay")}</h2>
            <dl className="flex flex-wrap gap-x-10 gap-y-3">
              {pay.map(([k, v]) => <div key={k}><dt className="text-xs text-text-3">{t(k)}</dt><dd className="text-lg font-semibold">{formatTnd(v)}</dd></div>)}
            </dl>
          </section>
          <Table filter={false}>
            <THead><tr>
              <Th>{t("pay.employee")}</Th>{!oneMonth && <Th className="text-end">{t("tx.months")}</Th>}<Th className="text-end">{t("ps.gross")}</Th><Th className="text-end">{t("tx.employeeShare")}</Th><Th className="text-end">{t("tx.employerShare")}</Th>
              <Th className="text-end">{t("tx.taxable")}</Th><Th className="text-end">IRPP</Th><Th className="text-end">CSS</Th>
              {year && <><Th className="text-end">{t("tx.due")}</Th><Th className="text-end">{t("tx.difference")}</Th></>}
              {!year && <Th className="text-end">{t("pay.net")}</Th>}{oneMonth && <Th />}
            </tr></THead>
            <TBody>
              {d.rows.map((r) => (
                <tr key={r.employee}>
                  <Td className="font-medium">{r.name}{r.fund !== "cnss" && <span className="ms-2 text-xs text-text-3">{r.fund === "none" ? t("pay.fund.none") : r.fund.toUpperCase()}</span>}</Td>
                  {!oneMonth && <Td className="text-end">{r.months}</Td>}
                  <Td className="text-end">{amount(r.gross)}</Td><Td className="text-end">{amount(r.cnss_employee)}</Td><Td className="text-end">{amount(r.cnss_employer)}</Td>
                  <Td className="text-end">{amount(r.taxable)}</Td><Td className="text-end">{amount(r.irpp)}</Td><Td className="text-end">{amount(r.css)}</Td>
                  {year && <><Td className="text-end">{amount(r.tax_due ?? 0)}</Td><Td className={`text-end font-medium ${Math.abs(r.difference ?? 0) > 0.05 ? "text-warning" : ""}`}>{amount(r.difference ?? 0)}</Td></>}
                  {!year && <Td className="text-end">{amount(r.net)}</Td>}
                  {oneMonth && <Td className="text-end"><Button size="sm" variant="ghost" onClick={() => setOpen({ id: r.employee, name: r.name })}>{t("tx.how")}</Button></Td>}
                </tr>
              ))}
              {d.rows.length > 0 && (
                <tr className="font-semibold">
                  <Td>{t("common.total")}</Td>{!oneMonth && <Td />}<Td className="text-end">{amount(d.totals.gross)}</Td><Td className="text-end">{amount(d.totals.cnss_employee)}</Td><Td className="text-end">{amount(d.totals.cnss_employer)}</Td>
                  <Td className="text-end">{amount(d.totals.taxable)}</Td><Td className="text-end">{amount(d.totals.irpp)}</Td><Td className="text-end">{amount(d.totals.css)}</Td>{year && <><Td /><Td /></>}
                  {!year && <Td className="text-end">{amount(d.totals.net)}</Td>}{oneMonth && <Td />}
                </tr>
              )}
              {!d.rows.length && <tr><Td colSpan={11} className="text-text-3">{t("tx.none")}</Td></tr>}
            </TBody>
          </Table>
          {year && <p className="max-w-3xl text-xs text-text-3">{t("tx.yearHint")}</p>}
        </>
      )}
      <Dialog open={open !== null} onClose={() => setOpen(null)} title={`${open?.name ?? ""} · ${monthLabel(period.from, lang)}`} className="max-w-3xl">
        {open && <Steps employee={open.id} month={period.from.slice(0, 7)} />}
      </Dialog>
    </div>
  );
}

function Line({ label, value, sign = "", strong }: { label: string; value: number; sign?: string; strong?: boolean }) {
  return (
    <div className={`flex justify-between gap-4 py-1.5 text-sm ${strong ? "border-t border-stroke-soft font-semibold text-text" : "text-text-2"}`}>
      <span>{label}</span><span className="whitespace-nowrap">{sign} {formatTnd(value)}</span>
    </div>
  );
}

function Steps({ employee, month }: { employee: number; month: string }) {
  const { t, lang } = useI18n();
  const q = useQuery({ queryKey: ["tax-steps", employee, month], queryFn: () => getTaxSteps(employee, month) });
  if (q.error) return <p role="alert" className="text-sm text-danger">{apiError(q.error, t("common.requestFailed"))}</p>;
  if (!q.data) return <TableSkeleton rows={6} />;
  const d = q.data;
  const y = d.steps.year;
  const once = d.steps.once;
  return (
    <div className="space-y-6">
      {d.estimated && <Badge tone="amber">{t("tx.estimate")}</Badge>}
      {d.changed && <p className="text-sm text-warning">{t("tx.changed")}</p>}
      <section>
        <h3 className="mb-1 font-semibold">1. {t("tx.s1")}</h3>
        <p className="text-xs text-text-3">{d.scheme ?? t("pay.fund.none")}</p>
        <Line label={t("ps.gross")} value={d.gross} />
        {d.detail.map((c) => <Line key={c.label} label={`${c.label} · ${percentLabel(c.employee_rate, lang)} × ${formatTnd(c.base)}`} value={c.employee} sign="−" />)}
        {d.not_taxable > 0 && <Line label={t("tx.notTaxable")} value={d.not_taxable} sign="−" />}
        <Line label={t("tx.after")} value={d.steps.after_contributions} strong />
        <p className="mt-1 text-xs text-text-3">{t("tx.employerPays")} {formatTnd(d.cnss_employer)}</p>
      </section>
      <section>
        <h3 className="mb-1 font-semibold">2. {t("tx.s2")}</h3>
        <Line label={t(once ? "tx.yearRegular" : "tx.yearIncome")} value={y.income} />
        <Line label={t("tx.abatement")} value={y.abatement} sign="−" />
        {y.head_relief > 0 && <Line label={t("tx.head")} value={y.head_relief} sign="−" />}
        {y.child_relief > 0 && <Line label={`${t("tx.children")} (${y.children})`} value={y.child_relief} sign="−" />}
        <Line label={t("tx.yearNet")} value={y.net} strong />
      </section>
      <section>
        <h3 className="mb-2 font-semibold">3. {t("tx.s3")}</h3>
        <Brackets y={y} />
        <Line label={t("tx.yearTax")} value={y.irpp} strong />
        <Line label={`${t("ps.css")} · ${percentLabel(y.net ? (y.css / y.net) * 100 : 0, lang)}`} value={y.css} />
      </section>
      <section>
        <h3 className="mb-1 font-semibold">4. {t("tx.s4")}</h3>
        <Line label={`${t("tx.monthTax")} (${formatTnd(y.irpp)} ÷ 12)`} value={y.irpp / 12} />
        {once && <Line label={`${t("tx.once")} (${formatTnd(once.amount)})`} value={once.irpp} sign="+" />}
        <Line label={t("ps.irpp")} value={d.irpp} strong />
        <Line label={t("ps.css")} value={d.css} strong />
        {once && <p className="mt-1 text-xs text-text-3">{t("tx.onceHint")}</p>}
      </section>
    </div>
  );
}

function Brackets({ y }: { y: TaxYear }) {
  const { t, lang } = useI18n();
  return (
    <Table filter={false}>
      <THead><tr><Th>{t("tx.bracket")}</Th><Th className="text-end">{t("tx.rate")}</Th><Th className="text-end">{t("tx.part")}</Th><Th className="text-end">{t("tx.tax")}</Th></tr></THead>
      <TBody>
        {y.brackets.map((b) => (
          <tr key={b.from} className={b.part > 0 ? "" : "opacity-50"}>
            <Td>{b.upto === null ? `> ${amount(b.from)}` : `${amount(b.from)} → ${amount(b.upto)}`}</Td>
            <Td className="text-end">{percentLabel(b.rate * 100, lang)}</Td><Td className="text-end">{amount(b.part)}</Td><Td className="text-end">{amount(b.tax)}</Td>
          </tr>
        ))}
      </TBody>
    </Table>
  );
}
