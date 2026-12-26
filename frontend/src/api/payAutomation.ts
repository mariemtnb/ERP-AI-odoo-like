import { api } from "./client";
import type { SocialDetail } from "./workTime";

/** Downloads a document; on failure, throws an Error carrying the server's own words. */
export async function saveFile(url: string, name: string, params: Record<string, unknown> = {}) {
  let data: Blob;
  try {
    data = (await api.get(url, { params, responseType: "blob" })).data;
  } catch (e: any) {
    const body = e?.response?.data;
    let detail = "";
    if (body instanceof Blob) { try { detail = JSON.parse(await body.text()).detail ?? ""; } catch { /* not a message */ } }
    throw new Error(detail);
  }
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = name;
  a.click();
  URL.revokeObjectURL(href);
}

/* ─────────────── repeating bonuses and allowances ─────────────── */

export interface EmployeeItem {
  id: number;
  employee: number;
  employee_name: string;
  item: number;
  item_name: string;
  type: "earning" | "deduction";
  calc: "fixed" | "percent" | "score";
  value: number;
  score: number;
  amount: number;
  /** null = every month */
  months: number[] | null;
  start_date: string | null;
  end_date: string | null;
}

export interface EmployeeItemInput { item: number; value: number; score?: number; months: number[]; start_date: string | null; end_date: string | null }

export const listEmployeeItems = async () => (await api.get<EmployeeItem[]>("/payroll/employee-items")).data;
export const createEmployeeItems = async (employees: number[], input: EmployeeItemInput) => (await api.post<EmployeeItem[]>("/payroll/employee-items", { ...input, employees })).data;
export const updateEmployeeItem = async (id: number, input: EmployeeItemInput) => (await api.patch<EmployeeItem>(`/payroll/employee-items/${id}`, input)).data;
export const deleteEmployeeItem = async (id: number) => { await api.delete(`/payroll/employee-items/${id}`); };

/* ─────────────── raises and back pay ─────────────── */

export interface BackPay { employee: number; employee_name: string; month: string; paid_salary: number; due_salary: number; amount: number }

export const listBackPay = async () => (await api.get<BackPay[]>("/payroll/back-pay")).data;
export const raiseSalaries = async (input: { employees: number[]; percent: number | null; amount: number | null; from: string }) =>
  (await api.post<{ changed: number }>("/payroll/raise", input)).data;
export const recoverAdvances = async (payslip: number) => (await api.post<{ added: number }>(`/payroll/payslips/${payslip}/advances`, {})).data;

/* ─────────────── tax and contributions ─────────────── */

export interface TaxFigures {
  gross: number; social_base: number; cnss_employee: number; cnss_employer: number; taxable: number; irpp: number; css: number; net: number;
}
export interface TaxRow extends TaxFigures {
  employee: number; code: string; name: string; fund: string; months: number; payslip: number | null;
  tax_due?: number; difference?: number;
}
export interface Taxes {
  from: string; to: string; estimated: boolean; draft: boolean; rows: TaxRow[]; totals: TaxFigures;
  to_pay: { cnss: number; cnrps: number; tax: number; tfp: number; foprolos: number };
}
export interface TaxYear {
  income: number; abatement: number; taxable: number; head_relief: number; children: number; child_relief: number; net: number;
  brackets: { from: number; upto: number | null; rate: number; part: number; tax: number }[]; irpp: number; css: number;
}
export interface TaxSteps {
  employee: number; name: string; month: string; estimated: boolean; changed: boolean; gross: number; not_taxable: number; scheme: string | null;
  detail: SocialDetail[]; cnss_employee: number; cnss_employer: number; irpp: number; css: number;
  steps: { after_contributions: number; year: TaxYear; once: { amount: number; irpp: number; css: number; year: TaxYear } | null };
}

export const getTaxes = async (from: string, to: string) => (await api.get<Taxes>("/payroll/taxes", { params: { from, to } })).data;
export const getTaxSteps = async (employee: number, month: string) => (await api.get<TaxSteps>(`/payroll/taxes/${employee}`, { params: { month } })).data;

/* ─────────────── leave of the staff ─────────────── */

export interface LeaveRow {
  employee: number; code: string; name: string; department: string; opening: number; accrued: number; used: number; remaining: number;
  pending: number; sick: number; unpaid: number; away_until: string | null; next_start: string | null; value: number;
}
export interface LeaveOverview { as_of: string; rate: number; rows: LeaveRow[]; totals: Record<"opening" | "accrued" | "used" | "remaining" | "pending" | "sick" | "unpaid" | "value", number> }

export const leaveOverview = async (as_of: string) => (await api.get<LeaveOverview>("/hr/leave/overview", { params: { as_of } })).data;
