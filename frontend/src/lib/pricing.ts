/** Working out a selling price from the cost, the same way the invoices split it. */

export interface Taxes { vat: number; fodec: number; duty: number }

/** Price before tax → price the customer pays: HT + FODEC + duty, then TVA on the whole. */
export const toTtc = (ht: number, x: Taxes) => ht * (1 + (x.fodec + x.duty) / 100) * (1 + x.vat / 100);
export const toHt = (ttc: number, x: Taxes) => ttc / (1 + x.vat / 100) / (1 + (x.fodec + x.duty) / 100);

/** Rounds up to the next 0.100, 0.500, 1… so the margin is never less than asked. */
export const roundUp = (n: number, step: number) => (step > 0 ? Math.ceil(n / step - 1e-6) * step : n);

/** Selling price (TTC) for a margin in % of the cost. */
export const priceFor = (cost: number, margin: number, x: Taxes, step = 0) =>
  Math.round(roundUp(toTtc(cost * (1 + margin / 100), x), step) * 1000) / 1000;

export function analyse(cost: number, ttc: number, x: Taxes) {
  const ht = toHt(ttc, x);
  const profit = ht - cost;
  return {
    ht,
    tax: ttc - ht,
    profit,
    /** Taux de marge: profit against the cost. */
    margin: cost > 0 ? (profit / cost) * 100 : null,
    /** Taux de marque: profit against the price before tax. */
    markRate: ht > 0 ? (profit / ht) * 100 : null,
    breakEven: Math.ceil(toTtc(cost, x) * 1000 - 1e-6) / 1000,
  };
}
