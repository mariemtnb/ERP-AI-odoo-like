import { act, fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { HelpLayer } from "@/components/HelpLayer";
import { Label } from "@/components/ui/label";
import { I18nProvider, useI18n } from "./i18n";
import { help } from "./strings/help";
import { STRINGS } from "./translations";

function Form() {
  const { t } = useI18n();
  return <><Label htmlFor="q">{t("docs.qty")} (kg)</Label><input id="q" required /><button>Zzz</button><HelpLayer /></>;
}

describe("help", () => {
  it("explains existing labels, in the three languages", () => {
    // Explanations of things that have no label of their own: used through data-help.
    const direct = ["spc.value", "flt.choose", "flt.typeHere", "flt.dates", "lst.open", "pos.tile", "hr.chooseEmployee", "prm.tick"];
    expect(Object.keys(help).filter((k) => !direct.includes(k) && !STRINGS.fr[k])).toEqual([]);
    for (const [k, v] of Object.entries(help)) {
      expect(v.length === 3 && v.every((x) => x.trim().length > 0), k).toBe(true);
      expect(/[\u0600-\u06FF]/.test(v[2]), k).toBe(true);
    }
  });

  it("shows the explanation of a field on hover and hides it on click", async () => {
    localStorage.setItem("erp-lang", "en");
    vi.stubGlobal("PointerEvent", MouseEvent);
    render(<I18nProvider><Form /></I18nProvider>);
    fireEvent.pointerOver(screen.getByRole("textbox"));
    expect((await screen.findByRole("tooltip", { hidden: true }, { timeout: 3000 })).textContent).toMatch(/^Number of pieces.*Required\.$/);
    act(() => { fireEvent.pointerDown(document.body); });
    expect(screen.queryByRole("tooltip", { hidden: true })).toBeNull();
    fireEvent.pointerOver(screen.getByRole("button"));
    await new Promise((r) => setTimeout(r, 500));
    expect(screen.queryByRole("tooltip", { hidden: true })).toBeNull();
    vi.unstubAllGlobals();
  });
});
