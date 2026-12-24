import { api } from "./client";
import type { Paginated } from "@/types";

export type TaskKind = "check" | "store" | "pick" | "pack";
export type RejectAction = "release" | "return" | "scrap";

export interface StockTaskLine {
  id: number;
  product: number;
  product_sku: string | null;
  product_name: string | null;
  quantity: string;
  done_qty: string;
  rejected_qty: string;
  pending_reject: number;
  note: string;
}
export interface StockTask {
  id: number;
  number: string;
  kind: TaskKind;
  status: "open" | "done" | "cancelled";
  warehouse: number;
  warehouse_name: string | null;
  source: string;
  packages: number | null;
  weight: string | null;
  done_by_email: string | null;
  done_at: string | null;
  created_at: string;
  lines: StockTaskLine[];
}
export interface RejectLine extends StockTaskLine {
  source: string;
  warehouse_name: string | null;
  done_at: string | null;
}
export type TaskCounts = Partial<Record<TaskKind | "reject", number>>;

export async function listTasks(params: { status: "open" | "done"; kind?: TaskKind }) {
  const { data } = await api.get<Paginated<StockTask> & { counts: TaskCounts }>("/stock-tasks/", { params: { page_size: 100, ...params } });
  return data;
}
export async function completeTask(id: number, input: {
  lines: { line: number; done: number; rejected?: number; note?: string }[]; packages?: number | null; weight?: number | null;
}) {
  const { data } = await api.post<StockTask>(`/stock-tasks/${id}/complete/`, input);
  return data;
}
export async function listRejects() {
  const { data } = await api.get<{ results: RejectLine[] }>("/stock-tasks/rejects/");
  return data.results;
}
export async function settleReject(line: number, action: RejectAction, quantity: number) {
  const { data } = await api.post(`/stock-tasks/rejects/${line}/settle/`, { action, quantity });
  return data;
}
