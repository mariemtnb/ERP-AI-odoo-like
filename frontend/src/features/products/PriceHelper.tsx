import { useEffect, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { pricingRates } from "@/api/catalog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { percentLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { analyse, priceFor, type Taxes } from "@/lib/pricing";
import { formatTnd } from "@/lib/tnLabels";

export interface PriceValues { cost_price: string; extra_cost: string; sale_price: string; tax_rate: string; fodec: boolean; consumption_duty_rate: string }

const SUGGESTED = [10, 20, 30, 50];

/**
 * Cost + margin → selling price. While the margin leads, the price follows every
 * change; once a price is typed it stays, and the margin shown is what it really gives.
 */
export function PriceHelper({ values, onChange, avgCost = 0, margin, onMargin }: {
  values: PriceValues;
  onChange: (p: Partial<PriceValues>) => void;
  avgCost?: number;
  /** The margin asked for, or null when the price was typed. */
  margin: string | null;
  onMargin: (m: string | null) => void;
}) {
  const { t, lang } = useI18n();
  const { data: rates } = useQuery({ queryKey: ["pricing-rates"], queryFn: pricingRates, staleTime: 300_000 });
  const [step, setStep] = useState("0.1");
  const cost = Number(values.cost_price || 0) + Number(values.extra_cost || 0);
  const taxes: Taxes = {
    vat: values.tax_rate === "" ? rates?.vat_rate ?? 0 : Number(values.tax_rate), fodec: values.fodec ? rates?.fodec_rate ?? 0 : 0, duty: Number(values.consumption_duty_rate || 0),
  };
  const target = margin !== null && margin !== "" && cost > 0 && rates ? String(priceFor(cost, Number(margin), taxes, Number(step))) : null;
  useEffect(() => {
    if (target !== null && target !== values.sale_price) onChange({ sale_price: target });
    // Only when the wanted price itself changes, never while the person types another one.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [target]);

  const price = Number(values.sale_price || 0);
  const a = analyse(cost, price, taxes);
  const shown = margin ?? (rates && a.margin !== null && price > 0 ? String(Math.round(a.margin * 10) / 10) : "");

  return (
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="cost_price">{t("prc.cost")}</Label>
          <Input id="cost_price" type="number" step="0.001" min="0" value={values.cost_price} onChange={(e) => onChange({ cost_price: e.target.value })} />
          {avgCost > 0 && Math.abs(avgCost - Number(values.cost_price)) > 0.0005 && (
            <button type="button" className="text-xs text-accent-strong underline" onClick={() => onChange({ cost_price: String(Math.round(avgCost * 1000) / 1000) })}>{t("prc.useAvg").replace("{v}", formatTnd(avgCost))}</button>
          )}</div>
        <div className="space-y-1.5"><Label htmlFor="extra_cost">{t("prc.extra")}</Label>
          <Input id="extra_cost" type="number" step="0.001" min="0" value={values.extra_cost} onChange={(e) => onChange({ extra_cost: e.target.value })} /></div>
        <div className="space-y-1.5"><Label htmlFor="margin">{t("prc.margin")}</Label>
          <Input id="margin" type="number" step="0.1" min="-100" value={shown} disabled={cost <= 0} onChange={(e) => onMargin(e.target.value)} />
          {cost <= 0 && <p className="text-xs text-text-3">{t("prc.needCost")}</p>}</div>
        <div className="space-y-1.5"><Label htmlFor="round">{t("prc.round")}</Label>
          <Select id="round" value={step} onChange={(e) => { setStep(e.target.value); }}>
            <option value="0">{t("prc.noRound")}</option>{["0.05", "0.1", "0.5", "1", "5"].map((s) => <option key={s} value={s}>{formatTnd(s)}</option>)}
          </Select></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="sale_price">{t("prc.sale")}</Label>
          <Input id="sale_price" className="h-12 text-lg font-semibold" type="number" step="0.001" min="0" value={values.sale_price} onChange={(e) => { onMargin(null); onChange({ sale_price: e.target.value }); }} />
          <p className="text-xs text-text-3">{t("prc.saleHint")}</p></div>
      </div>

      {rates && cost > 0 && (
        <div className="flex flex-wrap items-center gap-2 text-xs text-text-3">{t("prc.suggest")}
          {SUGGESTED.map((m) => (
            <button key={m} type="button" data-help="prc.margin" onClick={() => onMargin(String(m))} className="rounded-full bg-surface-2 px-3 py-1.5 text-text-2 ring-1 ring-inset ring-stroke-soft hover:text-text hover:ring-accent">
              +{m} % : <strong>{formatTnd(priceFor(cost, m, taxes, Number(step)))}</strong>
            </button>
          ))}
        </div>
      )}
      {rates && price > 0 && (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-2 rounded-md bg-surface-2 p-3 text-sm sm:grid-cols-3">
          {[
            [t("prc.ht"), formatTnd(a.ht)],
            [t("prc.tax"), formatTnd(a.tax)],
            [t("prc.breakEven"), cost > 0 ? formatTnd(a.breakEven) : "—"],
            [t("prc.profit"), cost > 0 ? formatTnd(a.profit) : "—"],
            [t("prc.marginReal"), a.margin === null ? "—" : percentLabel(Math.round(a.margin * 10) / 10, lang)],
            [t("prc.markRate"), cost > 0 && a.markRate !== null ? percentLabel(Math.round(a.markRate * 10) / 10, lang) : "—"],
          ].map(([k, v]) => <div key={k}><dt className="text-xs text-text-3">{k}</dt><dd className="font-medium tabular-nums">{v}</dd></div>)}
        </dl>
      )}
      {cost > 0 && price > 0 && a.profit < -0.0005 && <p role="alert" className="rounded-md bg-danger/10 p-3 text-sm text-danger">{t("prc.loss").replace("{v}", formatTnd(-a.profit))}</p>}
    </div>
  );
}
