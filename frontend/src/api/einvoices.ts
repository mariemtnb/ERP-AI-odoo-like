import { api } from "./client";

export type EStatus = "draft" | "signed" | "sent" | "accepted" | "rejected";
export interface EInvoice {
  id: number; number: string; document_type: "invoice" | "credit_note"; customer_name: string | null; total: number;
  status: EStatus; signer: string | null; ttn_id: string | null; ttn_reference: string | null; ttn_message: string | null;
  errors: string[]; signed_at: string | null; sent_at: string | null; accepted_at: string | null;
}
export interface PendingDoc {
  document_type: "invoice" | "credit_note"; document_id: number; number: string; date: string | null;
  customer_name: string | null; total: number; issues: string[];
}
export interface EInvoiceSetup {
  scope: "off" | "selected" | "business" | "all"; since: string | null; connected: boolean;
  certificate: { installed: boolean; name: string | null; expires: string | null; error: string | null };
}

export const listEInvoices = async () =>
  (await api.get<{ setup: EInvoiceSetup; pending: PendingDoc[]; results: EInvoice[] }>("/einvoices")).data;
export const prepareEInvoice = async (d: PendingDoc) =>
  (await api.post<EInvoice>("/einvoices", { document_type: d.document_type, document_id: d.document_id })).data;
export const einvoiceAction = async (id: number, action: "rebuild" | "sign" | "send" | "refresh") =>
  (await api.post<EInvoice>(`/einvoices/${id}/${action}`)).data;
export async function importEInvoice(file: File) {
  const form = new FormData();
  form.append("file", file);
  return (await api.post<EInvoice>("/einvoices/import", form)).data;
}
export async function downloadEInvoice(e: EInvoice) {
  const { data } = await api.get(`/einvoices/${e.id}/xml`, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = `${e.number}.xml`;
  a.click();
  URL.revokeObjectURL(href);
}
