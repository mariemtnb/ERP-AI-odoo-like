import { api } from "./client";
import { download } from "./declarations";

export interface AdjustmentRow { label: string; amount: number; auto?: boolean }

export interface CorporateTaxData {
  fiscal_year: number; from: string; to: string;
  total_income: number; total_expenses: number; accounting_result: number;
  add_backs: AdjustmentRow[]; deductions: AdjustmentRow[];
  cash_payments?: { count: number; amount: number; fine: number };
  fiscal_result: number; taxable_result: number; rate: number; corporate_tax: number;
  turnover_ttc: number; minimum_tax: number; minimum_applies: boolean; tax_due: number;
  installments: { number: number; paid_at: string; amount: number }[];
  installments_paid: number; withholdings: number; balance: number; css: number; to_pay: number; credit: number;
}

export interface CorporateTaxReturn {
  id: number; fiscal_year: number; status: "draft" | "locked" | "filed" | "paid";
  data: CorporateTaxData; adjustments: { add_backs: AdjustmentRow[]; deductions: AdjustmentRow[] };
  tax_due: number; css: number; to_pay: number; credit: number; due_date: string;
  filed_at: string | null; paid_at: string | null; receipt_number: string;
  provision_entry_number: string | null; payment_entry_number: string | null;
}

export interface Installment {
  id: number; fiscal_year: number; number: number; base_year: number; base_tax: number; rate: number;
  amount: number; withholdings_imputed: number; paid_amount: number; due_date: string;
  status: "pending" | "paid"; is_late: boolean; paid_at: string | null; receipt_number: string; payment_entry_number: string | null;
}

export interface CorporateTaxYear {
  fiscal_year: number;
  return: CorporateTaxReturn | null;
  preview: CorporateTaxData | null;
  installments: Installment[];
  previous_return: { fiscal_year: number; status: string; tax_due: string } | null;
  withholdings_available: number;
}

export async function getCorporateTaxYear(year: number) {
  const { data } = await api.get<CorporateTaxYear>(`/corporate-tax/${year}`);
  return data;
}
export async function createReturn(year: number) {
  const { data } = await api.post<CorporateTaxReturn>("/corporate-tax", { fiscal_year: year });
  return data;
}
export async function returnAction(id: number, action: "refresh" | "lock" | "file" | "pay", body: Record<string, unknown> = {}) {
  const { data } = await api.post<CorporateTaxReturn>(`/corporate-tax/returns/${id}/${action}`, body);
  return data;
}
export async function generateInstallments(year: number, baseTax?: number) {
  const { data } = await api.post<{ results: Installment[] }>("/corporate-tax/installments", { fiscal_year: year, base_tax: baseTax ?? null });
  return data.results;
}
export async function payInstallment(id: number, body: Record<string, unknown>) {
  const { data } = await api.post<Installment>(`/corporate-tax/installments/${id}/pay`, body);
  return data;
}
export async function downloadReturnPdf(r: CorporateTaxReturn) {
  const { data } = await api.get(`/corporate-tax/returns/${r.id}/pdf`, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = `liquidation-is-${r.fiscal_year}.pdf`;
  a.click();
  URL.revokeObjectURL(href);
}
/** The ministry's own forms, in Arabic, filled in. */
export const downloadOfficialReturn = (r: CorporateTaxReturn) => download(`/corporate-tax/returns/${r.id}/official`, `declaration-is-${r.fiscal_year}-officielle.pdf`);
export const downloadOfficialInstallment = (i: Installment) => download(`/corporate-tax/installments/${i.id}/official`, `acompte-provisionnel-${i.fiscal_year}-${i.number}.pdf`);
