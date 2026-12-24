import { api } from "./client";
import type { Payment } from "@/types";

export type TejState = "pending" | "in_draft" | "filed" | "cancelled";

export interface TejOperation { rate_vat: number; ht: number; tva: number; ttc: number; rs: number; net: number; year: string }

export interface TejRow {
  payment_id: number;
  payment_number: string;
  certificate_number: string;
  date: string;
  supplier_id: number | null;
  supplier_name: string | null;
  operation_code: string | null;
  gross: number;
  withholding: number;
  state: TejState;
  tej_number: string;
  declaration_id: number | null;
  issues: string[];
  operations: TejOperation[];
}

export interface TejDeclaration {
  id: number;
  period: string;
  year: number;
  month: number;
  act: 0 | 1;
  status: "draft" | "filed";
  filename: string;
  added_count: number;
  modified_count: number;
  cancelled_count: number;
  total_withholding: string;
  filed_at: string | null;
  filed_reference: string;
  created_at: string;
}

export interface TejMonth {
  year: number;
  month: number;
  deadline: string;
  late: boolean;
  company_issues: string[];
  rows: TejRow[];
  counts: { total: number; pending: number; in_draft: number; filed: number; with_issues: number };
  total_withholding: number;
  fine_at_risk: number;
  declarations: TejDeclaration[];
}

export interface TejYear {
  year: number;
  months: { month: number; period: string; deadline: string; total: number; pending: number; filed: number; withholding: number; late: boolean; fine_at_risk: number }[];
}

export const getTejYear = async (year: number) => (await api.get<TejYear>("/tej", { params: { year } })).data;
export const getTejMonth = async (year: number, month: number) => (await api.get<TejMonth>(`/tej/${year}/${month}`)).data;

export const buildTejFile = async (input: { year: number; month: number; act: 0 | 1; modify?: number[]; cancel?: number[] }) =>
  (await api.post<TejDeclaration>("/tej/declarations", input)).data;

export const fileTejDeclaration = async (id: number, filed_at: string, reference: string) =>
  (await api.post<TejDeclaration>(`/tej/declarations/${id}/file`, { filed_at, reference })).data;

export const deleteTejDeclaration = async (id: number) => { await api.delete(`/tej/declarations/${id}`); };

export const setTejNumber = async (paymentId: number, tej_number: string) =>
  (await api.patch<Payment>(`/payments/${paymentId}/tej-number`, { tej_number })).data;

export async function downloadTejFile(d: TejDeclaration) {
  const { data } = await api.get(`/tej/declarations/${d.id}/xml`, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = d.filename;
  a.click();
  URL.revokeObjectURL(href);
}
