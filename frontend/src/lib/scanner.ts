import { useEffect, useRef } from "react";

const AZERTY = "à&é\"'(-è_ç";

/**
 * Scanners type like a US keyboard: on a computer set to AZERTY the digits
 * come out as "à&é…". Turn such a code back into digits.
 */
export function fixLayout(code: string): string {
  const chars = [...code];
  return chars.length >= 6 && chars.every((c) => AZERTY.includes(c)) ? chars.map((c) => AZERTY.indexOf(c)).join("") : code;
}

const GAP_MS = 50; // between two keys of a scanner; a person is slower
const MIN = 6;

/**
 * Barcodes scanned while the focus is anywhere on the page: a scanner types
 * very fast and ends with Enter. A field that caught the digits (a quantity,
 * say) gets its value back. Inputs marked `data-scan` handle Enter themselves.
 */
export function useScanner(onCode: (code: string) => void) {
  const cb = useRef(onCode);
  cb.current = onCode;
  useEffect(() => {
    let buf = "";
    let last = 0;
    let field: HTMLInputElement | null = null;
    let before = "";
    const onKey = (e: KeyboardEvent) => {
      const el = e.target as HTMLElement | null;
      if (el?.hasAttribute?.("data-scan") || e.ctrlKey || e.metaKey) return;
      const now = e.timeStamp;
      if (e.key.length === 1) {
        if (now - last > GAP_MS) {
          buf = "";
          field = el instanceof HTMLInputElement ? el : null;
          before = field?.value ?? "";
        }
        buf += e.key;
        last = now;
      } else if (e.key === "Enter") {
        if (buf.length >= MIN && now - last <= GAP_MS * 2) {
          e.preventDefault();
          e.stopPropagation();
          if (field) {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(field, before);
            field.dispatchEvent(new Event("input", { bubbles: true }));
          }
          cb.current(fixLayout(buf));
        }
        buf = "";
      }
    };
    window.addEventListener("keydown", onKey, true);
    return () => window.removeEventListener("keydown", onKey, true);
  }, []);
}
