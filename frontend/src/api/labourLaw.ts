import { api } from "./client";

/* ─────────────── public holidays ─────────────── */

export type HolidayKind = "fixed" | "islamic" | "other";

export interface HolidayRow {
  id: number;
  date: string;
  month_day: string;
  name: string;
  kind: HolidayKind;
  recurring: boolean;
  paid: boolean;
}

export interface HolidayDay {
  date: string;
  name: string;
  kind: HolidayKind;
  paid: boolean;
  id: number;
  recurring: boolean;
}

export interface HolidayYear {
  year: number;
  days: HolidayDay[];
  rows: HolidayRow[];
  islamic_missing: boolean;
}

export const getHolidays = async (year: number) =>
  (await api.get<HolidayYear>("/hr/holidays", { params: { year } })).data;

export interface HolidayInput {
  date: string;
  name: string;
  kind: HolidayKind;
  recurring: boolean;
  paid: boolean;
}

export const createHoliday = async (input: HolidayInput) => (await api.post<HolidayRow>("/hr/holidays", input)).data;
export const updateHoliday = async (id: number, input: HolidayInput) => (await api.patch<HolidayRow>(`/hr/holidays/${id}`, input)).data;
export const deleteHoliday = async (id: number) => { await api.delete(`/hr/holidays/${id}`); };

/* ─────────────── salary grids ─────────────── */

export interface SalaryGrid {
  id: number;
  convention: string;
  category: string;
  echelon: number;
  base_salary: string;
  step_years: number | null;
  is_active: boolean;
  label: string;
}

export interface GridInput {
  convention: string;
  category: string;
  echelon: number;
  base_salary: number;
  step_years: number | null;
  is_active: boolean;
  /** Also raise the employees in this cell from this day. */
  apply_from?: string | null;
}

export const listGrids = async () => (await api.get<SalaryGrid[]>("/payroll/grids")).data;
export const createGrid = async (input: GridInput) => (await api.post<SalaryGrid>("/payroll/grids", input)).data;
export const updateGrid = async (id: number, input: GridInput) => (await api.patch<SalaryGrid>(`/payroll/grids/${id}`, input)).data;
export const deleteGrid = async (id: number) => { await api.delete(`/payroll/grids/${id}`); };

export interface StepDue {
  employee: { id: number; code: string; full_name: string };
  from: SalaryGrid;
  to: SalaryGrid;
  due_date: string;
}

export const listStepsDue = async () => (await api.get<StepDue[]>("/payroll/steps-due")).data;
export const applyStep = async (employeeId: number) => (await api.post(`/employees/${employeeId}/step`, {})).data;
export const assignGrid = async (employeeId: number, salary_grid_id: number, date?: string) =>
  (await api.post(`/employees/${employeeId}/grid`, { salary_grid_id, date, reason: "manual" })).data;

export interface SalaryChange {
  id: number;
  effective_date: string;
  old_salary: string;
  new_salary: string;
  new_grid: string | null;
  reason: "hire" | "step" | "manual";
}

export const salaryHistory = async (employeeId: number) =>
  (await api.get<SalaryChange[]>(`/employees/${employeeId}/salary-history`)).data;

/* ─────────────── payroll settings (labour law part) ─────────────── */

export interface OvertimeRate { code: string; label: string; rate: number }

export interface AbsenceType { code: string; label: string; paid_percent: number; paid_percent_cnrps: number; certificate: boolean }

export interface LabourSettings {
  cnss_employee_rate: number;
  cnss_employer_rate: number;
  job_loss_employee_rate: number;
  job_loss_employer_rate: number;
  monthly_days: number;
  monthly_hours: number;
  absence_types: AbsenceType[];
  leave_days_per_month: number;
  leave_count_saturday: boolean;
  weekly_hours: number;
  overtime_rates: OvertimeRate[];
}

export const getPayrollSettings = async () => (await api.get<LabourSettings>("/payroll/settings")).data;
export const updatePayrollSettings = async (input: Partial<LabourSettings>) =>
  (await api.patch<LabourSettings>("/payroll/settings", input)).data;

/* ─────────────── overtime ─────────────── */

export const addOvertime = async (payslipId: number, hours: number, rate: string) =>
  (await api.post(`/payroll/payslips/${payslipId}/overtime`, { hours, rate })).data;

/* ─────────────── attestations ─────────────── */

/** Downloads an attestation PDF; resolves to an error code when there is nothing to attest. */
export async function downloadAttestation(
  employee: { id: number; code: string }, kind: "travail" | "salaire", params: { months?: number; signatory?: string } = {},
): Promise<string | null> {
  try {
    const { data } = await api.get(`/employees/${employee.id}/attestation-${kind}`, { params, responseType: "blob" });
    const href = URL.createObjectURL(data);
    const a = document.createElement("a");
    a.href = href;
    a.download = `attestation-${kind}-${employee.code}.pdf`;
    a.click();
    URL.revokeObjectURL(href);
    return null;
  } catch (e: any) {
    const blob = e?.response?.data;
    if (blob instanceof Blob) {
      try {
        return JSON.parse(await blob.text())?.code ?? "error";
      } catch {
        return "error";
      }
    }
    return "error";
  }
}
