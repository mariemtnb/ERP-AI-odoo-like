import { useState } from "react";
import { useMutation } from "@tanstack/react-query";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { downloadQuote, shareSale } from "@/api/documents";
import { dateTimeLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import type { BusinessDoc } from "@/types";

export const QUOTE_TONE: Record<string, string> = { sent: "sky", accepted: "green", refused: "red", expired: "amber" };

/** Send a quote to the customer to sign online, and follow their answer. */
export function QuotePanel({ sale, onChange }: { sale: BusinessDoc; onChange: (doc: BusinessDoc) => void }) {
  const { t, lang } = useI18n();
  const [until, setUntil] = useState(sale.quote_valid_until ?? "");
  const [link, setLink] = useState("");
  const [error, setError] = useState("");
  const [copied, setCopied] = useState(false);
  const fail = (e: any) => setError(e?.response?.data?.detail ?? e?.response?.data?.errors?.valid_until?.[0] ?? t("docs.actionFailed"));

  const share = useMutation({
    mutationFn: (reopen: boolean) => shareSale(sale.id, { ...(until && until !== sale.quote_valid_until ? { valid_until: until } : {}), reopen }),
    onSuccess: (r) => { setError(""); setLink(r.portal_url); setUntil(r.sale.quote_valid_until ?? ""); onChange(r.sale); },
    onError: fail,
  });
  const pdf = useMutation({ mutationFn: () => downloadQuote(sale.id, sale.number), onError: fail });
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch { /* the link stays selectable */ }
  };

  const r = sale.quote_response;
  const draft = sale.status === "draft";
  return (
    <div className="space-y-3 rounded-lg border border-[color:var(--border)] p-3 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="font-medium">{t("qt.title")}</span>
        {sale.quote_state && <Badge tone={QUOTE_TONE[sale.quote_state]} className="normal-case">{t(`qt.state.${sale.quote_state}`)}</Badge>}
      </div>
      {r && (
        <p className="text-text-2">
          {[r.name, r.role, dateTimeLabel(r.at, lang)].filter(Boolean).join(" — ")}
          {r.reason && <span className="block">{t("qt.reason")} {r.reason}</span>}
        </p>
      )}
      {draft && r?.decision === "accepted" && <p className="text-text-2">{t("qt.toConfirm")}</p>}
      <div className="flex flex-wrap items-end gap-2">
        {draft && !r && (
          <div className="space-y-1">
            <Label htmlFor="qt-until">{t("qt.until")}</Label>
            <Input id="qt-until" type="date" value={until} onChange={(e) => setUntil(e.target.value)} />
          </div>
        )}
        {draft && !r && <Button size="sm" disabled={share.isPending} onClick={() => share.mutate(false)}>{t("qt.getLink")}</Button>}
        {draft && r?.decision === "refused" && <Button size="sm" disabled={share.isPending} onClick={() => share.mutate(true)}>{t("qt.reopen")}</Button>}
        <Button size="sm" variant="outline" disabled={pdf.isPending} onClick={() => pdf.mutate()}>{t(r?.decision === "accepted" ? "qt.signedPdf" : "qt.pdf")}</Button>
      </div>
      {link && (
        <div className="flex items-center gap-2">
          <input readOnly value={link} aria-label={t("qt.link")} onFocus={(e) => e.target.select()} className="min-w-0 flex-1 rounded border border-border bg-surface px-2 py-1 text-xs text-text-2" />
          <Button size="sm" variant="outline" onClick={copy}>{t(copied ? "qt.copied" : "common.copy")}</Button>
        </div>
      )}
      {error && <p role="alert" className="text-danger">{error}</p>}
    </div>
  );
}
