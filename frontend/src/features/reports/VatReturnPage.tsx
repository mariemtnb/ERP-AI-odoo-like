import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { PageHead } from "@/components/ui/page-head";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { TableSkeleton } from "@/components/ui/skeleton";
import { vatReturn, type VatBlock, type VatRateRow } from "@/api/reports";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

function monthRange(month: string) {
  const [y, m] = month.split("-").map(Number);
  const from = `${month}-01`;
  const last = new Date(y, m, 0).getDate(); // last day of month, local time
  return { from, to: `${month}-${String(last).padStart(2, "0")}` };
}

export default function VatReturnPage() {
  const { t } = useI18n();
  const [month, setMonth] = useState(new Date().toISOString().slice(0, 7));
  const [carried, setCarried] = useState("");
  const { from, to } = monthRange(month);
  const carriedValue = carried.trim() === "" ? undefined : Number(carried);
  const q = useQuery({
    queryKey: ["vat", from, to, carriedValue],
    queryFn: () => vatReturn(from, to, carriedValue),
  });
  const v = q.data;
  const isCredit = !!v && v.vat_credit > 0;

  return (
    <div>
      <PageHead title={t("vat.title")} sub={t("vat.sub")} />

      <div className="mb-5 grid max-w-2xl gap-4 sm:grid-cols-2">
        <div>
          <Label htmlFor="vat-month">{t("vat.period")}</Label>
          <Input id="vat-month" type="month" value={month} onChange={(e) => setMonth(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="vat-carried">{t("vat.carriedInput")}</Label>
          <Input
            id="vat-carried"
            type="number"
            min={0}
            step="0.001"
            placeholder={v && v.credit_carried_source === "computed" ? String(v.credit_carried) : ""}
            value={carried}
            onChange={(e) => setCarried(e.target.value)}
          />
          <div className="mt-1 text-xs text-text-3">{t("vat.carriedHint")}</div>
        </div>
      </div>

      {q.isLoading || !v ? (
        <TableSkeleton rows={6} />
      ) : (
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-4">
            <Stat label={t("vat.output")} value={formatTnd(v.output_vat)} tone="rose" />
            <Stat label={t("vat.input")} value={formatTnd(v.input_vat)} tone="sky" />
            <Stat label={t("vat.carried")} value={formatTnd(v.credit_carried)} tone="violet" />
            <Stat
              label={isCredit ? t("vat.creditOut") : t("vat.netDue")}
              value={formatTnd(isCredit ? v.vat_credit : v.net_vat_due)}
              tone={isCredit ? "emerald" : "amber"}
              big
            />
          </div>

          <div className="rounded-xl border border-border bg-surface-card p-4">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-text-3">
                  <th className="pb-2 text-start font-normal">{t("vat.col.source")}</th>
                  <th className="pb-2 text-end font-normal">{t("vat.col.docs")}</th>
                  <th className="pb-2 text-end font-normal">{t("vat.col.gross")}</th>
                  <th className="pb-2 text-end font-normal">{t("vat.col.vat")}</th>
                </tr>
              </thead>
              <tbody>
                <SourceRow label={t("vat.src.sales")} block={v.sales} />
                <SourceRow label={t("vat.src.pos")} block={v.pos} />
                <SourceRow label={t("vat.src.creditNotes")} block={v.credit_notes} negative />
                <TotalRow label={t("vat.output")} value={v.output_vat} />
                <SourceRow label={t("vat.src.bills")} block={v.bills} />
                {v.imports.count > 0 && (
                  <SourceRow label={t("vat.src.imports")} block={{ count: v.imports.count, gross: v.imports.base + v.imports.vat, vat: v.imports.vat, by_rate: [] }} />
                )}
                {(v.financing?.count ?? 0) > 0 && (
                  <SourceRow label={t("vat.src.financing")} block={{ count: v.financing!.count, gross: v.financing!.base + v.financing!.vat, vat: v.financing!.vat, by_rate: [] }} />
                )}
                <TotalRow label={t("vat.input")} value={v.input_vat} />
                <TotalRow label={t("vat.beforeCredit")} value={v.vat_before_credit} top />
                <TotalRow
                  label={`${t("vat.carried")} (${v.credit_carried_source === "manual" ? t("vat.carriedManual") : t("vat.carriedComputed")})`}
                  value={v.credit_carried > 0 ? -v.credit_carried : 0}
                />
                <TotalRow
                  label={isCredit ? t("vat.creditOut") : t("vat.netDue")}
                  value={isCredit ? v.vat_credit : v.net_vat_due}
                  top
                  big
                />
              </tbody>
            </table>
          </div>

          {(v.pending_bills.count > 0 || v.unbilled_receipts.count > 0) && (
            <div className="rounded-xl border p-4 text-sm" style={{ borderColor: "var(--amber-400)" }}>
              <div className="mb-2 font-semibold" style={{ color: "var(--amber-400)" }}>{t("vat.notDeducted")}</div>
              <ul className="space-y-1 text-text-2">
                {v.pending_bills.count > 0 && (
                  <li>
                    {t("vat.pendingBills")}: {v.pending_bills.count} · {t("vat.col.vat")} {formatTnd(v.pending_bills.vat)}
                  </li>
                )}
                {v.unbilled_receipts.count > 0 && (
                  <li>
                    {t("vat.unbilled")}: {v.unbilled_receipts.count} · {t("vat.col.vat")} {formatTnd(v.unbilled_receipts.vat)}
                  </li>
                )}
              </ul>
            </div>
          )}

          {(v.output_by_rate.length > 0 || v.input_by_rate.length > 0) && (
            <div className="grid gap-4 sm:grid-cols-2">
              <RateTable title={t("vat.byRateOut")} rows={v.output_by_rate} />
              <RateTable title={t("vat.byRateIn")} rows={v.input_by_rate} />
            </div>
          )}
          <p className="text-xs text-text-3">
            {t("vat.note")} {v.date_from} → {v.date_to}
          </p>
        </div>
      )}
    </div>
  );
}

const TONES: Record<string, string> = {
  rose: "var(--rose-400)", sky: "var(--sky-400)", emerald: "var(--emerald-400)",
  amber: "var(--amber-400)", violet: "var(--violet-400, var(--sky-400))",
};

function Stat({ label, value, tone, big }: { label: string; value: string; tone: string; big?: boolean }) {
  return (
    <div className="rounded-xl border border-border bg-surface-card p-4">
      <div className="text-xs uppercase tracking-wide text-text-3">{label}</div>
      <div className="mt-1 font-semibold" style={{ color: TONES[tone], fontSize: big ? 26 : 20 }}>{value}</div>
    </div>
  );
}

function SourceRow({ label, block, negative }: { label: string; block: VatBlock; negative?: boolean }) {
  const sign = negative && block.count > 0 ? -1 : 1;
  return (
    <tr>
      <td className="py-1.5 text-text-2">{label}</td>
      <td className="py-1.5 text-end text-text-3">{block.count}</td>
      <td className="py-1.5 text-end">{formatTnd(sign * block.gross)}</td>
      <td className="py-1.5 text-end">{formatTnd(sign * block.vat)}</td>
    </tr>
  );
}

function TotalRow({ label, value, top, big }: { label: string; value: number; top?: boolean; big?: boolean }) {
  return (
    <tr style={top ? { borderTop: "2px solid var(--border)" } : undefined}>
      <td className="py-2 font-medium" colSpan={3} style={{ color: "var(--text-strong)" }}>{label}</td>
      <td className="py-2 text-end font-semibold" style={{ color: "var(--text-strong)", fontSize: big ? 16 : undefined }}>
        {formatTnd(value)}
      </td>
    </tr>
  );
}

function RateTable({ title, rows }: { title: string; rows: VatRateRow[] }) {
  const { t } = useI18n();
  if (rows.length === 0) return null;
  return (
    <div className="rounded-xl border border-border bg-surface-card p-4">
      <div className="mb-2 text-xs uppercase tracking-wide text-text-3">{title}</div>
      <table className="w-full text-sm">
        <thead>
          <tr className="text-text-3">
            <th className="text-start font-normal">{t("vat.rate")}</th>
            <th className="text-end font-normal">{t("vat.base")}</th>
            <th className="text-end font-normal">{t("vat.col.vat")}</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.rate}>
              <td className="py-1">{r.rate}%</td>
              <td className="py-1 text-end">{formatTnd(r.base)}</td>
              <td className="py-1 text-end">{formatTnd(r.vat)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
