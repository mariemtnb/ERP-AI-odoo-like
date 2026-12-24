import { api } from "./client";

export interface IncomeRow { code: string; label: string; n: number; p: number; total: boolean }

export interface YearEnd {
  year: number;
  start: string;
  end: string;
  unit: "millimes" | "dinars";
  income_statement: IncomeRow[];
  checks: { total_assets: number; total_liabilities: number; cash_change: number; cash_other: number };
  unmapped: string[];
  files: { form: string; label: string; filename: string; errors: string[] }[];
  liasse_error: string | null;
  liasse_error_code: "matricule" | null;
  deadlines: { rne: string };
}

export const NOTE_KEYS = ["basis", "policies", "key_events", "after_closing", "other"] as const;
export type NoteKey = (typeof NOTE_KEYS)[number];

export interface FinancialNotes {
  year: number;
  texts: Record<NoteKey, string>;
  fixed_assets: { rows: unknown[]; total: Record<string, number> };
  provisions: unknown[];
  debts: unknown[];
  commitments: { discounted_bills: number; leasing_rents: number };
}

export const getYearEnd = async (year: number) => (await api.get<YearEnd>("/year-end", { params: { year } })).data;
export const getNotes = async (year: number) => (await api.get<FinancialNotes>("/year-end/notes", { params: { year } })).data;
export const saveNote = async (year: number, key: NoteKey, body: string) =>
  (await api.put<FinancialNotes>("/year-end/notes", { year, key, body })).data;

async function download(url: string, params: Record<string, unknown>, name: string) {
  const { data } = await api.get(url, { params, responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = name;
  a.click();
  URL.revokeObjectURL(href);
}

export const downloadIncomeStatement = (year: number) => download("/year-end/income-statement", { year }, `etat-de-resultat-${year}.pdf`);
export const downloadNotes = (year: number) => download("/year-end/notes/pdf", { year }, `notes-etats-financiers-${year}.pdf`);
export const downloadLiasse = (year: number, nature: "P" | "D", act: number) =>
  download("/year-end/liasse", { year, nature, act }, `liasse-fiscale-${year}.zip`);
export const downloadPack = (year: number) => download("/year-end/pack", { year }, `etats-financiers-${year}.zip`);
