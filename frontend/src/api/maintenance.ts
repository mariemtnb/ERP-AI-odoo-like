import { api, getAll } from "./client";
import type { Paginated } from "@/types";

export interface Equipment {
  id: number;
  number: string;
  name: string;
  category: string;
  serial_number: string;
  location: string;
  fixed_asset: number | null;
  employee: number | null;
  employee_name: string | null;
  supplier: number | null;
  supplier_name: string | null;
  purchase_date: string | null;
  warranty_until: string | null;
  under_warranty: boolean;
  status: "active" | "retired";
  is_down: boolean;
  notes: string;
  next_service: string | null;
}
export interface Plan {
  id: number;
  name: string;
  every: number;
  unit: "day" | "month";
  next_date: string;
  remind_days: number;
  is_active: boolean;
}
export interface Cost {
  id: number;
  label: string;
  amount: string;
  vendor_bill: number | null;
  vendor_bill_number: string | null;
  product: number | null;
  product_name: string | null;
  quantity: string | null;
}
export interface MaintenanceRequest {
  id: number;
  number: string;
  equipment: number;
  equipment_name: string | null;
  equipment_number: string | null;
  under_warranty: boolean;
  kind: "breakdown" | "service";
  title: string;
  description: string;
  urgent: boolean;
  stopped: boolean;
  status: "reported" | "in_progress" | "done" | "cancelled";
  due_date: string | null;
  is_late: boolean;
  reported_by_email: string | null;
  assigned_to: number | null;
  assigned_to_email: string | null;
  supplier: number | null;
  supplier_name: string | null;
  created_at: string;
  started_at: string | null;
  done_at: string | null;
  resolution: string;
  can_work: boolean;
  /** Managers only. */
  total_cost?: number;
  costs?: Cost[];
}
export interface EquipmentDetail extends Equipment {
  plans: Plan[];
  requests: MaintenanceRequest[];
  /** Managers only. */
  summary: {
    purchase_cost: string | null; total_cost: number; year_cost: number; cost_ratio: number | null; breakdowns: number; days_stopped: number;
  } | null;
}
export interface Choice { id: number; name: string }
export interface Options {
  users: Choice[];
  employees: Choice[];
  suppliers: Choice[];
  assets: (Choice & { date: string | null; cost: string; category: string })[];
  bills: (Choice & { left: number })[];
}
export type EquipmentInput = Partial<Pick<Equipment, "name" | "category" | "serial_number" | "location" | "fixed_asset" | "employee" | "supplier" | "purchase_date" | "warranty_until" | "notes">> & { purchase_cost?: number | null };
export type CostInput = { label?: string; amount?: number; vendor_bill?: number; product?: number; quantity?: number };

const post = async <T>(url: string, body?: unknown) => (await api.post<T>(url, body)).data;

export const listEquipment = async (params: { status?: string; search?: string }) =>
  (await getAll<Paginated<Equipment>>("/equipment/", params)).results;
export const getEquipment = async (id: number) => (await api.get<EquipmentDetail>(`/equipment/${id}/`)).data;
export const saveEquipment = async (id: number | null, input: EquipmentInput) =>
  id ? (await api.patch<Equipment>(`/equipment/${id}/`, input)).data : post<Equipment>("/equipment/", input);
export const retireEquipment = (id: number) => post<Equipment>(`/equipment/${id}/retire/`);
export const addPlan = (equipment: number, input: Omit<Plan, "id" | "is_active">) => post<Plan>(`/equipment/${equipment}/plans/`, input);
export const updatePlan = async (id: number, input: Partial<Plan>) => (await api.patch<Plan>(`/maintenance/plans/${id}/`, input)).data;
export const maintenanceOptions = async () => (await api.get<Options>("/maintenance/options/")).data;

export const listRequests = async (params: { status: "open" | "closed"; mine?: 1 }) =>
  (await getAll<Paginated<MaintenanceRequest>>("/maintenance/", params)).results;
export const reportRequest = (input: { equipment: number; kind?: string; title: string; description?: string; urgent?: boolean; stopped?: boolean; due_date?: string | null }) =>
  post<MaintenanceRequest>("/maintenance/", input);
export const assignRequest = (id: number, input: { user: number | null; supplier: number | null; due_date: string | null }) =>
  post<MaintenanceRequest>(`/maintenance/${id}/assign/`, input);
export const moveRequest = (id: number, to: "start" | "finish" | "cancel", body?: { resolution?: string }) =>
  post<MaintenanceRequest>(`/maintenance/${id}/${to}/`, body);
export const addCost = (id: number, input: CostInput) => post<MaintenanceRequest>(`/maintenance/${id}/costs/`, input);
export const removeCost = async (id: number) => (await api.delete<MaintenanceRequest>(`/maintenance/costs/${id}/`)).data;
