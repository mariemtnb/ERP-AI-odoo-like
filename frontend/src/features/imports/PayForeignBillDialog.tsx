import { today } from "@/lib/dates";
import { useState, type FormEvent } from "react";
import { useMutation } from "@tanstack/react-query";
import type { VendorBill } from "@/api/vendorBills";
import { recordPayment } from "@/api/withholding";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { BankSelect } from "@/features/withholding/PaymentWithWithholdingDialog";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

/** Pay an import invoice: foreign amount at the bank's rate, exchange difference shown before paying. */
export function PayForeignBillDialog({ bill, onClose, onPaid }: { bill: VendorBill; onClose: () => void; onPaid: () => void }) {
  const { t } = useI18n();
  const [form, setForm] = useState({
    foreign: String(bill.foreign_remaining ?? bill.foreign_total), rate: String(bill.exchange_rate),
    method: "bank_transfer", bank_account_id: "", payment_date: today(), reference: "",
  });
  const [error, setError] = useState("");
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const foreign = Number(form.foreign) || 0;
  const paid = foreign * (Number(form.rate) || 0);
  const diff = paid - foreign * bill.exchange_rate;
  const bank = form.method === "bank_transfer";

  const pay = useMutation({
    mutationFn: () => recordPayment({
      direction: "outbound", method: form.method, bank_account_id: bank ? Number(form.bank_account_id) || null : null,
      payment_date: form.payment_date, reference: form.reference, supplier_id: bill.supplier,
      reference_type: "vendor_bill", reference_id: bill.id, foreign_amount: foreign, exchange_rate: Number(form.rate),
    }),
    onSuccess: () => { onPaid(); onClose(); },
    onError: (e: any) => setError(e?.response?.data?.detail ?? e?.response?.data?.message ?? t("common.requestFailed")),
  });

  return (
    <Dialog open onClose={onClose} title={`${t("wh.payBill")} ${bill.number}`} className="max-w-lg">
      <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); pay.mutate(); }}>
        <p className="text-sm text-text-2">
          {bill.supplier_name} · {t("imp.remaining")} {bill.foreign_remaining} {bill.currency_code} · {t("imp.bookedRate")} {bill.exchange_rate}
        </p>
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5"><Label htmlFor="pf-amount">{t("imp.amountIn")} {bill.currency_code}</Label>
            <Input id="pf-amount" type="number" step="0.001" min="0" required value={form.foreign} onChange={set("foreign")} /></div>
          <div className="space-y-1.5"><Label htmlFor="pf-rate">{t("imp.bankRate")}</Label>
            <Input id="pf-rate" type="number" step="any" min="0" required value={form.rate} onChange={set("rate")} /></div>
          <div className="space-y-1.5"><Label htmlFor="pf-method">{t("wh.method")}</Label>
            <Select id="pf-method" value={form.method} onChange={set("method")}>
              <option value="bank_transfer">{t("wh.method.transfer")}</option><option value="cash">{t("wh.method.cash")}</option>
            </Select></div>
          <div className="space-y-1.5"><Label htmlFor="pf-date">{t("wh.date")}</Label>
            <Input id="pf-date" type="date" required value={form.payment_date} onChange={set("payment_date")} /></div>
          {bank && <BankSelect value={form.bank_account_id} onChange={(v) => setForm((f) => ({ ...f, bank_account_id: v }))} />}
          <div className="space-y-1.5"><Label htmlFor="pf-ref">{t("wh.reference")}</Label>
            <Input id="pf-ref" value={form.reference} onChange={set("reference")} /></div>
        </div>
        <div className="rounded-lg border bg-surface-card p-3 text-sm" style={{ borderColor: "var(--border)" }}>
          <div className="flex justify-between font-semibold"><span>{t("imp.paidInTnd")}</span><span>{formatTnd(paid)}</span></div>
          <div className="flex justify-between text-text-2"><span>{t(diff >= 0 ? "imp.exchangeLoss" : "imp.exchangeGain")}</span><span>{formatTnd(Math.abs(diff))}</span></div>
        </div>
        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" className="w-full" disabled={pay.isPending || foreign <= 0 || (bank && !form.bank_account_id)}>
          {pay.isPending ? t("common.saving") : t("wh.payBill")}
        </Button>
      </form>
    </Dialog>
  );
}
