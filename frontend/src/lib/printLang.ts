import { useSyncExternalStore } from "react";

/** The language of printed documents, apart from the language of the screen. */
export type PrintLang = "fr" | "ar" | "both";
export const PRINT_LANGS: PrintLang[] = ["fr", "ar", "both"];

const KEY = "erp_print_lang";
const listeners = new Set<() => void>();

export function getPrintLang(): PrintLang {
  const v = localStorage.getItem(KEY) as PrintLang;
  return PRINT_LANGS.includes(v) ? v : "fr";
}

export function setPrintLang(v: PrintLang) {
  localStorage.setItem(KEY, v);
  listeners.forEach((f) => f());
}

function subscribe(f: () => void) {
  listeners.add(f);
  return () => { listeners.delete(f); };
}

export const usePrintLang = () => useSyncExternalStore(subscribe, getPrintLang);

/** Requests that produce a document: file downloads, and messages sent with one attached. */
export function printsDocument(url = "", responseType?: string) {
  return responseType === "blob" || /\/sales\/\d+\/email$/.test(url) || /\/collections\/reminders\/\d+\/send$/.test(url);
}
