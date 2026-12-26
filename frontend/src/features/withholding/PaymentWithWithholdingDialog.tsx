import { today } from "@/lib/dates";
import { useMemo, useState, type FormEvent } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { FileDown } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { listBankAccounts } from "@/api/tunisia";
import { partnersApi } from "@/api/partners";
import {
  downloadCertificate, listWithholdingRates, previewWithholding, recordPayment,
} from "@/api/withholding";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import type { Payment } from "@/types";

/**
 * Pay a supplier (outbound): pick the retenue type, the form shows what is
 * withheld and what is actually paid, and offers the certificat afterwards.
 */
export function PayBillDialog({
  bill, onClose, onPaid,
}: {
  bill: { id: number; number: string; supplier: number; supplier_name: string | null; total_amount: string; to_pay?: number };
  onClose: () => void;
  onPaid: () => void;
}) {
  const { t } = useI18n();
  const total = Number(bill.total_amount);
  const rates = useQuery({ queryKey: ["withholding-rates"], queryFn: listWithholdingRates });
  const suppliers = useQuery({ queryKey: ["suppliers", "active"], queryFn: () => partnersApi("suppliers").list({ is_active: true, page_size: 200 }) });
  const supplier = suppliers.data?.results.find((s) => s.id === bill.supplier);

  const [code, setCode] = useState<string | null>(null); // null = not touched → supplier default
  const effectiveCode = code ?? supplier?.withholding_code ?? "";
  const [gross, setGross] = useState(String(bill.to_pay ?? total));
  const [form, setForm] = useState({ method: "bank_transfer", bank_account_id: "", payment_date: today(), reference: "" });
  const [error, setError] = useState("");
  const [done, setDone] = useState<Payment | null>(null);

  const rate = (rates.data ?? []).find((r) => r.code === effectiveCode);
  const preview = useMemo(() => previewWithholding(rate, Number(gross), total), [rate, gross, total]);

  const pay = useMutation({
    mutationFn: () => recordPayment({
      direction: "outbound",
      method: form.method,
      bank_account_id: form.method === "bank_transfer" ? Number(form.bank_account_id) || null : null,
      payment_date: form.payment_date,
      reference: form.reference,
      supplier_id: bill.supplier,
      reference_type: "vendor_bill",
      reference_id: bill.id,
      gross_amount: Number(gross),
      withholding_code: effectiveCode || null,
    }),
    onSuccess: (p) => { setDone(p); onPaid(); },
    onError: (e: any) => setError(e?.response?.data?.detail ?? Object.values(e?.response?.data?.errors ?? {}).flat().join(" ") ?? t("common.requestFailed")),
  });

  return (
    <Dialog open onClose={onClose} title={`${t("wh.payBill")} ${bill.number}`} className="max-w-lg">
      {done ? (
        <div className="space-y-4 text-sm">
          <p className="text-text-2">{t("wh.paid")} — {done.number}</p>
          <Summary gross={Number(done.gross_amount)} withholding={Number(done.withholding_amount)} net={Number(done.amount)} />
          {Number(done.withholding_amount) > 0 && (
            <Button className="w-full" onClick={() => downloadCertificate(done.id, done.certificate_number)}>
              <FileDown className="h-4 w-4" /> {t("wh.certificate")} {done.certificate_number}
            </Button>
          )}
          <Button variant="outline" className="w-full" onClick={onClose}>{t("common.close")}</Button>
        </div>
      ) : (
        <form onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); pay.mutate(); }} className="space-y-4">
          <p className="text-sm text-text-2">{bill.supplier_name} · {t("wh.billTotal")} {formatTnd(total)}</p>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5">
              <Label htmlFor="pb-gross">{t("wh.grossToSettle")}</Label>
              <Input id="pb-gross" type="number" step="0.001" min="0" value={gross} onChange={(e) => setGross(e.target.value)} required />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="pb-code">{t("wh.type")}</Label>
              <Select id="pb-code" value={effectiveCode} onChange={(e) => setCode(e.target.value)}>
                <option value="">{t("wh.none")}</option>
                {(rates.data ?? []).filter((r) => r.is_active).map((r) => (
                  <option key={r.code} value={r.code}>{r.label} — {Number(r.rate)} %</option>
                ))}
              </Select>
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="pb-method">{t("wh.method")}</Label>
              <Select id="pb-method" value={form.method} onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}>
                <option value="bank_transfer">{t("wh.method.transfer")}</option>
                <option value="cash">{t("wh.method.cash")}</option>
              </Select>
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="pb-date">{t("wh.date")}</Label>
              <Input id="pb-date" type="date" value={form.payment_date} onChange={(e) => setForm((f) => ({ ...f, payment_date: e.target.value }))} required />
            </div>
            {form.method === "bank_transfer" && <BankSelect value={form.bank_account_id} onChange={(v) => setForm((f) => ({ ...f, bank_account_id: v }))} />}
            <div className="space-y-1.5">
              <Label htmlFor="pb-ref">{t("wh.reference")}</Label>
              <Input id="pb-ref" value={form.reference} onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))} />
            </div>
          </div>
          {rate && !preview.applies && (
            <p className="text-xs text-text-3">{t("wh.belowThreshold")} ({formatTnd(Number(rate.threshold))})</p>
          )}
          <Summary gross={Number(gross) || 0} withholding={preview.withholding} net={preview.net} />
          {supplier && !supplier.tax_id && preview.withholding > 0 && (
            <p className="text-xs text-amber-500">{t("wh.noTaxId")}</p>
          )}
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={pay.isPending || !(Number(gross) > 0) || (form.method === "bank_transfer" && !form.bank_account_id)}>
            {pay.isPending ? t("common.saving") : `${t("wh.payNet")} ${formatTnd(preview.net)}`}
          </Button>
        </form>
      )}
    </Dialog>
  );
}

/** Record money from a customer who kept a retenue (they hand over a certificate). */
export function CustomerWithholdingDialog({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const { t } = useI18n();
  const customers = useQuery({ queryKey: ["customers", "active"], queryFn: () => partnersApi("customers").list({ is_active: true, page_size: 200 }) });
  const [form, setForm] = useState({
    customer_id: "", method: "bank_transfer", bank_account_id: "", amount: "", withholding_amount: "", vat_withholding_amount: "",
    certificate_number: "", payment_date: today(),
    payer_name: "", payer_identity: "", identity_override: false,
  });
  const [error, setError] = useState("");
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));

  const save = useMutation({
    mutationFn: () => recordPayment({
      direction: "inbound",
      method: form.method,
      bank_account_id: form.method === "bank_transfer" ? Number(form.bank_account_id) || null : null,
      customer_id: Number(form.customer_id),
      amount: Number(form.amount),
      withholding_amount: Number(form.withholding_amount),
      vat_withholding_amount: Number(form.vat_withholding_amount) || 0,
      payer_name: form.payer_name,
      payer_identity: form.payer_identity,
      identity_override: form.identity_override,
      certificate_number: form.certificate_number,
      payment_date: form.payment_date,
    }),
    onSuccess: onSaved,
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("common.requestFailed")),
  });

  const gross = (Number(form.amount) || 0) + (Number(form.withholding_amount) || 0) + (Number(form.vat_withholding_amount) || 0);

  return (
    <Dialog open onClose={onClose} title={t("wh.recordSuffered")} className="max-w-lg">
      <form onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }} className="space-y-4">
        <div className="grid grid-cols-2 gap-4">
          <div className="col-span-2 space-y-1.5">
            <Label htmlFor="cw-customer">{t("wh.customer")}</Label>
            <Select id="cw-customer" value={form.customer_id} onChange={set("customer_id")} required>
              <option value="">…</option>
              {(customers.data?.results ?? []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-amount">{t("wh.received")}</Label>
            <Input id="cw-amount" type="number" step="0.001" min="0" value={form.amount} onChange={set("amount")} required />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-wh">{t("wh.withheldByCustomer")}</Label>
            <Input id="cw-wh" type="number" step="0.001" min="0" value={form.withholding_amount} onChange={set("withholding_amount")} required />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-vatwh">{t("tva.withheldVat")}</Label>
            <Input id="cw-vatwh" type="number" step="0.001" min="0" value={form.vat_withholding_amount} onChange={set("vat_withholding_amount")} placeholder="0" />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-cert">{t("wh.customerCertificate")}</Label>
            <Input id="cw-cert" value={form.certificate_number} onChange={set("certificate_number")} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-date">{t("wh.date")}</Label>
            <Input id="cw-date" type="date" value={form.payment_date} onChange={set("payment_date")} required />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="cw-method">{t("wh.method")}</Label>
            <Select id="cw-method" value={form.method} onChange={set("method")}>
              <option value="bank_transfer">{t("wh.method.transfer")}</option>
              <option value="cash">{t("wh.method.cash")}</option>
            </Select>
          </div>
          {form.method === "bank_transfer" && <BankSelect value={form.bank_account_id} onChange={(v) => setForm((f) => ({ ...f, bank_account_id: v }))} />}
          {form.method === "cash" && (
            <>
              <div className="space-y-1.5">
                <Label htmlFor="cw-payer">{t("cash.payerName")}</Label>
                <Input id="cw-payer" value={form.payer_name} onChange={set("payer_name")} />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="cw-payerid">{t("cash.payerIdentity")}</Label>
                <Input id="cw-payerid" value={form.payer_identity} onChange={set("payer_identity")} />
              </div>
              <label className="col-span-2 flex items-center gap-2 text-xs text-text-2">
                <input type="checkbox" checked={form.identity_override} onChange={(e) => setForm((f) => ({ ...f, identity_override: e.target.checked }))} />
                {t("cash.override")}
              </label>
            </>
          )}
        </div>
        <Summary gross={gross} withholding={Number(form.withholding_amount) || 0} net={Number(form.amount) || 0} />
        {error && <p className="text-sm text-danger">{error}</p>}
        <Button type="submit" className="w-full" disabled={save.isPending || !form.customer_id || (form.method === "bank_transfer" && !form.bank_account_id)}>
          {save.isPending ? t("common.saving") : t("common.save")}
        </Button>
      </form>
    </Dialog>
  );
}

export function BankSelect({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const { t } = useI18n();
  const accounts = useQuery({ queryKey: ["bank-accounts"], queryFn: () => listBankAccounts() });
  return (
    <div className="space-y-1.5">
      <Label htmlFor="wh-bank">{t("wh.bankAccount")}</Label>
      <Select id="wh-bank" value={value} onChange={(e) => onChange(e.target.value)} required>
        <option value="">…</option>
        {(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.label}{a.bank_name ? ` — ${a.bank_name}` : ""}</option>)}
      </Select>
    </div>
  );
}

function Summary({ gross, withholding, net }: { gross: number; withholding: number; net: number }) {
  const { t } = useI18n();
  return (
    <div className="rounded-lg border border-border bg-surface-card p-3 text-sm">
      <div className="flex justify-between"><span className="text-text-2">{t("wh.gross")}</span><span>{formatTnd(gross)}</span></div>
      <div className="flex justify-between"><span className="text-text-2">{t("wh.withholding")}</span><span>− {formatTnd(withholding)}</span></div>
      <div className="mt-1 flex justify-between border-t border-border pt-1 font-semibold"><span>{t("wh.net")}</span><span>{formatTnd(net)}</span></div>
    </div>
  );
}
