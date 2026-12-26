import { api } from "./client";

export type DeclarationStatus = "draft" | "locked" | "filed" | "paid";

export interface RateRow { rate: number; base: number; vat: number }

export interface DeclarationData {
  period: string;
  company: { name: string; full_tax_id: string; address: string; activity: string };
  withholding: {
    lines: { line: string; label: string; base: number; rate: number | null; amount: number; source: string; count?: number }[];
    total: number; payroll: number; suppliers: number;
  };
  tfp: { base: number; rate: number; amount: number };
  foprolos: { base: number; rate: number; amount: number };
  consumption: { amount: number };
  vat: {
    turnover_by_rate: RateRow[]; purchases_by_rate: RateRow[]; credit_notes_vat: number;
    imports?: { base: number; vat: number };
    financing?: { base: number; vat: number };
    collected: number; deductible: number; credit_carried: number; due: number; credit_out: number;
    pending_bills_vat: number; unbilled_receipts_vat: number;
  };
  other_turnover: { fodec: { base: number; rate: number; amount: number } };
  stamp: { documents: number; amount: number };
  tcl: { base: number; rate: number; amount: number };
  summary: { key: string; label: string; amount: number }[];
  penalties: number;
  principal: number;
  total: number;
}

export interface Declaration {
  id: number;
  period: string;
  kind: "0" | "2";
  status: DeclarationStatus;
  total_due: number;
  vat_credit_out: number;
  due_date: string;
  is_late: boolean;
  locked_at: string | null;
  locked_by_email: string | null;
  filed_at: string | null;
  filing_reference: string;
  paid_at: string | null;
  paid_amount: number;
  receipt_number: string;
  recette_name: string;
  recette_code: string;
  payment_method: string;
  bank_account_id: number | null;
  payment_entry_number: string | null;
  has_receipt_scan: boolean;
  penalty_estimate: { days: number; months: number; variable: number; fixed: number; total: number } | null;
  data?: DeclarationData;
  adjustments?: { consumption_duty?: number; penalties?: number };
}

export interface DeclarationMonth { period: string; due_date: string; declarations: Declaration[] }

export async function listDeclarations(year: number) {
  const { data } = await api.get<{ year: number; months: DeclarationMonth[] }>("/tax-declarations", { params: { year } });
  return data;
}
export async function getDeclaration(id: number) {
  const { data } = await api.get<Declaration>(`/tax-declarations/${id}`);
  return data;
}
export async function createDeclaration(period: string, kind: "0" | "2" = "0") {
  const { data } = await api.post<Declaration>("/tax-declarations", { period, kind });
  return data;
}
export async function refreshDeclaration(id: number, adjustments?: Record<string, number>) {
  const { data } = await api.post<Declaration>(`/tax-declarations/${id}/refresh`, adjustments ? { adjustments } : {});
  return data;
}
export async function declarationAction(id: number, action: "lock" | "unlock" | "file" | "pay", body: Record<string, unknown> = {}) {
  const { data } = await api.post<Declaration>(`/tax-declarations/${id}/${action}`, body);
  return data;
}
export async function uploadDeclarationReceipt(id: number, file: File) {
  const form = new FormData();
  form.append("file", file);
  const { data } = await api.post<Declaration>(`/tax-declarations/${id}/receipt`, form);
  return data;
}

export async function download(url: string, filename: string) {
  const { data } = await api.get(url, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(href);
}
export const downloadDeclarationPdf = (d: Declaration) => download(`/tax-declarations/${d.id}/pdf`, `declaration-mensuelle-${d.period}.pdf`);
/** The ministry's own form, in Arabic, filled in. */
export const downloadOfficialDeclaration = (d: Declaration) => download(`/tax-declarations/${d.id}/official`, `declaration-mensuelle-${d.period}-officielle.pdf`);
export const downloadDeclarationReceipt = (d: Declaration) => download(`/tax-declarations/${d.id}/receipt`, `quittance-${d.period}`);
