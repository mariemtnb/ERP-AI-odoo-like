import { api } from "./client";
import type { Payslip } from "./payroll";
import type { Paginated } from "@/types";

/* ─────────────── hours, lateness, absences ─────────────── */

export type TimeKind = "overtime" | "late" | "absence";

export interface TimeEntry {
  id: number;
  employee: number;
  employee_name: string;
  kind: TimeKind;
  work_date: string;
  end_date: string | null;
  hours: number;
  days: number;
  rate_code: string;
  absence_type: string;
  justified: boolean;
  certificate_ref: string;
  certificate_date: string | null;
  certificate_late: boolean;
  note: string;
}

export interface TimeSummary {
  employee: number;
  employee_name: string;
  overtime_hours: number;
  late_hours: number;
  absence_days: number;
  added: number;
  removed: number;
  over_weekly_cap: boolean;
}

export const listTime = async (params: Record<string, unknown>) => (await api.get<Paginated<TimeEntry>>("/payroll/time", { params })).data;
export const timeSummary = async (month: string) => (await api.get<TimeSummary[]>("/payroll/time/summary", { params: { month } })).data;
export const suggestRate = async (date: string) => (await api.get<{ rate_code: string }>("/payroll/time/suggest-rate", { params: { date } })).data.rate_code;
export const saveTime = async (id: number | null, input: Record<string, unknown>) =>
  (id ? await api.patch<TimeEntry>(`/payroll/time/${id}`, input) : await api.post<TimeEntry>("/payroll/time", input)).data;
export const deleteTime = async (id: number) => { await api.delete(`/payroll/time/${id}`); };

/* ─────────────── social cover ─────────────── */

export interface SchemeComponent { label: string; employee_rate: number; employer_rate: number; base: "gross" | "permanent" }

export interface SocialScheme {
  id: number;
  code: string;
  fund: "cnss" | "cnrps";
  name: string;
  category: string;
  base_mode: "salary" | "fixed";
  fixed_base: number | null;
  components: SchemeComponent[];
  uses_settings: boolean;
  employee_rate: number;
  employer_rate: number;
  is_default: boolean;
  to_confirm: boolean;
  source: string;
  is_active: boolean;
}

export const listSchemes = async () => (await api.get<SocialScheme[]>("/payroll/schemes")).data;
export const saveScheme = async (id: number | null, input: Partial<SocialScheme>) =>
  (id ? await api.patch<SocialScheme>(`/payroll/schemes/${id}`, input) : await api.post<SocialScheme>("/payroll/schemes", input)).data;

/* ─────────────── pay items (rubriques) ─────────────── */

export interface PayrollItem {
  id: number;
  code: string;
  name: string;
  type: "earning" | "deduction";
  calc: "fixed" | "percent" | "score";
  default_value: number;
  social: boolean;
  permanent: boolean;
  taxable: boolean;
  /** Paid once in the year (13th month…): taxed as such. */
  one_off: boolean;
  note: string;
  is_active: boolean;
}

export const listItems = async () => (await api.get<PayrollItem[]>("/payroll/items")).data;
export const saveItem = async (id: number | null, input: Partial<PayrollItem>) =>
  (id ? await api.patch<PayrollItem>(`/payroll/items/${id}`, input) : await api.post<PayrollItem>("/payroll/items", input)).data;
export const addItem = async (payslipId: number, input: { item: number; value: number; score?: number }) =>
  (await api.post<Payslip>(`/payroll/payslips/${payslipId}/items`, input)).data;

/* ─────────────── simulator ─────────────── */

export interface SocialDetail { label: string; base: number; employee_rate: number; employer_rate: number; employee: number; employer: number }

export interface Simulation {
  base_salary: number;
  bonus: number;
  absence: number;
  gross: number;
  cnss_employee: number;
  cnss_employer: number;
  taxable_base: number;
  irpp: number;
  css: number;
  net: number;
  tfp: number;
  foprolos: number;
  employer_cost: number;
  detail: SocialDetail[];
  scheme: SocialScheme | null;
}

export const simulatePay = async (input: Record<string, unknown>) => (await api.post<Simulation>("/payroll/simulate", input)).data;
