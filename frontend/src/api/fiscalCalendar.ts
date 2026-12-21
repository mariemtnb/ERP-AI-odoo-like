import { api } from "./client";

export type DeadlineStatus = "done" | "overdue" | "due_soon" | "upcoming";

export interface Penalty { days: number; months: number; variable: number; fixed: number; total: number }

export interface Deadline {
  obligation: string;
  label: string;
  due_month: string;
  due_date: string;
  alert_days: number;
  tracked: boolean;
  subject: string | null;
  done: boolean;
  done_at: string | null;
  amount: number | null;
  reference: string;
  declaration_id: number | null;
  declaration_status: string | null;
  days_left: number;
  status: DeadlineStatus;
  penalty: Penalty | null;
}

export interface Obligation { id: number; code: string; label: string; months: number[]; day: number | null; alert_days: number; is_active: boolean }

export interface Certificate {
  id: number; type: "tax_clearance" | "cnss_clearance" | "other"; label: string; number: string;
  issued_at: string; expires_at: string; alert_days: number; days_left: number;
  state: "valid" | "expiring" | "expired"; has_file: boolean; notes: string;
}

export async function getCalendar(params: { from?: string; to?: string } = {}) {
  const { data } = await api.get<{ from: string; to: string; today: string; results: Deadline[] }>("/fiscal-calendar", { params });
  return data;
}
export async function markDeadlineDone(code: string, dueMonth: string, body: Record<string, unknown>) {
  await api.post(`/fiscal-calendar/${code}/${dueMonth}/done`, body);
}
export async function undoDeadline(code: string, dueMonth: string) {
  await api.delete(`/fiscal-calendar/${code}/${dueMonth}/done`);
}
export async function listObligations() {
  const { data } = await api.get<{ results: Obligation[] }>("/fiscal-obligations");
  return data.results;
}
export async function updateObligation(id: number, body: Partial<Obligation>) {
  const { data } = await api.patch<Obligation>(`/fiscal-obligations/${id}`, body);
  return data;
}
export async function listCertificates() {
  const { data } = await api.get<{ results: Certificate[] }>("/fiscal-certificates");
  return data.results;
}
export async function createCertificate(fields: Record<string, string>, file?: File | null) {
  const form = new FormData();
  Object.entries(fields).forEach(([k, v]) => v !== "" && form.append(k, v));
  if (file) form.append("file", file);
  const { data } = await api.post<Certificate>("/fiscal-certificates", form);
  return data;
}
export async function deleteCertificate(id: number) {
  await api.delete(`/fiscal-certificates/${id}`);
}
export async function downloadCertificateFile(c: Certificate) {
  const { data } = await api.get(`/fiscal-certificates/${c.id}/file`, { responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = `attestation-${c.expires_at}`;
  a.click();
  URL.revokeObjectURL(href);
}
