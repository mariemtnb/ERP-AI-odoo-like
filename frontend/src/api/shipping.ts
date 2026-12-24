import { api } from "./client";
import { downloadBlob } from "./reports";
import type { Paginated } from "@/types";

export interface ShipmentLine {
  id: number;
  sale_line: number;
  product: number;
  product_sku: string | null;
  product_name: string | null;
  quantity: string;
}
export interface LineQty { line: number; quantity: number }

export interface Shipment {
  id: number;
  number: string;
  sale: number | null;
  sale_number: string | null;
  customer: number | null;
  customer_name: string | null;
  carrier: string;
  tracking_number: string | null;
  address: string;
  status: "pending" | "shipped" | "delivered" | "cancelled";
  shipped_at: string | null;
  delivered_at: string | null;
  warehouse: number | null;
  warehouse_name: string | null;
  backorder_of: string | null;
  /** Steps it is prepared in; null when it leaves straight from the shelves. */
  route_steps: number | null;
  /** Shipment line id -> quantity prepared. */
  ready: Record<number, number> | null;
  packages: number | null;
  weight: number | null;
  /** Goods carried; empty for a shipment that only tracks a parcel. */
  lines: ShipmentLine[];
}

export interface SaleDeliveries {
  delivery_status: "pending" | "partial" | "complete" | null;
  /** Sale line id -> quantity no shipment carries yet. */
  unplanned: Record<number, number>;
  shipments: Shipment[];
}

export async function saleDeliveries(saleId: number) {
  const { data } = await api.get<SaleDeliveries>(`/sales/${saleId}/deliveries/`);
  return data;
}
export function printShipment(s: Shipment, doc: "note" | "picking") {
  return downloadBlob(`/shipments/${s.id}/${doc}/`, {}, `${doc === "note" ? "BL" : "Preparation"}-${s.number}.pdf`);
}

export async function listShipments(params: Record<string, unknown> = {}) {
  const { data } = await api.get<Paginated<Shipment>>("/shipments/", { params: { page_size: 100, ...params } });
  return data.results;
}
export async function createShipment(input: { sale?: number | null; customer?: number | null; carrier: string; address?: string; lines?: LineQty[] }) {
  const { data } = await api.post<Shipment>("/shipments/", input);
  return data;
}
export async function shipShipment(id: number, input: { tracking_number?: string; carrier?: string; warehouse?: number; backorder?: boolean; lines?: LineQty[] }) {
  const { data } = await api.post<Shipment>(`/shipments/${id}/ship/`, input);
  return data;
}
export async function deliverShipment(id: number) {
  const { data } = await api.post<Shipment>(`/shipments/${id}/deliver/`);
  return data;
}
export async function cancelShipment(id: number) {
  const { data } = await api.post<Shipment>(`/shipments/${id}/cancel/`);
  return data;
}
