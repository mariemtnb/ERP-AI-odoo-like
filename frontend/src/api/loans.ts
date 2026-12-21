import { api } from "./client";

export interface LoanRow { id?: number; sequence: number; due_date: string; opening_balance: number; principal: number; interest: number;
  vat: number; total: number; closing_balance: number; status?: string; paid_at?: string | null; is_late?: boolean }
export interface Loan {
  id: number; number: string; kind: "loan" | "leasing"; label: string; lender: string; bank_account_id: number | null;
  principal: number; annual_rate: number; periods: number; frequency: string; method: string; deferral_periods: number;
  start_date: string; first_due_date: string; residual_value: number; vat_rate: number; status: "draft" | "active" | "closed";
  total_interest: number; remaining_principal: number; paid_count: number; next_due: string | null; schedule?: LoanRow[];
}

export const listLoans = async () => (await api.get<{ results: Loan[]; discounted: any[] }>("/loans")).data;
export const getLoan = async (id: number) => (await api.get<Loan>(`/loans/${id}`)).data;
export const previewLoan = async (terms: Record<string, unknown>) => (await api.post<{ schedule: LoanRow[] }>("/loans/preview", terms)).data.schedule;
export const createLoan = async (body: Record<string, unknown>) => (await api.post<Loan>("/loans", body)).data;
export const activateLoan = async (id: number) => (await api.post<Loan>(`/loans/${id}/activate`)).data;
export const payLoanInstallment = async (id: number) => (await api.post(`/loan-installments/${id}/pay`)).data;
