import { api } from "./client";

export interface CashListing {
  year: number;
  limit: number;
  suppliers: { payment_id: number; number: string; date: string; party: string | null; amount: number; fine: number }[];
  suppliers_total: number;
  fines_total: number;
  customers: { kind: "payment" | "pos"; id: number; number: string; date: string; party: string | null; identity: string; amount: number; identified: boolean; penalty: number }[];
  customers_total: number;
  penalties_total: number;
}

export const getCashPayments = async (year: number) => (await api.get<CashListing>("/cash-payments", { params: { year } })).data;

export async function downloadCashCsv(year: number) {
  const { data } = await api.get("/cash-payments", { params: { year, format: "csv" }, responseType: "blob" });
  const href = URL.createObjectURL(data);
  const a = document.createElement("a");
  a.href = href;
  a.download = `especes-${year}.csv`;
  a.click();
  URL.revokeObjectURL(href);
}
