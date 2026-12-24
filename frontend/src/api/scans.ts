import { api } from "./client";
import type { Paginated } from "@/types";

export interface VatLine { rate: number | string; base: number | string; vat: number | string }

export interface ScanData {
  kind: string;
  category: string | null;
  issuer_name: string | null;
  issuer_tax_id: string | null;
  supplier_id: number | null;
  number: string | null;
  date: string | null;
  booking_date: string | null;
  due_date: string | null;
  total: number | null;
  vat_lines: VatLine[];
  stamp: number;
  vat_deductible: boolean;
  paid: boolean;
  payment_method: string | null;
  bank_account_id: number | null;
  settles_bill_id: number | null;
  purchase_order_id: number | null;
  summary: string | null;
}

export interface Scan {
  id: number;
  status: "reading" | "review" | "posted";
  filename: string;
  mime: string;
  data: ScanData | null;
  issues: string[];
  note: string;
  auto_posted: boolean;
  supplier_name: string | null;
  vendor_bill_number: string | null;
  vendor_bill_status: string | null;
  payment_number: string | null;
  created_by_email: string | null;
  created_at: string;
  posted_at: string | null;
  entries?: { number: string; lines: { account: string; name: string; debit: string; credit: string }[] }[];
}

export interface ScanList extends Paginated<Scan> {
  counts: Partial<Record<Scan["status"], number>>;
  auto_post: boolean;
}

export interface ScanOptions {
  categories: { key: string; account: string | null; vat_deductible: boolean }[];
  suppliers: { id: number; name: string }[];
  bank_accounts: { id: number; label: string }[];
}

export interface ScanLinks {
  bills: { id: number; number: string; supplier_ref: string; remaining: number }[];
  orders: { id: number; number: string; received: number }[];
}

export type ScanBooking = ScanData & { allow_duplicate?: boolean };

export const listScans = (params: Record<string, unknown>) => api.get<ScanList>("/scans", { params }).then((r) => r.data);
export const getScan = (id: number) => api.get<Scan>(`/scans/${id}`).then((r) => r.data);
export const scanOptions = () => api.get<ScanOptions>("/scans/options").then((r) => r.data);
export const scanLinks = (supplier: number) => api.get<ScanLinks>(`/scans/links/${supplier}`).then((r) => r.data);
export const scanFile = (id: number) => api.get<Blob>(`/scans/${id}/file`, { responseType: "blob" }).then((r) => r.data);
export const bookScan = (id: number, data: ScanBooking) => api.post<Scan>(`/scans/${id}/book`, data).then((r) => r.data);
export const undoScan = (id: number) => api.post<Scan>(`/scans/${id}/undo`).then((r) => r.data);
export const readScanAgain = (id: number) => api.post<Scan>(`/scans/${id}/read-again`).then((r) => r.data);
export const deleteScan = (id: number) => api.delete(`/scans/${id}`);
export const setAutoPost = (auto_post: boolean) => api.put("/scans/settings", { auto_post });

export function uploadScan(file: File) {
  const form = new FormData();
  form.append("file", file);
  return api.post<Scan>("/scans", form, { headers: { "Content-Type": "multipart/form-data" } }).then((r) => r.data);
}
