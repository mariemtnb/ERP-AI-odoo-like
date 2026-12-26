import { api } from "./client";
import type { BusinessDoc, Paginated } from "@/types";

export interface ExtractedInvoice {
  supplier_name?: string | null;
  invoice_number?: string | null;
  date?: string | null;
  lines?: { description: string; quantity: number; unit_price: number }[];
  total?: number | null;
  matched_supplier_id?: number | null;
  error?: string;
}

export async function extractInvoice(file: File): Promise<ExtractedInvoice> {
  const form = new FormData();
  form.append("file", file);
  const { data } = await api.post<ExtractedInvoice>("/ocr/invoice/", form, {
    headers: { "Content-Type": "multipart/form-data" },
  });
  return data;
}

export function documentsApi(kind: "purchases" | "sales") {
  return {
    async list(params: Record<string, unknown> = {}) {
      const { data } = await api.get<Paginated<BusinessDoc>>(`/${kind}/`, { params });
      return data;
    },
    async get(id: number) {
      const { data } = await api.get<BusinessDoc>(`/${kind}/${id}/`);
      return data;
    },
    async create(payload: Record<string, unknown>) {
      const { data } = await api.post<BusinessDoc>(`/${kind}/`, payload);
      return data;
    },
    async action(id: number, name: "confirm" | "receive" | "cancel" | "approve" | "reject" | "close", body: Record<string, unknown> = {}) {
      const { data } = await api.post<BusinessDoc>(`/${kind}/${id}/${name}/`, body);
      return data;
    },
  };
}

export const listAgents = async () => (await api.get<{ id: number; name: string }[]>("/sales/agents")).data;

/** The customer's link; for a quote, sets how long it can be signed. */
export async function shareSale(id: number, body: { valid_until?: string; reopen?: boolean }) {
  const { data } = await api.post<{ portal_url: string; sale: BusinessDoc }>(`/sales/${id}/share`, body);
  return data;
}

/** The quote PDF: the signed copy once the customer signed. */
export async function downloadQuote(id: number, number: string) {
  const { data } = await api.get<Blob>(`/sales/${id}/quote`, { responseType: "blob" });
  const url = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = url;
  a.download = `${number}.pdf`;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** Credit the customer for what will never be delivered. */
export async function closeSaleRemainder(id: number) {
  const { data } = await api.post<BusinessDoc>(`/sales/${id}/close-remainder/`);
  return data;
}

/** Receive specific quantities of a purchase order (partial receipt). */
export async function receivePurchase(id: number, lines: { line: number; quantity: number }[], warehouse?: number) {
  const { data } = await api.post<BusinessDoc>(`/purchases/${id}/receive/`, { lines, warehouse });
  return data;
}
