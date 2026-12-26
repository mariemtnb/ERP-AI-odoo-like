import { api } from "./client";
import { saveFile } from "./payAutomation";

/* ─────────────── remarks, complaints and work reports ─────────────── */

export const SUBJECTS = ["customer", "supplier", "purchase", "product", "employee", "work_order"] as const;
export type Subject = (typeof SUBJECTS)[number];
export const REMARK_KINDS = ["remark", "complaint", "suggestion", "praise", "report"] as const;
export type RemarkKind = (typeof REMARK_KINDS)[number];
export type RemarkStatus = "open" | "in_progress" | "resolved";
export type Priority = "low" | "normal" | "high";
export interface Choice { id: number; name: string }

export interface Remark {
  id: number;
  number: string;
  subject_type: Subject;
  subject_id: number;
  subject_name: string;
  kind: RemarkKind;
  priority: Priority;
  status: RemarkStatus;
  title: string;
  body: string;
  remark_date: string;
  due_date: string | null;
  late: boolean;
  assigned_to: number | null;
  assignee: string | null;
  author: string | null;
  resolution: string;
  resolved_at: string | null;
  can_edit: boolean;
  can_handle: boolean;
}

const results = async <T>(url: string, params: Record<string, unknown> = {}) => (await api.get<{ results: T[] }>(url, { params })).data.results;

export const listRemarks = (params: Record<string, unknown> = {}) => results<Remark>("/remarks", params);
export const remarkSubjects = (type: Subject, search: string) => results<Choice>("/remarks/subjects", { type, search });
export const remarkPeople = () => results<Choice>("/remarks/people");
export const saveRemark = async (id: number | null, body: Record<string, unknown>) =>
  (await (id ? api.patch<Remark>(`/remarks/${id}`, body) : api.post<Remark>("/remarks", body))).data;
export const setRemarkStatus = async (id: number, status: RemarkStatus, resolution = "") => (await api.post<Remark>(`/remarks/${id}/status`, { status, resolution })).data;
export const deleteRemark = (id: number) => api.delete(`/remarks/${id}`);

/* ─────────────── reports ─────────────── */

export type ReportKind = "customers" | "suppliers" | "employees" | "production" | "maintenance" | "parts" | "remarks" | "demand" | "tracking" | "kpi";
export type Cell = string | number | null;
export interface ActivityReport {
  kind: ReportKind;
  columns: { key: string; type: string }[];
  rows: Record<string, Cell>[];
  totals: Record<string, Cell>;
  cards: [string, Cell, string][];
}

/** The workshop and the supply pages have their own address, so a role limited to them can open their reports. */
export const reportUrl = (kind: ReportKind, from: "reports" | "supply" | "workshop" = "reports") =>
  from === "workshop" ? "/production/report" : from === "supply" ? `/supply-chain/${kind}` : `/reports/activity/${kind}`;
export const getActivity = async (url: string, params: Record<string, unknown>) => (await api.get<ActivityReport>(url, { params })).data;
export const saveActivity = (url: string, kind: ReportKind, params: Record<string, unknown>, type: "pdf" | "csv") => saveFile(url, `rapport-${kind}.${type}`, { ...params, export: type });

/* ─────────────── purchase requests ─────────────── */

export interface PurchaseRequest {
  id: number;
  number: string;
  status: "pending" | "approved" | "rejected" | "ordered" | "cancelled";
  reason: string;
  needed_by: string | null;
  requester: string | null;
  decider: string | null;
  decision_note: string;
  order_number: string | null;
  rfq_number: string | null;
  mine: boolean;
  lines: { product: number; product_name: string | null; sku: string | null; quantity: string; in_stock: string | null; note: string }[];
  created_at: string;
}
export const listRequests = () => results<PurchaseRequest>("/purchase-requests");
export const createRequest = async (body: { reason: string; needed_by: string | null; lines: { product: number; quantity: number; note?: string }[] }) =>
  (await api.post<PurchaseRequest>("/purchase-requests", body)).data;
export const requestAction = async (id: number, action: "decide" | "order" | "rfq" | "cancel", body: Record<string, unknown> = {}) =>
  (await api.post<PurchaseRequest>(`/purchase-requests/${id}/${action}`, body)).data;

/* ─────────────── supplier returns ─────────────── */

export interface SupplierReturn {
  id: number;
  number: string;
  return_date: string;
  supplier_name: string | null;
  order_number: string | null;
  bill_number: string | null;
  reason: string;
  credit_ref: string;
  replacement: boolean;
  total_amount: string;
  vat_amount: string;
  lines: { product_name: string | null; sku: string | null; quantity: string; unit_price: string; subtotal: number }[];
}
export interface ReturnableOrder {
  id: number;
  number: string;
  supplier_name: string | null;
  bill: string | null;
  lines: { id: number; product_name: string; product_sku: string; returnable: number; unit_price: string }[];
}
export const listSupplierReturns = () => results<SupplierReturn>("/supplier-returns");
export const returnableOrders = () => results<ReturnableOrder>("/supplier-returns/orders");
export const createSupplierReturn = async (body: Record<string, unknown>) => (await api.post<SupplierReturn>("/supplier-returns", body)).data;
export const setCreditRef = async (id: number, credit_ref: string) => (await api.patch<SupplierReturn>(`/supplier-returns/${id}`, { credit_ref })).data;

export const setExpectedDate = async (purchase: number, expected_date: string | null) => (await api.patch(`/purchases/${purchase}/expected`, { expected_date })).data;
