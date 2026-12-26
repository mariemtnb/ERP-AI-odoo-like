import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { helpFor, loadHelp } from "@/lib/help";
import { useI18n } from "@/lib/i18n";

const TARGET = "[data-help],[data-tip],button,a[href],input,select,textarea,label,th,[role=tab]";
const DELAY = 350;

/** What is written on an element, without the choices or fields it holds. */
export function ownText(el: Element): string {
  let out = "";
  el.childNodes.forEach((n) => {
    if (n.nodeType === Node.TEXT_NODE) out += n.textContent;
    else if (n instanceof Element && !/^(SELECT|INPUT|TEXTAREA|SVG|OPTION)$/i.test(n.tagName) && n.getAttribute("role") !== "tooltip") out += " " + ownText(n);
  });
  return out.trim();
}

/** The label a person would read for this control. */
export function labelOf(el: Element): string[] {
  const names: (string | null)[] = [el.getAttribute("aria-label")];
  if (el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement) {
    const label = el.labels?.[0] ?? el.parentElement?.querySelector(":scope > label") ?? el.parentElement?.parentElement?.querySelector(":scope > label");
    // A label may hold a hint under its title: its first piece of text is the title.
    if (label) names.unshift(ownText(label), ownText(label.firstElementChild ?? label));
    names.push(el.getAttribute("placeholder"));
  } else names.push(ownText(el), el.firstElementChild && ownText(el.firstElementChild), el.getAttribute("title"));
  return names.filter((n): n is string => !!n);
}

/** Hovering (or reaching with the keyboard) a field, button, column or page shows what it is for. */
export function HelpLayer() {
  const { lang, t } = useI18n();
  const [tip, setTip] = useState<{ el: Element; text: string } | null>(null);
  const [pos, setPos] = useState<{ left: number; top: number } | null>(null);
  const bubble = useRef<HTMLDivElement>(null);

  useEffect(() => {
    let timer = 0;
    let current: Element | null = null;
    let keyboard = false;
    const hide = () => { window.clearTimeout(timer); current = null; setTip(null); };

    const show = (start: EventTarget | null) => {
      const el = start instanceof Element ? start.closest(TARGET) : null;
      if (el === current) return;
      hide();
      if (!el) return;
      current = el;
      timer = window.setTimeout(async () => {
        await loadHelp();
        if (current !== el || !el.isConnected) return;
        const key = el.closest("[data-help]")?.getAttribute("data-help");
        const names = labelOf(el);
        let text = names.reduce<string | null>((found, n) => found ?? helpFor(lang, n, key), key ? helpFor(lang, "", key) : null);
        text ??= el.closest("[data-tip]")?.getAttribute("data-tip") ?? null;
        // Nothing to add to what is already written there.
        if (!text || el.getAttribute("title") === text || el.textContent?.trim() === text) return;
        const field = el.matches("input,select,textarea") ? (el as HTMLInputElement) : el instanceof HTMLLabelElement ? (el.control as HTMLInputElement | null) : null;
        setTip({ el, text: field?.required ? `${text} ${t("help.required")}` : text });
      }, DELAY);
    };

    const over = (e: PointerEvent) => { if (e.pointerType !== "touch") { keyboard = false; show(e.target); } };
    const focus = (e: FocusEvent) => { if (keyboard) show(e.target); };
    const down = () => { keyboard = false; hide(); };
    const key = (e: KeyboardEvent) => { keyboard = e.key === "Tab"; if (e.key !== "Tab") hide(); };
    document.addEventListener("pointerover", over);
    document.addEventListener("focusin", focus);
    document.addEventListener("pointerdown", down, true);
    document.addEventListener("keydown", key, true);
    document.addEventListener("scroll", hide, true);
    document.documentElement.addEventListener("pointerleave", hide);
    return () => {
      hide();
      document.removeEventListener("pointerover", over);
      document.removeEventListener("focusin", focus);
      document.removeEventListener("pointerdown", down, true);
      document.removeEventListener("keydown", key, true);
      document.removeEventListener("scroll", hide, true);
      document.documentElement.removeEventListener("pointerleave", hide);
    };
  }, [lang, t]);

  useLayoutEffect(() => {
    if (!tip || !bubble.current) { setPos(null); return; }
    const a = tip.el.getBoundingClientRect();
    const b = bubble.current.getBoundingClientRect();
    const left = Math.max(8, Math.min(a.left + a.width / 2 - b.width / 2, window.innerWidth - b.width - 8));
    const above = a.top - b.height - 8;
    // Above by default: a list opens below its field.
    setPos({ left, top: above >= 8 ? above : Math.min(a.bottom + 8, window.innerHeight - b.height - 8) });
    const before = tip.el.getAttribute("aria-describedby");
    tip.el.setAttribute("aria-describedby", [before, "help-bubble"].filter(Boolean).join(" "));
    return () => { if (before) tip.el.setAttribute("aria-describedby", before); else tip.el.removeAttribute("aria-describedby"); };
  }, [tip]);

  if (!tip) return null;
  return createPortal(
    <div ref={bubble} id="help-bubble" role="tooltip"
      className="pointer-events-none fixed z-[200] max-w-[300px] rounded-md bg-text px-3 py-2 text-xs font-medium leading-snug text-bg shadow-3"
      style={{ left: pos?.left ?? 0, top: pos?.top ?? 0, visibility: pos ? "visible" : "hidden" }}>
      {tip.text}
    </div>,
    document.body,
  );
}
