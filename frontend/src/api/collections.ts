import { api } from "./client";

export interface OpenItem { type: string; id: number; number: string; date: string; due_date: string; amount: number; paid: number; open: number; days_overdue: number; plan_id?: number }
export interface AgingRow { customer_id: number; name: string; is_doubtful: boolean; credit_limit: number | null; total: number; oldest_days: number;
  not_due: number; d1_30: number; d31_60: number; d61_90: number; over_90: number }
export interface Reminder { id: number; customer_id: number; customer_name: string | null; level: number; amount_overdue: number; oldest_days: number;
  items: OpenItem[]; channels: Record<string, string>; created_at: string }
export interface InterestPreview { plan_id: number; rate: number; total: number; lines: { sequence: number; due_date: string; open: number; days: number; interest: number }[] }
export interface CustomerCredit {
  customer_id: number; name: string; email: string; phone: string; credit_limit: number | null; credit_hold: boolean; is_doubtful: boolean;
  balance: number; overdue: number; uncleared_instruments: number; exposure: number; available: number | null;
  issues: { code: string; message: string }[]; items: OpenItem[];
  doubtful_amount: number; provision_amount: number; written_off_amount: number;
  plans: { id: number; number: string; interest: InterestPreview }[];
  reminders: Reminder[];
  interest_notes: { id: number; number: string; amount: number; created_at: string }[];
}
export interface DunningCandidate { customer_id: number; name: string; email: string; phone: string; level: number; oldest_days: number; amount_overdue: number;
  last_reminder: { level: number; date: string } | null; due: boolean }

export const getAging = async () => (await api.get<{ as_of: string; rows: AgingRow[]; totals: Record<string, number> }>("/collections/aging")).data;
export const getCustomerCredit = async (id: number) => (await api.get<CustomerCredit>(`/collections/customers/${id}`)).data;
export const getDunning = async () => (await api.get<{ candidates: DunningCandidate[]; recent: Reminder[] }>("/collections/dunning")).data;
export const createReminder = async (customerId: number, level?: number) =>
  (await api.post<Reminder>(`/collections/customers/${customerId}/reminders`, level ? { level } : {})).data;
export const sendReminder = async (id: number, channels: string[]) => (await api.post<Reminder>(`/collections/reminders/${id}/send`, { channels })).data;
export const chargeInterest = async (planId: number) => (await api.post(`/collections/plans/${planId}/interest`)).data;
export const markDoubtful = async (id: number, provision_percent: number) => (await api.post(`/collections/customers/${id}/doubtful`, { provision_percent })).data;
export const setProvision = async (id: number, amount: number) => (await api.post(`/collections/customers/${id}/provision`, { amount })).data;
export const writeOff = async (id: number, amount: number, vatJustification?: string) =>
  (await api.post(`/collections/customers/${id}/write-off`, vatJustification ? { amount, recover_vat: true, vat_justification: vatJustification } : { amount })).data;
export const getBounced = async () => (await api.get<{ results: any[] }>("/collections/bounced")).data.results;
export const followup = async (id: number, step: string, date: string, notes = "") =>
  (await api.post(`/collections/instruments/${id}/followup`, { step, date, notes })).data;

async function download(url: string, filename: string) {
  const { data } = await api.get(url, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(href);
}
export const downloadLetter = (r: Reminder) => download(`/collections/reminders/${r.id}/letter`, `relance-${r.id}.pdf`);
export const downloadDebitNote = (n: { id: number; number: string }) => download(`/collections/interest-notes/${n.id}/pdf`, `${n.number}.pdf`);
