import type { ReactNode } from "react";
import type { SocialDetail } from "@/api/workTime";
import { percentLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

export interface Breakdown {
  base: number;
  /** Lines between base and gross: + for bonuses and overtime, − for time not worked. */
  gross_lines: { label: string; amount: number; note?: string }[];
  gross: number;
  social: SocialDetail[];
  taxable: number;
  irpp: number;
  css: number;
  /** Taken from the net: deductions and advances, as positive amounts. */
  net_lines: { label: string; amount: number }[];
  net: number;
  training?: number;
}

/** From the base salary to the net, one line per step, then the employer's side. */
export function PayBreakdown({ b }: { b: Breakdown }) {
  const { t, lang } = useI18n();
  const employer = b.social.reduce((s, d) => s + d.employer, 0);
  const Row = ({ label, note, amount, sign = "", strong }: { label: ReactNode; note?: string; amount: number; sign?: string; strong?: boolean }) => (
    <tr className={strong ? "border-y border-stroke-soft font-semibold text-text" : "text-text-2"}>
      <td className="py-1.5 pe-4">{label}{note && <span className="ms-2 text-xs text-text-3">{note}</span>}</td>
      <td className="whitespace-nowrap py-1.5 text-end tabular-nums">{sign} {formatTnd(amount)}</td>
    </tr>
  );
  return (
    <table className="w-full text-sm">
      <tbody>
        <Row label={t("ps.base")} amount={b.base} />
        {b.gross_lines.map((l, i) => <Row key={i} label={l.label} note={l.note} amount={Math.abs(l.amount)} sign={l.amount < 0 ? "−" : "+"} />)}
        <Row label={t("ps.gross")} amount={b.gross} strong />
        {b.social.filter((d) => d.employee > 0).map((d) => <Row key={d.label} label={d.label} note={`${percentLabel(d.employee_rate, lang)} × ${formatTnd(d.base)}`} amount={d.employee} sign="−" />)}
        {b.irpp > 0 && <Row label={t("ps.irpp")} note={`${t("ps.taxable")} : ${formatTnd(b.taxable)}`} amount={b.irpp} sign="−" />}
        {b.css > 0 && <Row label={t("ps.css")} amount={b.css} sign="−" />}
        {b.net_lines.map((l, i) => <Row key={i} label={l.label} amount={l.amount} sign="−" />)}
        <Row label={t("ps.net")} amount={b.net} strong />
        <tr><td colSpan={2} className="pt-4 text-xs text-text-3">{t("ps.onTop")}</td></tr>
        {b.social.filter((d) => d.employer > 0).map((d) => <Row key={d.label} label={d.label} note={`${percentLabel(d.employer_rate, lang)} × ${formatTnd(d.base)}`} amount={d.employer} sign="+" />)}
        {!!b.training && <Row label={t("ps.tfpFoprolos")} amount={b.training} sign="+" />}
        <Row label={t("ps.cost")} amount={b.gross + employer + (b.training ?? 0)} strong />
      </tbody>
    </table>
  );
}
