import { api } from "@/api/client";
import type { BankAccount, BankTransaction, InstrumentKind, MatchSuggestion, Paginated, PaymentInstrument } from "@/types";

export type Lang = "fr" | "ar";

/* ── statement import ── */

export const STATEMENT_COLUMNS = ["date", "value_date", "label", "reference", "amount", "debit", "credit", "balance"] as const;
export type StatementColumn = (typeof STATEMENT_COLUMNS)[number];

export interface StatementMapping {
  header_row: number;
  columns: Partial<Record<StatementColumn, number | null>>;
  date_format: "auto" | "dmy" | "mdy" | "ymd";
  inverted: boolean;
}

export interface StatementPreview {
  count: number;
  ignored: number;
  rows: { operation_date: string; label: string; reference: string; amount: number }[];
  grid: string[][];
  mapping: StatementMapping;
  saved_mapping: boolean;
  problem: string | null;
}

function statementForm(accountId: number, file: File, mapping?: StatementMapping | null) {
  const form = new FormData();
  form.append("bank_account_id", String(accountId));
  form.append("file", file);
  if (mapping) form.append("mapping", JSON.stringify(mapping));
  return form;
}

const multipart = { headers: { "Content-Type": "multipart/form-data" } };

export const previewStatement = async (accountId: number, file: File, mapping?: StatementMapping | null) =>
  (await api.post<StatementPreview>("/bank-transactions/preview", statementForm(accountId, file, mapping), multipart)).data;

export const importStatement = async (accountId: number, file: File, mapping: StatementMapping, save: boolean) => {
  const form = statementForm(accountId, file, mapping);
  form.append("save_mapping", save ? "1" : "0");
  return (await api.post<{ imported: number; skipped: number }>("/bank-transactions/import", form, multipart)).data;
};

/* ── reconciliation proposals ── */

export interface Proposal {
  transaction: BankTransaction;
  suggestion: MatchSuggestion;
}

export const listProposals = async (accountId: number) =>
  (await api.get<{ results: Proposal[] }>("/reconciliation/proposals", { params: { bank_account: accountId } })).data.results;

export const acceptProposals = async (accountId: number, items: Proposal[]) =>
  (
    await api.post<{ matched: number; errors: { transaction_id: number; detail: string }[] }>("/reconciliation/proposals", {
      bank_account_id: accountId,
      items: items.map((p) => ({ transaction_id: p.transaction.id, type: p.suggestion.type, id: p.suggestion.id })),
    })
  ).data;

/* ── account settings: bank forms and transfer file ── */

export interface PrintField {
  show: boolean;
  x: number;
  y: number;
  width: number;
  size: number;
}

export interface PrintLayout {
  width: number;
  height: number;
  offset_x: number;
  offset_y: number;
  line_height: number;
  fields: Record<string, PrintField>;
}

export interface TransferFormat {
  extension: "csv" | "txt";
  encoding: "utf-8" | "windows-1252" | "ascii";
  uppercase: boolean;
  header: string;
  line: string;
  footer: string;
}

export interface AccountTools {
  print_layouts: Record<InstrumentKind, PrintLayout>;
  transfer_format: TransferFormat;
  tokens: { line: string[]; common: string[] };
}

export const getAccountTools = async (id: number) => (await api.get<AccountTools>(`/bank-accounts/${id}/tools`)).data;
export const savePrintLayout = async (id: number, kind: InstrumentKind, layout: PrintLayout) =>
  (await api.put<AccountTools>(`/bank-accounts/${id}/print-layouts/${kind}`, layout)).data;
export const saveTransferFormat = async (id: number, format: TransferFormat) =>
  (await api.put<AccountTools>(`/bank-accounts/${id}/transfer-format`, format)).data;
export const getBankAccount = async (id: number) => (await api.get<BankAccount>(`/bank-accounts/${id}`)).data;
export const saveRib = async (id: number, rib: string) =>
  (await api.patch<BankAccount & { warnings: string[] }>(`/bank-accounts/${id}`, { rib })).data;

/* ── bordereaux de remise ── */

export interface Remittance {
  id: number;
  number: string;
  kind: InstrumentKind;
  bank_account_label: string | null;
  remittance_date: string;
  total: string;
  items_count: number;
}

export const listRemittances = async (kind: InstrumentKind) =>
  (await api.get<Paginated<Remittance>>("/bank-remittances", { params: { kind } })).data;
export const listRemittanceCandidates = async (kind: InstrumentKind, accountId: number) =>
  (await api.get<{ results: PaymentInstrument[] }>("/bank-remittances/candidates", { params: { kind, bank_account: accountId } })).data.results;
export const createRemittance = async (input: {
  kind: InstrumentKind;
  bank_account_id: number;
  remittance_date: string;
  instrument_ids: number[];
}) => (await api.post<Remittance>("/bank-remittances", input)).data;

/* ── salary transfer ── */

export interface SalaryTransfer {
  lines: { code: string; name: string; rib: string; amount: number; problem: string | null }[];
  count: number;
  total: number;
  problems: { who: string; problem: string }[];
}

export const previewSalaryTransfer = async (runId: number, accountId: number) =>
  (await api.get<SalaryTransfer>(`/payroll/runs/${runId}/transfer`, { params: { bank_account: accountId } })).data;

/* ── downloads ── */

async function download(url: string, params: Record<string, unknown>, fallback: string) {
  try {
    const { data, headers } = await api.get(url, { params, responseType: "blob" });
    const href = URL.createObjectURL(data);
    const a = document.createElement("a");
    a.href = href;
    a.download = /filename="?([^";]+)/.exec(headers["content-disposition"] ?? "")?.[1] ?? fallback;
    a.click();
    URL.revokeObjectURL(href);
  } catch (e: any) {
    // The server's explanation arrives as a blob too.
    const body = e?.response?.data;
    if (body instanceof Blob) {
      const text = await body.text();
      let detail: string | undefined;
      try {
        detail = JSON.parse(text).detail;
      } catch {
        /* not JSON */
      }
      if (detail) throw new Error(detail);
    }
    throw e;
  }
}

export const downloadRemittance = (r: Remittance) => download(`/bank-remittances/${r.id}/pdf`, {}, `${r.number}.pdf`);
export const printInstrument = (i: { id: number; number: string }, lang: Lang) =>
  download(`/instruments/${i.id}/print`, { lang }, `${i.number}.pdf`);
export const printLayoutTest = (accountId: number, kind: InstrumentKind, lang: Lang) =>
  download(`/bank-accounts/${accountId}/print-layouts/${kind}/test`, { lang }, `test-${kind}.pdf`);
export const downloadSalaryTransfer = (
  runId: number,
  params: { bank_account: number; date: string; label: string; export: "file" | "pdf" },
) => download(`/payroll/runs/${runId}/transfer`, params, params.export === "pdf" ? "ordre-virement.pdf" : "virement.txt");
