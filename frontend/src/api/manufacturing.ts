import { api, getAll } from "./client";
import type { Paginated } from "@/types";
import type { Choice, Priority } from "./activity";

export interface BomComponent {
  component: number;
  component_name: string | null;
  sku: string | null;
  quantity: string;
  in_stock: string | null;
}
export interface Step { name: string; minutes: number | null; done_at?: string | null; done_by?: string | null }
/** Of materials, labour, overheads, all together, and for one unit. */
export interface Costs { material: number; labour: number; overhead: number; total: number; unit: number | null }
export interface Bom {
  id: number;
  product: number;
  product_name: string | null;
  sku: string | null;
  output_quantity: string;
  is_active: boolean;
  labour_cost: string;
  overhead_cost: string;
  steps: Step[];
  cost: Costs;
  components: BomComponent[];
}
export interface WorkOrder {
  id: number;
  number: string;
  bom: number;
  product: number;
  product_name: string | null;
  quantity: string;
  status: "draft" | "in_progress" | "done" | "cancelled";
  created_by_email: string | null;
  planned_start: string | null;
  planned_end: string | null;
  late: boolean;
  priority: Priority;
  workshop: string;
  equipment: number | null;
  equipment_name: string | null;
  employee: number | null;
  employee_name: string | null;
  notes: string;
  steps: Step[];
  produced_qty: string;
  scrap_qty: string;
  remaining: number;
  progress: number;
  costs: Costs;
}
export interface WorkOrderDetail extends WorkOrder {
  requirements: { component: number; name: string; sku: string; required: number; in_stock: number }[];
  standard: Costs | null;
  logs: { id: number; log_date: string; employee_name: string | null; good_qty: string; scrap_qty: string; hours: string; material_cost: string; labour_cost: string; overhead_cost: string; total_cost: number; note: string }[];
}
export interface Need { product: number; name: string; sku: string; needed: number; in_stock: number; incoming: number; missing: number; orders: string[]; first_date: string | null }

export const listBoms = async () => (await api.get<{ results: Bom[] }>("/boms/")).data.results;
export const saveBom = async (id: number | null, body: Record<string, unknown>) => (await (id ? api.put<Bom>(`/boms/${id}`, body) : api.post<Bom>("/boms/", body))).data;
export const listWorkOrders = async () => (await getAll<Paginated<WorkOrder>>("/work-orders/")).results;
export const getWorkOrder = async (id: number) => (await api.get<WorkOrderDetail>(`/work-orders/${id}`)).data;
export const saveWorkOrder = async (id: number | null, body: Record<string, unknown>) =>
  (await (id ? api.patch<WorkOrderDetail>(`/work-orders/${id}`, body) : api.post<WorkOrderDetail>("/work-orders/", body))).data;
export const workOrderAction = async (id: number, action: "start" | "complete" | "cancel" | "close") => (await api.post<WorkOrderDetail>(`/work-orders/${id}/${action}/`)).data;
export const produce = async (id: number, body: Record<string, unknown>) => (await api.post<WorkOrderDetail>(`/work-orders/${id}/produce`, body)).data;
export const toggleStep = async (id: number, index: number) => (await api.post<WorkOrderDetail>(`/work-orders/${id}/steps/${index}`)).data;
export const materialNeeds = async () => (await api.get<{ results: Need[] }>("/production/needs")).data.results;
export const planOptions = async () => (await api.get<{ equipment: Choice[]; employees: Choice[] }>("/production/options")).data;
