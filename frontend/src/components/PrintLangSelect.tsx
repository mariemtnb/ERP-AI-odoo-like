import { Printer } from "lucide-react";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import { PRINT_LANGS, setPrintLang, usePrintLang, type PrintLang } from "@/lib/printLang";
import { cn } from "@/lib/utils";

/** Print in French, in Arabic, or in both. One choice for the whole app, remembered on this computer. */
export function PrintLangSelect({ className }: { className?: string }) {
  const { t } = useI18n();
  const value = usePrintLang();
  return (
    <span className={cn("inline-flex items-center gap-1.5", className)} title={t("pl.label")}>
      <Printer className="h-4 w-4 shrink-0 text-text-3" aria-hidden />
      <Select aria-label={t("pl.label")} className="h-9 w-auto" value={value} onChange={(e) => setPrintLang(e.target.value as PrintLang)}>
        {PRINT_LANGS.map((l) => <option key={l} value={l}>{t(`pl.${l}`)}</option>)}
      </Select>
    </span>
  );
}
