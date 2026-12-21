import { describe, expect, it } from "vitest";
import { STRINGS } from "./translations";

/** Every screen is offered in English, French and Arabic: no language may lag behind. */
describe("translations", () => {
  const keys = (lang: keyof typeof STRINGS) => Object.keys(STRINGS[lang]).sort();

  it("French and Arabic have exactly the English keys", () => {
    const en = keys("en");
    for (const lang of ["fr", "ar"] as const) {
      const other = keys(lang);
      expect(en.filter((k) => !other.includes(k)), `missing in ${lang}`).toEqual([]);
      expect(other.filter((k) => !en.includes(k)), `only in ${lang}`).toEqual([]);
    }
  });

  it("no text is empty", () => {
    for (const lang of ["en", "fr", "ar"] as const) {
      const empty = Object.entries(STRINGS[lang]).filter(([, v]) => typeof v !== "string" || v.trim() === "").map(([k]) => k);
      expect(empty, `empty in ${lang}`).toEqual([]);
    }
  });

  it("placeholders like {n} survive translation", () => {
    const holes = (s: string) => (s.match(/\{\w+\}/g) ?? []).sort().join(",");
    const wrong = Object.keys(STRINGS.en).filter(
      (k) => holes(STRINGS.en[k]) !== holes(STRINGS.fr[k] ?? "") || holes(STRINGS.en[k]) !== holes(STRINGS.ar[k] ?? ""),
    );
    expect(wrong).toEqual([]);
  });

  it("Arabic text is actually Arabic", () => {
    // A copy-pasted English or French string in the Arabic table is a common slip.
    const latinOnly = Object.entries(STRINGS.ar)
      .filter(([k, v]) => /[a-z]{4,}/i.test(v) && !/[\u0600-\u06FF]/.test(v) && STRINGS.en[k] !== v)
      .map(([k]) => k);
    expect(latinOnly).toEqual([]);
  });
});
