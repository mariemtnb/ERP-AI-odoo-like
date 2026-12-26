import { afterEach, describe, expect, it } from "vitest";
import { getPrintLang, printsDocument, setPrintLang } from "./printLang";

afterEach(() => localStorage.clear());

describe("language of printed documents", () => {
  it("starts in French and remembers the choice", () => {
    expect(getPrintLang()).toBe("fr");
    setPrintLang("both");
    expect(getPrintLang()).toBe("both");
  });

  it("ignores an unknown stored value", () => {
    localStorage.setItem("erp_print_lang", "de");
    expect(getPrintLang()).toBe("fr");
  });

  it("applies to downloads and to e-mailed documents only", () => {
    expect(printsDocument("/sales/4/invoice/", "blob")).toBe(true);
    expect(printsDocument("/sales/4/email")).toBe(true);
    expect(printsDocument("/collections/reminders/2/send")).toBe(true);
    expect(printsDocument("/sales/4")).toBe(false);
  });
});
