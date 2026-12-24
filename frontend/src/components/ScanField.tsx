import { useRef, useState, type ReactNode } from "react";
import { ScanLine } from "lucide-react";
import { lookupProduct } from "@/api/catalog";
import { Input } from "@/components/ui/input";
import { useI18n } from "@/lib/i18n";
import { fixLayout, useScanner } from "@/lib/scanner";
import type { Product } from "@/types";

type Result = { ok: boolean; text: string };

/** Scan (or type) product codes one after the other; the page says what each scan does. */
export function ScanField({ onProduct, hint, disabled, children }: {
  onProduct: (p: Product) => Result; hint?: string; disabled?: boolean; children?: ReactNode;
}) {
  const { t } = useI18n();
  const [code, setCode] = useState("");
  const [result, setResult] = useState<Result | null>(null);
  const latest = useRef(onProduct);
  latest.current = onProduct;
  const queue = useRef<Promise<void>>(Promise.resolve());

  const scan = (raw: string) => {
    const c = raw.trim();
    if (!c || disabled) return;
    // One at a time, in the order scanned; the pause lets the page show the previous one first.
    queue.current = queue.current.then(async () => {
      try {
        const p = await lookupProduct(c);
        setResult(p ? latest.current(p) : { ok: false, text: `${t("bc.unknown")} ${c}` });
      } catch {
        setResult({ ok: false, text: t("bc.failed") });
      }
      await new Promise((r) => setTimeout(r, 0));
    });
  };
  useScanner(scan);

  return (
    <div className="space-y-1">
      <div className="flex flex-wrap items-center gap-2">
        <ScanLine className="h-4 w-4 text-text-3" />
        <Input autoFocus data-scan className="w-72 max-w-full" value={code} disabled={disabled} placeholder={t("bc.scan")} aria-label={t("bc.scan")}
          onChange={(e) => setCode(e.target.value)}
          onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); scan(fixLayout(e.currentTarget.value)); setCode(""); } }} />
        {children}
        {result && <span role="status" className={`text-sm font-medium ${result.ok ? "text-positive" : "text-danger"}`}>{result.text}</span>}
      </div>
      {hint && <p className="text-xs text-text-3">{hint}</p>}
    </div>
  );
}
