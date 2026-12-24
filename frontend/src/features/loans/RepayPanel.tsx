import { useEffect, useState } from "react";
import { useMutation } from "@tanstack/react-query";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { quoteRepayment, repayLoan, type Loan, type RepaymentQuote } from "@/api/loans";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { Schedule } from "./LoansPage";

const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

/** Early repayment of a loan, in full or in part, or buy-out of a leasing contract. */
export function RepayPanel({ loan, onClose, onDone }: { loan: Loan; onClose: () => void; onDone: () => void }) {
  const { t } = useI18n();
  const today = new Date().toLocaleDateString("en-CA", { timeZone: "Africa/Tunis" });
  const canSplit = loan.kind === "loan" && !(loan.residual_value > 0);
  const [f, setF] = useState({ date: today, part: "full", amount: "", mode: "term", interest: "", penalty: "", vat: "" });
  const [quote, setQuote] = useState<RepaymentQuote | null>(null);
  const [error, setError] = useState("");
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const num = (v: string) => (v === "" ? null : Number(v)); // empty: the server's proposal
  const body = { date: f.date, amount: f.part === "full" ? null : num(f.amount), mode: f.mode, interest: num(f.interest), penalty: num(f.penalty), vat: num(f.vat) };
  const key = JSON.stringify(body);
  const ready = !!f.date && (f.part === "full" || Number(f.amount) > 0);

  useEffect(() => {
    setQuote(null);
    setError("");
    if (!ready) return;
    let stale = false;
    const h = setTimeout(() => {
      quoteRepayment(loan.id, JSON.parse(key)).then((q) => !stale && setQuote(q)).catch((e) => !stale && setError(errText(e, t("common.requestFailed"))));
    }, 300);
    return () => { stale = true; clearTimeout(h); };
  }, [key, ready, loan.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const save = useMutation({
    mutationFn: () => repayLoan(loan.id, body),
    onSuccess: onDone,
    onError: (e) => setError(errText(e, t("common.requestFailed"))),
  });
  const figures: [string, string][] = quote ? [
    [t("ln.repay.total"), formatTnd(quote.total)], [t("ln.repay.left"), formatTnd(quote.balance)],
    [t("ln.repay.saved"), formatTnd(quote.saved)], ...(quote.full ? [] : [[t("ln.repay.count"), String(quote.remaining_count)] as [string, string]]),
  ] : [];

  return (
    <section className="space-y-3 rounded-lg border border-[color:var(--border)] p-4">
      <h3 className="font-semibold">{loan.kind === "leasing" ? t("ln.buyout") : t("ln.early")}</h3>
      <div className="grid gap-3 sm:grid-cols-4">
        <div className="space-y-1"><Label htmlFor="rp-date">{t("ln.repay.date")}</Label><Input id="rp-date" type="date" max={today} value={f.date} onChange={set("date")} /></div>
        {canSplit && (
          <div className="space-y-1"><Label htmlFor="rp-part">{t("ln.repay.what")}</Label>
            <Select id="rp-part" value={f.part} onChange={set("part")}><option value="full">{t("ln.repay.full")}</option><option value="part">{t("ln.repay.part")}</option></Select></div>
        )}
        {f.part === "part" && <>
          <div className="space-y-1"><Label htmlFor="rp-amount">{t("ln.repay.amount")}</Label><Input id="rp-amount" type="number" min="0" step="0.001" value={f.amount} onChange={set("amount")} /></div>
          <div className="space-y-1 sm:col-span-2"><Label htmlFor="rp-mode">{t("ln.repay.then")}</Label>
            <Select id="rp-mode" value={f.mode} onChange={set("mode")}><option value="term">{t("ln.repay.term")}</option><option value="instalment">{t("ln.repay.instalment")}</option></Select></div>
        </>}
        {(["interest", "penalty", "vat"] as const).map((k) => (
          <div key={k} className="space-y-1"><Label htmlFor={`rp-${k}`}>{t(`ln.repay.${k}`)}</Label>
            <Input id={`rp-${k}`} type="number" min="0" step="0.001" value={f[k]} onChange={set(k)} placeholder={quote ? quote[k].toFixed(3) : "0.000"} /></div>
        ))}
      </div>
      <p className="text-xs text-text-3">{t("ln.repay.hint")}</p>
      {quote && (
        <dl className="flex flex-wrap gap-x-8 gap-y-2">
          {figures.map(([label, value]) => <div key={label}><dt className="text-xs text-text-3">{label}</dt><dd className="font-semibold">{value}</dd></div>)}
        </dl>
      )}
      {quote && !quote.full && <div className="space-y-1"><div className="text-text-2">{t("ln.repay.new")}</div><Schedule rows={quote.schedule} /></div>}
      {error && <p className="text-danger">{error}</p>}
      <div className="flex flex-wrap items-center gap-3">
        <Button disabled={!quote || save.isPending} loading={save.isPending} onClick={() => save.mutate()}>{t("ln.repay.confirm")}</Button>
        <Button variant="ghost" onClick={onClose}>{t("common.cancel")}</Button>
        <span className="text-xs text-text-3">{t("ln.repay.final")}</span>
      </div>
    </section>
  );
}
