import { api } from "./client";

export interface CnssRow {
  employee_id: number; code: string; name: string; cin: string; cnss_number: string;
  months: number[]; salary: number; employee_share: number; employer_share: number;
}
export interface CnssData {
  year: number; quarter: number; rows: CnssRow[]; total_salaries: number; employee_share: number;
  employer_share: number; total_due: number; missing_cnss_number: string[];
}
export interface CnssDeclaration {
  id: number; year: number; quarter: number; status: "draft" | "filed" | "paid"; data: CnssData;
  total_salaries: number; total_due: number; due_date: string; is_late: boolean;
  filed_at: string | null; paid_at: string | null; receipt_number: string; payment_entry_number: string | null;
}
export interface CnssQuarter { quarter: number; over: boolean; due_date: string; declaration: CnssDeclaration | null; preview: CnssData | null }

export interface EmployerDeclaration {
  year: number;
  annex1: { employee_id: number; name: string; cin: string; job: string; start: string; end: string; days: number;
    gross: number; taxable: number; irpp: number; css: number; net: number }[];
  annex2: { supplier_id: number; name: string; tax_id: string; type: number; label: string; gross: number; withholding: number; net: number }[];
  summary_lines: { line: number; code: string; label: string; rate: number | null; base: number; amount: number }[];
  total_withholdings: number;
  warnings: string[];
}

export async function listCnss(year: number) {
  const { data } = await api.get<{ year: number; quarters: CnssQuarter[] }>("/cnss-declarations", { params: { year } });
  return data;
}
export async function createCnss(year: number, quarter: number) {
  const { data } = await api.post<CnssDeclaration>("/cnss-declarations", { year, quarter });
  return data;
}
export async function cnssAction(id: number, action: "refresh" | "file" | "pay", body: Record<string, unknown> = {}) {
  const { data } = await api.post<CnssDeclaration>(`/cnss-declarations/${id}/${action}`, body);
  return data;
}
export async function getEmployerDeclaration(year: number) {
  const { data } = await api.get<EmployerDeclaration>(`/employer-declaration/${year}`);
  return data;
}

async function download(url: string, filename: string) {
  const { data, headers } = await api.get(url, { responseType: "blob" });
  const cd = String(headers["content-disposition"] ?? "");
  const m = cd.match(/filename="?([^"]+)"?/);
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = m?.[1] ?? filename;
  a.click();
  URL.revokeObjectURL(href);
}
export const downloadCnssFile = (d: CnssDeclaration) => download(`/cnss-declarations/${d.id}/download`, `cnss-T${d.quarter}-${d.year}.txt`);
export const downloadEmployerFiles = (year: number) => download(`/employer-declaration/${year}/files`, `declaration-employeur-${year}.zip`);
export const downloadSalaryCertificate = (year: number, employeeId: number) =>
  download(`/employer-declaration/${year}/certificates/${employeeId}`, `certificat-salaires-${year}.pdf`);
