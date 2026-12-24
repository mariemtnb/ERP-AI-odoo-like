import { api } from "@/api/client";
import type { PosOrder } from "@/api/pos";
import type { Paginated } from "@/types";

export type TicketOperation = "sale" | "refund" | "training";
export type TicketKind = "normal" | "copy" | "proforma";
export const ONSITE_CATEGORIES = ["first", "company", "person_real", "person_other"] as const;
export type OnsiteCategory = (typeof ONSITE_CATEGORIES)[number];

export interface PosTicket {
  id: number;
  number: string;
  operation: TicketOperation;
  kind: TicketKind;
  order: number | null;
  order_number: string | null;
  original_number: string | null;
  cashier: string | null;
  issued_at: string;
  total: string;
  signed: boolean;
  printed: boolean;
}

export interface PosClosure {
  id: number;
  number: number;
  business_date: string;
  first_ticket: string;
  last_ticket: string;
  total: string;
  automatic: boolean;
  report: {
    counts: Record<"sales" | "refunds" | "copies" | "training" | "proforma", number>;
    sales: string;
    refunds: string;
    net: string;
    net_vat: string;
    perpetual_total: string;
  };
}

export interface PosIncident {
  id: number;
  started_at: string;
  ended_at: string | null;
  declared_at: string | null;
  description: string;
  days: number;
  too_long: boolean;
}

export interface RegisterStatus {
  onsite: boolean;
  category: OnsiteCategory | null;
  deadline: string | null;
  mandatory: boolean;
  module_connected: boolean;
  register_id: string | null;
  imdf: string | null;
  missing: ("legal_name" | "trade_name" | "tax_id" | "register_id")[];
  unclosed_tickets: number;
  incident_days: number;
  incident_days_limit: number;
}

export interface JournalCheck {
  ok: boolean;
  tickets: number;
  closures: number;
  problems: string[];
}

export const listTickets = async (params: Record<string, unknown>) => (await api.get<Paginated<PosTicket>>("/pos/tickets", { params })).data;
export const copyTicket = async (id: number) => (await api.post<PosTicket>(`/pos/tickets/${id}/copy`)).data;
export const getPosOrder = async (id: number) => (await api.get<PosOrder>(`/pos/orders/${id}`)).data;
export const refundOrder = async (
  id: number,
  body: { method: string; reason: string; lines?: { line: number; quantity: number }[] }
) => (await api.post<PosOrder & { ticket: PosTicket }>(`/pos/orders/${id}/refund`, body)).data;

export const getRegisterStatus = async () => (await api.get<RegisterStatus>("/pos/register")).data;
export const listClosures = async (page: number) => (await api.get<Paginated<PosClosure>>("/pos/closures", { params: { page } })).data;
export const closeDay = async () => (await api.post<{ results: PosClosure[] }>("/pos/closures")).data.results;
export const verifyJournal = async () => (await api.get<JournalCheck>("/pos/journal/verify")).data;

export const listIncidents = async () => (await api.get<{ results: PosIncident[] }>("/pos/incidents")).data.results;
export const createIncident = async (body: { started_at: string; description: string }) => (await api.post<PosIncident>("/pos/incidents", body)).data;
export const updateIncident = async (id: number, body: { ended_at?: string; declared_at?: string }) =>
  (await api.patch<PosIncident>(`/pos/incidents/${id}`, body)).data;

/** Save a file; a JSON error sent instead of the file is read and thrown as a normal message. */
async function save(method: "get" | "post", url: string, name: string, params: Record<string, string> = {}) {
  try {
    const { data } = await api.request({ method, url, params, responseType: "blob" });
    const href = URL.createObjectURL(data as Blob);
    const a = document.createElement("a");
    a.href = href;
    a.download = name;
    a.click();
    URL.revokeObjectURL(href);
  } catch (e: any) {
    const blob = e?.response?.data;
    const detail = blob instanceof Blob ? await blob.text().then((s) => JSON.parse(s).detail as string).catch(() => "") : "";
    throw new Error(detail || e?.message);
  }
}

export const printTicket = (t: Pick<PosTicket, "id" | "number">) => save("post", `/pos/tickets/${t.id}/print`, `ticket-${t.number}.pdf`);
export const downloadClosure = (c: PosClosure) => save("get", `/pos/closures/${c.id}/pdf`, `cloture-${c.number}.pdf`);
export const exportJournal = (from: string, to: string) => save("get", "/pos/journal/export", `journal-caisse-${from}-${to}.csv`, { from, to });
