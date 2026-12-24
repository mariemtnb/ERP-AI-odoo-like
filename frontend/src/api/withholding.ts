import { api } from "./client";
import type { Payment } from "@/types";

export interface WithholdingRate {
  id: number;
  code: string;
  label: string;
  rate: string;
  threshold: string;
  is_active: boolean;
  /** DGI operation code used in the TEJ file (RS1_…, RS7_…). */
  tej_operation_code?: string | null;
}

export interface WithholdingRow {
  payment_id: number;
  payment_number: string;
  certificate_number: string;
  date: string;
  party_id: number | null;
  party_name: string | null;
  party_tax_id: string;
  code: string | null;
  rate: number;
  gross: number;
  withholding: number;
  net: number;
}

export interface WithholdingListing {
  year: number;
  direction: "inbound" | "outbound";
  rows: WithholdingRow[];
  by_month: { month: string; count: number; gross: number; withholding: number }[];
  by_party: { party_id: number | null; party_name: string | null; party_tax_id: string; count: number; gross: number; withholding: number }[];
  total_gross: number;
  total_withholding: number;
}

export async function listWithholdingRates() {
  const { data } = await api.get<{ results: WithholdingRate[] }>("/withholding-rates");
  return data.results;
}

export async function createWithholdingRate(input: Partial<WithholdingRate>) {
  const { data } = await api.post<WithholdingRate>("/withholding-rates", input);
  return data;
}

export async function updateWithholdingRate(id: number, input: Partial<WithholdingRate>) {
  const { data } = await api.patch<WithholdingRate>(`/withholding-rates/${id}`, input);
  return data;
}

export async function listWithholdings(year: number, direction: "inbound" | "outbound") {
  const { data } = await api.get<WithholdingListing>("/withholdings", { params: { year, direction } });
  return data;
}

export async function recordPayment(input: Record<string, unknown>) {
  const { data } = await api.post<Payment>("/payments", input);
  return data;
}

async function download(url: string, params: Record<string, unknown>, filename: string) {
  const { data } = await api.get(url, { params, responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(href);
}

export function downloadCertificate(paymentId: number, certificateNumber: string) {
  return download(`/payments/${paymentId}/certificate`, {}, `${certificateNumber || "certificat"}.pdf`);
}

export function downloadWithholdingCsv(year: number, direction: "inbound" | "outbound") {
  const name = direction === "outbound" ? "retenues-operees" : "retenues-subies";
  return download("/withholdings/export", { year, direction }, `${name}-${year}.csv`);
}

/** Same rule as the backend, for the live preview in payment forms. */
export function previewWithholding(rate: WithholdingRate | undefined, gross: number, invoiceTotal: number) {
  if (!rate || !(gross > 0)) return { rate: 0, withholding: 0, net: gross || 0, applies: false };
  const applies = invoiceTotal + 0.0005 >= Number(rate.threshold);
  const pct = applies ? Number(rate.rate) : 0;
  const withholding = Math.round(gross * pct * 10) / 1000; // 3 decimals: gross × pct / 100
  return { rate: pct, withholding, net: Math.round((gross - withholding) * 1000) / 1000, applies };
}
