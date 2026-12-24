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

/** Credit the customer for what will never be delivered. */
export async function closeSaleRemainder(id: number) {
  const { data } = await api.post<BusinessDoc>(`/sales/${id}/close-remainder/`);
  return data;
}

/** Receive specific quantities of a purchase order (partial receipt). */
export async function receivePurchase(id: number, lines: { line: number; quantity: number }[]) {
  const { data } = await api.post<BusinessDoc>(`/purchases/${id}/receive/`, { lines });
  return data;
}
