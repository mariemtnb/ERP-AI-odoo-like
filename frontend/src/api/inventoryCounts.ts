import { api } from "./client";

export interface CountLine {
  id: number;
  product_id: number;
  product_name: string | null;
  sku: string | null;
  unit: string | null;
  lot_id: number | null;
  lot_number: string | null;
  expiry_date: string | null;
  book_qty: string;
  counted_qty: string | null;
  difference: string;
  unit_cost: string;
  value: string;
  note: string;
}

export interface InventoryCount {
  id: number;
  number: string;
  warehouse_id: number;
  warehouse_name: string | null;
  count_date: string;
  status: "counting" | "validated" | "cancelled";
  scope: "all" | "selection";
  notes: string;
  line_count: number;
  counted_count: number;
  total_gain: string;
  total_loss: string;
  journal_entry_id: number | null;
  validated_at: string | null;
  created_at: string;
  lines?: CountLine[];
}

export const listCounts = async () => (await api.get<{ results: InventoryCount[] }>("/inventory-counts")).data.results;
export const getCount = async (id: number) => (await api.get<InventoryCount>(`/inventory-counts/${id}`)).data;
export const startCount = async (input: { warehouse_id: number; count_date: string; category_ids?: number[]; notes?: string }) =>
  (await api.post<InventoryCount>("/inventory-counts", input)).data;
export const recordCount = async (id: number, lines: { id: number; counted_qty: string | null; note?: string }[]) =>
  (await api.post<InventoryCount>(`/inventory-counts/${id}/lines`, { lines })).data;
export const validateCount = async (id: number, zero_uncounted: boolean) =>
  (await api.post<InventoryCount>(`/inventory-counts/${id}/validate`, { zero_uncounted })).data;
export const cancelCount = async (id: number) => (await api.post<InventoryCount>(`/inventory-counts/${id}/cancel`)).data;

async function download(url: string, params: Record<string, unknown>, name: string) {
  const { data } = await api.get(url, { params, responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = name;
  a.click();
  URL.revokeObjectURL(href);
}

export const downloadSheet = (c: InventoryCount, blind: boolean) =>
  download(`/inventory-counts/${c.id}/sheet`, { blind: blind ? 1 : 0 }, `${c.number}-comptage.pdf`);
export const downloadInventoryBook = (asOf: string) =>
  download("/inventory-book", { as_of: asOf, format: "pdf" }, `livre-inventaire-${asOf}.pdf`);
