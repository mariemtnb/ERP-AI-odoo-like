import { api } from "./client";
import type { VendorBill } from "./vendorBills";

export type ChargeKind = "transport" | "transit" | "insurance" | "other";
export type SpreadBasis = "value" | "weight" | "quantity";

export interface ImportSummary {
  id: number;
  number: string;
  purchase_order_id: number;
  purchase_order_number: string | null;
  supplier_name: string | null;
  status: "draft" | "validated";
  invoice_ref: string;
  invoice_date: string | null;
  currency_code: string;
  exchange_rate: number;
  declaration_number: string;
  declaration_date: string | null;
  customs_office: string;
  customs_value: number;
  customs_duties: number;
  other_taxes: number;
  vat_base: number;
  vat_amount: number;
  income_tax_advance: number;
  customs_total: number;
  customs_paid_at: string | null;
  customs_receipt: string;
  notes: string;
}

export interface LandedLine {
  id: number;
  purchase_order_line_id: number;
  product_name: string | null;
  quantity: number;
  foreign_unit_price: number;
  weight: number;
  goods: number;
  duties: number;
  charges: number;
  landed_total: number;
  landed_unit_cost: number;
  order_unit_cost: number;
}

export interface ImportCharge {
  id: number;
  kind: ChargeKind;
  supplier_id: number;
  supplier_name: string | null;
  invoice_ref: string;
  invoice_date: string;
  amount_ht: number;
  tax_rate: number;
  vat: number;
  basis: SpreadBasis;
}

export interface ImportDetail extends ImportSummary {
  charges: ImportCharge[];
  bills: VendorBill[];
  landed: {
    lines: LandedLine[];
    foreign_total: number;
    goods_total: number;
    duties_total: number;
    charges_total: number;
    landed_total: number;
    charges_vat: number;
    vat_effective_rate: number | null;
    error: string | null;
  };
}

export interface ImportCandidate {
  id: number;
  number: string;
  supplier_name: string | null;
  received_date: string | null;
  lines: { purchase_order_line_id: number; product_name: string | null; quantity: number }[];
}

export async function listImports() {
  const { data } = await api.get<{ results: ImportSummary[] }>("/import-files");
  return data.results;
}

export async function listImportCandidates() {
  const { data } = await api.get<{ results: ImportCandidate[] }>("/import-files/candidates");
  return data.results;
}

export async function getImport(id: number) {
  const { data } = await api.get<ImportDetail>(`/import-files/${id}`);
  return data;
}

export async function saveImport(id: number | null, input: Record<string, unknown>) {
  const { data } = id
    ? await api.put<ImportDetail>(`/import-files/${id}`, input)
    : await api.post<ImportDetail>("/import-files", input);
  return data;
}

export async function deleteImport(id: number) {
  await api.delete(`/import-files/${id}`);
}

export async function validateImport(id: number) {
  const { data } = await api.post<ImportDetail>(`/import-files/${id}/validate`);
  return data;
}

export async function payCustoms(id: number, input: Record<string, unknown>) {
  const { data } = await api.post<ImportDetail>(`/import-files/${id}/pay-customs`, input);
  return data;
}
