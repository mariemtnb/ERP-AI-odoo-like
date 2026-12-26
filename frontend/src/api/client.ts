import axios from "axios";
import { getPrintLang, printsDocument } from "@/lib/printLang";

export const BASE_URL =
  import.meta.env.VITE_API_BASE_URL ?? "http://localhost:8000/api/v1";

export const api = axios.create({ baseURL: BASE_URL });

// --- token storage ---
const ACCESS_KEY = "erp_access";
const REFRESH_KEY = "erp_refresh";

export const tokens = {
  get access() {
    return localStorage.getItem(ACCESS_KEY);
  },
  get refresh() {
    return localStorage.getItem(REFRESH_KEY);
  },
  set(access: string, refresh?: string) {
    localStorage.setItem(ACCESS_KEY, access);
    if (refresh) localStorage.setItem(REFRESH_KEY, refresh);
  },
  clear() {
    localStorage.removeItem(ACCESS_KEY);
    localStorage.removeItem(REFRESH_KEY);
  },
};

/**
 * A whole list, so that the search and criteria of a page cover all of it and
 * not only the first page. Stops at 1000 rows, the most recent first.
 */
export async function getAll<P extends { count: number; results: unknown[] }>(url: string, params: Record<string, unknown> = {}): Promise<P> {
  const size = 100;
  const page = async (n: number) => (await api.get<P>(url, { params: { ...params, page_size: size, ...(n > 1 ? { page: n } : {}) } })).data;
  const first = await page(1);
  const pages = Math.min(Math.ceil((first.count ?? 0) / size), 10);
  const rest = await Promise.all(Array.from({ length: Math.max(0, pages - 1) }, (_, i) => page(i + 2)));
  return { ...first, results: [...first.results, ...rest.flatMap((r) => r.results)] };
}

api.interceptors.request.use((config) => {
  // The server answers in the language of the screen.
  config.headers["Accept-Language"] = document.documentElement.lang || "en";
  if (printsDocument(config.url, config.responseType)) config.params = { ...config.params, print_lang: getPrintLang() };
  if (tokens.access) config.headers.Authorization = `Bearer ${tokens.access}`;
  return config;
});

// On 401: try one refresh, replay the request; on failure go to /login.
let refreshing: Promise<string> | null = null;

api.interceptors.response.use(
  (res) => res,
  async (error) => {
    const original = error.config;
    if (error.response?.status !== 401 || original._retried || !tokens.refresh) {
      throw error;
    }
    original._retried = true;
    try {
      refreshing ??= axios
        .post(`${BASE_URL}/auth/refresh/`, { refresh: tokens.refresh })
        .then((r) => {
          tokens.set(r.data.access, r.data.refresh);
          return r.data.access as string;
        })
        .finally(() => (refreshing = null));
      const access = await refreshing;
      original.headers.Authorization = `Bearer ${access}`;
      return api(original);
    } catch {
      tokens.clear();
      window.location.href = "/login";
      throw error;
    }
  }
);
