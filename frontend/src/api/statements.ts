import { api } from "./client";

export interface BsLine { label: string; amount: number; accounts: { code: string; name: string; amount: number }[] }
export interface BalanceSheet {
  as_of: string; year_start: string; assets: Record<string, BsLine>; liabilities: Record<string, BsLine>;
  groups: Record<string, number>; total_assets: number; total_equity_and_liabilities: number; difference: number;
}
export interface CashFlow {
  from: string; to: string;
  operating: Record<"result" | "non_cash" | "inventories" | "receivables" | "other_assets" | "suppliers" | "other_liabilities" | "total", number>;
  investing: { fixed_assets: number; total: number }; financing: { loans: number; equity: number; total: number };
  net_change: number; cash_open: number; cash_close: number; difference: number;
}
export interface GlLine { line_id: number; date: string; number: string; journal: string | null; label: string; debit: number; credit: number; balance: number; lettering: string | null }
export interface GlAccount { code: string; name: string; opening: number; lines: GlLine[]; total_debit: number; total_credit: number; closing: number }
export interface JournalBook { code: string; name: string; total_debit: number; total_credit: number;
  entries: { number: string; date: string; memo: string; lines: { account: string; name: string; label: string; debit: number; credit: number }[] }[] }
export interface LetteringPartner { partner_type: "customer" | "supplier"; partner_id: number; name: string; open_lines: number; balance: number }
export interface LetteringLine { id: number; date: string; number: string; account: string; label: string; debit: number; credit: number; lettering: string | null }

type P = Record<string, string | number | undefined>;
const clean = (p: P) => Object.fromEntries(Object.entries(p).filter(([, v]) => v !== undefined && v !== ""));

export const getBalanceSheet = async (as_of: string) => (await api.get<BalanceSheet>("/statements/balance-sheet", { params: { as_of } })).data;
export const getCashFlow = async (from: string, to: string) => (await api.get<CashFlow>("/statements/cash-flow", { params: { from, to } })).data;
export const getGeneralLedger = async (p: P) => (await api.get<{ accounts: GlAccount[] }>("/statements/general-ledger", { params: clean(p) })).data;
export const getJournals = async (p: P) => (await api.get<{ journals: JournalBook[] }>("/statements/journals", { params: clean(p) })).data;

export async function exportStatement(kind: "balance-sheet" | "cash-flow" | "general-ledger" | "journals", params: P, format: "pdf" | "csv", filename: string) {
  const { data } = await api.get(`/statements/${kind}`, { params: { ...clean(params), export: format }, responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(href);
}

export const listLetteringPartners = async () => (await api.get<{ results: LetteringPartner[] }>("/lettering/partners")).data.results;
export const listLetteringLines = async (type: string, id: number, all = false) =>
  (await api.get<{ results: LetteringLine[] }>(`/lettering/${type}/${id}/lines`, { params: all ? { all: 1 } : {} })).data.results;
export const letterLines = async (line_ids: number[]) => (await api.post<{ lettering: string }>("/lettering/letter", { line_ids })).data;
export const autoLetter = async (type: string, id: number) => (await api.post<{ matches: number }>(`/lettering/${type}/${id}/auto`)).data;
export const unletter = async (type: string, id: number, code: string) => (await api.delete(`/lettering/${type}/${id}/${code}`)).data;

export const getYearResult = async (id: number) => (await api.get<{ result: number; status: string; name: string; allocation_entry_id: number | null }>(`/fiscal-years/${id}/result`)).data;
export const allocateResult = async (id: number, body: { reserves: number; dividends: number; date: string }) => (await api.post(`/fiscal-years/${id}/allocate`, body)).data;
