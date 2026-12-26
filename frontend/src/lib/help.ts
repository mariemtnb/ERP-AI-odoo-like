import { STRINGS, type Lang } from "./translations";
import type { Strings } from "./strings/types";

/** When each text was last drawn: two labels may read the same on different pages. */
const drawn = new Map<string, number>();
let clock = 0;
export const noteDrawn = (key: string) => { drawn.set(key, ++clock); };

const clean = (s: string) => s.replace(/\s*\([^()]*\)\s*$/, "").replace(/[\s:*…→·]+$/, "").replace(/\s+/g, " ").trim().toLowerCase();

let help: Strings | null = null;
let loading: Promise<void> | null = null;
const index = new Map<Lang, Map<string, string[]>>();

/** The explanations are a file of their own, fetched the first time one is needed. */
export function loadHelp(): Promise<void> {
  loading ??= import("./strings/help").then((m) => { help = m.help; }).catch(() => { loading = null; });
  return loading;
}

function labels(lang: Lang) {
  let map = index.get(lang);
  if (!map) {
    map = new Map();
    for (const key of Object.keys(help ?? {})) {
      const text = STRINGS[lang][key];
      if (!text) continue;
      for (const form of new Set([text.trim().toLowerCase(), clean(text)])) map.set(form, [...(map.get(form) ?? []), key]);
    }
    index.set(lang, map);
  }
  return map;
}

/** The explanation of a label as it reads on the page, or of a known key. */
export function helpFor(lang: Lang, labelText: string, key?: string | null): string | null {
  if (!help) return null;
  const found = key && help[key] ? [key] : labels(lang).get(labelText.replace(/\s+/g, " ").trim().toLowerCase()) ?? labels(lang).get(clean(labelText));
  if (!found) return null;
  const best = found.reduce((a, b) => ((drawn.get(b) ?? 0) > (drawn.get(a) ?? 0) ? b : a));
  return help[best][lang === "en" ? 0 : lang === "fr" ? 1 : 2];
}
