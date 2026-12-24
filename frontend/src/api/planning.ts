import { api } from "./client";

// ---- budgets ----
export interface Budget {
  id: number; name: string; starts_on: string; ends_on: string; status: "draft" | "approved"; approved_by_email: string | null;
}
export interface BudgetFigures { budget: number; planned: number; actual: number }
export interface BudgetRow extends BudgetFigures {
  account_id: number; code: string; name: string; type: "income" | "expense"; variance: number; used_pct: number | null;
  monthly_budget: Record<string, number>; monthly_actual: Record<string, number>;
}
export interface BudgetReport extends Budget {
  as_of: string; months: string[]; rows: BudgetRow[]; totals: Record<"income" | "expense" | "result", BudgetFigures>;
}
export interface BudgetLineInput { account_id: number; amounts: Record<string, number> }

export const listBudgets = async () => (await api.get<{ results: Budget[] }>("/budgets")).data.results;
export const createBudget = async (body: { name: string; starts_on: string; ends_on: string }) => (await api.post<BudgetReport>("/budgets", body)).data;
export const getBudget = async (id: number, asOf?: string) =>
  (await api.get<BudgetReport>(`/budgets/${id}`, { params: asOf ? { as_of: asOf } : {} })).data;
export const saveBudget = async (id: number, lines: BudgetLineInput[]) => (await api.put<BudgetReport>(`/budgets/${id}`, { lines })).data;
export const deleteBudget = async (id: number) => (await api.delete(`/budgets/${id}`)).data;
export const budgetAction = async (id: number, action: "approve" | "reopen") => (await api.post<BudgetReport>(`/budgets/${id}/${action}`)).data;
export const budgetFromPreviousYear = async (id: number, pct: number) =>
  (await api.get<{ lines: BudgetLineInput[] }>(`/budgets/${id}/previous-year`, { params: { pct } })).data.lines;

// ---- prepaid expenses and deferred income ----
export interface DeferralLine { id?: number; due_on: string; amount: number; status?: "pending" | "posted" | "cancelled" }
export interface Deferral {
  id: number; number: string; kind: "expense" | "income"; label: string; reference: string; account_code: string; account_name: string;
  amount: number; recorded_on: string; starts_on: string; ends_on: string; method: string; status: "running" | "done" | "stopped";
  remaining: number; lines: DeferralLine[];
}
export interface CutoffSale { sale_id: number; number: string; customer: string | null; amount: number }
export interface Cutoff { id: number; cutoff_date: string; amount: number; detail: CutoffSale[]; status: "posted" | "cancelled" }

export const listDeferrals = async () => (await api.get<{ results: Deferral[]; cutoffs: Cutoff[] }>("/deferrals")).data;
export const previewDeferral = async (terms: Record<string, unknown>) =>
  (await api.post<{ lines: DeferralLine[] }>("/deferrals/preview", terms)).data.lines;
export const createDeferral = async (body: Record<string, unknown>) => (await api.post<Deferral>("/deferrals", body)).data;
export const stopDeferral = async (id: number) => (await api.post<Deferral>(`/deferrals/${id}/stop`)).data;
export const previewCutoff = async (date: string) =>
  (await api.get<{ date: string; total: number; sales: CutoffSale[] }>("/delivery-cutoffs/preview", { params: { date } })).data;
export const createCutoff = async (date: string) => (await api.post<Cutoff>("/delivery-cutoffs", { date })).data;
export const cancelCutoff = async (id: number) => (await api.post<Cutoff>(`/delivery-cutoffs/${id}/cancel`)).data;
