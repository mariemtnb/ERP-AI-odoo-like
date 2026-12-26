import { api } from "./client";
import type { Category, Paginated, Product } from "@/types";

export async function listCategories() {
  const { data } = await api.get<Paginated<Category>>("/categories/", {
    params: { page_size: 100 },
  });
  return data.results;
}

export async function createCategory(payload: Partial<Category>) {
  const { data } = await api.post<Category>("/categories/", payload);
  return data;
}

export async function deleteCategory(id: number) {
  await api.delete(`/categories/${id}/`);
}

export async function listProducts(params: Record<string, unknown> = {}) {
  const { data } = await api.get<Paginated<Product>>("/products/", { params });
  return data;
}

/** The active product carrying a scanned barcode, or this exact SKU; null when there is none. */
export async function lookupProduct(code: string): Promise<Product | null> {
  try {
    return (await api.get<Product>("/products/lookup", { params: { code } })).data;
  } catch (e: any) {
    if (e?.response?.status === 404 || e?.response?.status === 422) return null;
    throw e;
  }
}

export async function generateBarcodes() {
  return (await api.post<{ generated: number }>("/products/barcodes")).data.generated;
}

export async function createProduct(payload: Partial<Product>) {
  const { data } = await api.post<Product>("/products/", payload);
  return data;
}

export async function updateProduct(id: number, payload: Partial<Product>) {
  const { data } = await api.patch<Product>(`/products/${id}/`, payload);
  return data;
}

export type StockTotals = { pieces: number; value: number; low: number };
export const listStock = async (params: Record<string, unknown>) =>
  (await api.get<Paginated<Product> & { totals: StockTotals }>("/products", { params: { ...params, with_stock: 1 } })).data;

export const updateCategory = async (id: number, payload: Partial<Category>) => (await api.patch<Category>(`/categories/${id}`, payload)).data;

export const pricingRates = async () => (await api.get<{ vat_rate: number; fodec_rate: number }>("/products/pricing")).data;

export async function uploadProductImage(id: number, file: Blob, thumb: Blob) {
  const form = new FormData();
  form.append("file", file, "photo.jpg");
  form.append("thumb", thumb, "thumb.jpg");
  return (await api.post<Product>(`/products/${id}/image`, form)).data;
}
export const deleteProductImage = async (id: number) => (await api.delete<Product>(`/products/${id}/image`)).data;
export const productImage = async (id: number, size: "small" | "large") =>
  (await api.get<Blob>(`/products/${id}/image`, { params: size === "small" ? { size } : {}, responseType: "blob" })).data;

export async function deactivateProduct(id: number) {
  await api.delete(`/products/${id}/`);
}
