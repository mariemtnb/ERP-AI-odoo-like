import { useEffect, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BookOpen, Save } from "lucide-react";
import {
  applyChartTemplate, getCompanyProfile, listAccountMappings, listJournals,
  updateAccountMappings, updateCompanyProfile,
} from "@/api/tunisia";
import { listAccounts } from "@/api/accounting";
import { listCategories } from "@/api/catalog";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { Tooltip } from "@/components/ui/tooltip";
import { FISCAL_REGIME, label } from "@/lib/tnLabels";
import type { CompanyProfile } from "@/types";
import { useI18n } from "@/lib/i18n";
import { createWithholdingRate, listWithholdingRates, updateWithholdingRate, type WithholdingRate } from "@/api/withholding";
import { listObligations, updateObligation, type Obligation } from "@/api/fiscalCalendar";

export default function LocalizationPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState("profile");

  return (
    <div className="space-y-6">
      <p className="text-sm text-text-3">
        {t("loc.sub")}
      </p>

      <Segmented
        id="localization-tab"
        value={tab}
        onChange={setTab}
        options={[
          { value: "profile", label: t("loc.tab.profile") },
          { value: "mappings", label: t("loc.tab.mappings") },
          { value: "journals", label: t("loc.tab.journals") },
          { value: "withholding", label: t("loc.tab.withholding") },
          { value: "deadlines", label: t("loc.tab.deadlines") },
        ]}
      />

      {tab === "profile" && <ProfileTab />}
      {tab === "mappings" && <MappingsTab />}
      {tab === "journals" && <JournalsTab />}
      {tab === "withholding" && <WithholdingRatesTab />}
      {tab === "deadlines" && <DeadlinesTab />}
    </div>
  );
}

function ProfileTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [form, setForm] = useState<Partial<CompanyProfile>>({});
  const [saved, setSaved] = useState(false);
  const [error, setError] = useState("");

  const { data: profile, isLoading } = useQuery({
    queryKey: ["company-profile"],
    queryFn: getCompanyProfile,
  });
  const { data: categories } = useQuery({ queryKey: ["categories-all"], queryFn: listCategories });

  useEffect(() => {
    if (profile) setForm(profile);
  }, [profile]);

  const mutation = useMutation({
    mutationFn: () => updateCompanyProfile(form),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["company-profile"] });
      setSaved(true);
      setError("");
      setTimeout(() => setSaved(false), 2500);
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("adm.couldNotSave")),
  });

  const set = (k: keyof CompanyProfile) => (e: { target: { value: string } }) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));

  const check = (k: keyof CompanyProfile) => (e: { target: { checked: boolean } }) =>
    setForm((f) => ({ ...f, [k]: e.target.checked }));

  if (isLoading) return <TableSkeleton rows={6} />;

  function submit(e: FormEvent) {
    e.preventDefault();
    mutation.mutate();
  }

  return (
    <form onSubmit={submit} className="space-y-6">
      <section className="erp-card space-y-4 p-5">
        <h3 className="text-sm font-semibold">{t("loc.identity")}</h3>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="legal_name" label={t("loc.legalName")} value={form.legal_name} onChange={set("legal_name")} />
          <Field id="trade_name" label={t("loc.tradeName")} value={form.trade_name} onChange={set("trade_name")} />
          <Field id="address" label={t("field.address")} value={form.address} onChange={set("address")} />
          <Field id="city" label={t("adm.city")} value={form.city} onChange={set("city")} />
          <Field id="postal_code" label={t("loc.postalCode")} value={form.postal_code} onChange={set("postal_code")} />
          <Field id="phone" label={t("field.phone")} value={form.phone} onChange={set("phone")} />
          <Field id="email" label={t("field.email")} value={form.email} onChange={set("email")} />
        </div>
      </section>

      <section className="erp-card space-y-4 p-5">
        <div className="flex items-center justify-between">
          <h3 className="text-sm font-semibold">{t("loc.taxIds")}</h3>
          {profile?.full_tax_id && (
            <Badge tone="sky">{profile.full_tax_id}</Badge>
          )}
        </div>
        <div className="grid gap-4 sm:grid-cols-4">
          <Field
            id="tax_id"
            label={t("loc.matricule")}
            value={form.tax_id}
            onChange={set("tax_id")}
            hint={t("loc.mainTaxId")}
          />
          <Field id="vat_code" label={t("loc.vatCode")} value={form.vat_code} onChange={set("vat_code")} />
          <Field id="category_code" label={t("loc.category")} value={form.category_code} onChange={set("category_code")} />
          <Field
            id="establishment_code"
            label={t("loc.establishment")}
            value={form.establishment_code}
            onChange={set("establishment_code")}
          />
          <Field id="trade_register" label={t("loc.tradeRegister")} value={form.trade_register} onChange={set("trade_register")} />
          <Field id="customs_code" label={t("loc.customsCode")} value={form.customs_code} onChange={set("customs_code")} />
        </div>
        {(profile?.warnings ?? []).length > 0 && (
          <p className="text-sm text-warning">
            ⚠ {profile!.warnings!.join(" ")}
          </p>
        )}
      </section>

      <section className="erp-card space-y-4 p-5">
        <h3 className="text-sm font-semibold">{t("loc.fiscalSettings")}</h3>
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="space-y-1.5">
            <Label htmlFor="fiscal_regime">{t("loc.regime")}</Label>
            <Select id="fiscal_regime" value={form.fiscal_regime ?? "reel"} onChange={set("fiscal_regime")}>
              {Object.entries(FISCAL_REGIME).map(([key]) => (
                <option key={key} value={key}>{label(FISCAL_REGIME, key)}</option>
              ))}
            </Select>
          </div>
          <Field id="default_vat_rate" label={t("loc.defaultVat")} type="number" value={form.default_vat_rate} onChange={set("default_vat_rate")} />
          <Field
            id="stamp_duty_amount"
            label={t("loc.stampDuty")}
            type="number"
            value={form.stamp_duty_amount}
            onChange={set("stamp_duty_amount")}
          />
          <Field id="currency" label={t("bnk.currency")} value={form.currency} onChange={set("currency")} />
          <Field
            id="currency_decimals"
            label={t("loc.decimals")}
            type="number"
            value={form.currency_decimals}
            onChange={set("currency_decimals")}
            hint={t("loc.tndDecimals")}
          />
          <Field
            id="default_payment_terms_days"
            label={t("loc.paymentTerms")}
            type="number"
            value={form.default_payment_terms_days}
            onChange={set("default_payment_terms_days")}
          />
          <Field
            id="late_payment_grace_days"
            label={t("loc.grace")}
            type="number"
            value={form.late_payment_grace_days}
            onChange={set("late_payment_grace_days")}
            hint={t("loc.graceHint")}
          />
          <Field id="quote_validity_days" label={t("loc.quoteDays")} type="number" value={form.quote_validity_days} onChange={set("quote_validity_days")} />
          <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1" checked={!!form.quote_auto_confirm} onChange={check("quote_auto_confirm")} />
            <span>{t("loc.quoteAuto")}<span className="block text-xs text-text-3">{t("loc.quoteAutoHint")}</span></span>
          </label>
          <Field id="activity" label={t("loc.activity")} value={form.activity} onChange={set("activity")} />
          <Field id="vat_withholding_rate" label={t("tva.whRate")} type="number" value={form.vat_withholding_rate} onChange={set("vat_withholding_rate")} hint={t("tva.whRateHint")} />
          <Field id="vat_withholding_threshold" label={t("tva.whThreshold")} type="number" value={form.vat_withholding_threshold} onChange={set("vat_withholding_threshold")} />
          <Field id="cash_limit" label={t("cash.limit")} type="number" value={form.cash_limit} onChange={set("cash_limit")} hint={t("cash.limitHint")} />
          <Field id="cash_fine_rate" label={t("cash.fineRate")} type="number" value={form.cash_fine_rate} onChange={set("cash_fine_rate")} />
          <Field id="cash_fine_minimum" label={t("cash.fineMinimum")} type="number" value={form.cash_fine_minimum} onChange={set("cash_fine_minimum")} />
          <Field id="cash_identity_penalty_rate" label={t("cash.penaltyRate")} type="number" value={form.cash_identity_penalty_rate} onChange={set("cash_identity_penalty_rate")} />
          <div className="space-y-1.5">
            <Label htmlFor="liasse_amount_unit">{t("ye.unit")}</Label>
            <Select id="liasse_amount_unit" value={form.liasse_amount_unit ?? "millimes"} onChange={set("liasse_amount_unit")}>
              <option value="millimes">{t("ye.unit.millimes")}</option>
              <option value="dinars">{t("ye.unit.dinars")}</option>
            </Select>
            <p className="text-xs text-text-3">{t("ye.unitHint")}</p>
          </div>
          <Field id="tfp_rate" label={t("loc.tfpRate")} type="number" value={form.tfp_rate} onChange={set("tfp_rate")} hint={t("loc.tfpHint")} />
          <Field id="foprolos_rate" label={t("loc.foprolosRate")} type="number" value={form.foprolos_rate} onChange={set("foprolos_rate")} />
          <Field id="tcl_rate" label={t("loc.tclRate")} type="number" value={form.tcl_rate} onChange={set("tcl_rate")} />
          <Field id="fodec_rate" label={t("loc.fodecRate")} type="number" value={form.fodec_rate} onChange={set("fodec_rate")} hint={t("loc.fodecHint")} />
          <Field id="declaration_due_day" label={t("loc.dueDay")} type="number" value={form.declaration_due_day} onChange={set("declaration_due_day")} hint={t("loc.dueDayHint")} />
          <Field id="recette_name" label={t("decl.recette")} value={form.recette_name} onChange={set("recette_name")} />
          <Field id="recette_code" label={t("decl.recetteCode")} value={form.recette_code} onChange={set("recette_code")} />
          <Field id="late_interest_rate" label={t("loc.lateInterest")} type="number" value={form.late_interest_rate} onChange={set("late_interest_rate")} hint={t("loc.lateInterestHint")} />
          <div className="space-y-1.5">
            <Label htmlFor="dunning_1">{t("loc.dunningDays")}</Label>
            <div className="flex gap-2">
              {[0, 1, 2].map((i) => (
                <Input key={i} id={`dunning_${i + 1}`} type="number" min="0" aria-label={`${t("cc.level")} ${i + 1}`}
                  value={(form.dunning_days ?? [7, 30, 60])[i] ?? ""}
                  onChange={(e) => setForm((f) => { const d = [...(f.dunning_days ?? [7, 30, 60])]; d[i] = Number(e.target.value); return { ...f, dunning_days: d }; })} />
              ))}
            </div>
          </div>
          <Field id="dunning_repeat_days" label={t("loc.dunningRepeat")} type="number" value={form.dunning_repeat_days} onChange={set("dunning_repeat_days")} />
          <Field id="sms_gateway_url" label={t("loc.smsGateway")} value={form.sms_gateway_url} onChange={set("sms_gateway_url")} hint={t("loc.smsGatewayHint")} />
          <Field id="cheque_cnp_working_days" label={t("loc.chequeCnpDays")} type="number" value={form.cheque_cnp_working_days} onChange={set("cheque_cnp_working_days")} />
          <Field id="cheque_regularisation_months" label={t("loc.chequeRegMonths")} type="number" value={form.cheque_regularisation_months} onChange={set("cheque_regularisation_months")} />
          <Field id="cnss_employer_number" label={t("loc.cnssEmployer")} value={form.cnss_employer_number} onChange={set("cnss_employer_number")} hint={t("loc.cnssEmployerHint")} />
          <Field id="cnss_operating_code" label={t("loc.cnssCode")} value={form.cnss_operating_code} onChange={set("cnss_operating_code")} hint={t("loc.cnssCodeHint")} />
          <Field id="corporate_tax_rate" label={t("loc.isRate")} type="number" value={form.corporate_tax_rate} onChange={set("corporate_tax_rate")} hint={t("loc.isRateHint")} />
          <Field id="minimum_tax_rate" label={t("loc.minTaxRate")} type="number" value={form.minimum_tax_rate} onChange={set("minimum_tax_rate")} />
          <Field id="minimum_tax_floor" label={t("loc.minTaxFloor")} type="number" value={form.minimum_tax_floor} onChange={set("minimum_tax_floor")} />
          <Field id="css_company_rate" label={t("loc.cssRate")} type="number" value={form.css_company_rate} onChange={set("css_company_rate")} />
          <Field id="css_company_minimum" label={t("loc.cssMin")} type="number" value={form.css_company_minimum} onChange={set("css_company_minimum")} />
          <Field id="provisional_installment_rate" label={t("loc.acompteRate")} type="number" value={form.provisional_installment_rate} onChange={set("provisional_installment_rate")} />
          <Field id="late_penalty_monthly_rate" label={t("loc.penaltyMonthly")} type="number" value={form.late_penalty_monthly_rate} onChange={set("late_penalty_monthly_rate")} hint={t("loc.penaltyMonthlyHint")} />
          <Field id="late_penalty_fixed_rate" label={t("loc.penaltyFixed")} type="number" value={form.late_penalty_fixed_rate} onChange={set("late_penalty_fixed_rate")} />
          <Field id="late_penalty_fixed_after_days" label={t("loc.penaltyFixedAfter")} type="number" value={form.late_penalty_fixed_after_days} onChange={set("late_penalty_fixed_after_days")} />
          <Field
            id="invoice_number_format"
            label={t("loc.invoiceNumbering")}
            value={form.invoice_number_format}
            onChange={set("invoice_number_format")}
            hint={t("loc.invoiceNumberingHint")}
          />
        </div>
        <div className="space-y-2">
          <label className="flex items-center gap-2 text-sm text-text-2">
            <input type="checkbox" checked={!!form.vat_registered} onChange={check("vat_registered")} />
            {t("loc.vatRegistered")}
          </label>
          <label className="flex items-center gap-2 text-sm text-text-2">
            <input type="checkbox" checked={!!form.stamp_duty_enabled} onChange={check("stamp_duty_enabled")} />
            {t("loc.applyStamp")}
          </label>
          {form.stamp_duty_enabled && (
            <StampBrackets
              value={form.stamp_duty_brackets ?? []}
              onChange={(rows) => setForm((f) => ({ ...f, stamp_duty_brackets: rows }))}
            />
          )}
          <Tooltip label={t("loc.enforceTip")}>
            <label className="flex items-center gap-2 text-sm text-text-2">
              <input
                type="checkbox"
                checked={!!form.enforce_legal_validation}
                onChange={check("enforce_legal_validation")}
              />
              {t("loc.enforceChecks")}
            </label>
          </Tooltip>
        </div>
      </section>

      <section className="erp-card space-y-4 p-5">
        <h3 className="text-sm font-semibold">{t("ei.settings")}</h3>
        <p className="text-xs text-text-3">{t("ei.settingsHint")}</p>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <Label htmlFor="einvoice_scope">{t("ei.scope")}</Label>
            <Select id="einvoice_scope" value={form.einvoice_scope ?? "off"} onChange={set("einvoice_scope")}>
              {["off", "business", "all", "selected"].map((s) => <option key={s} value={s}>{t(`ei.scope.${s}`)}</option>)}
            </Select>
          </div>
          <Field id="einvoice_since" label={t("ei.since")} type="date" value={form.einvoice_since ?? ""} onChange={set("einvoice_since")} hint={t("ei.sinceHint")} />
        </div>
        {form.einvoice_scope && form.einvoice_scope !== "off" && (categories ?? []).length > 0 && (
          <div className="space-y-1.5">
            <Label>{t("ei.categories")}</Label>
            <p className="text-xs text-text-3">{t("ei.categoriesHint")}</p>
            <div className="flex flex-wrap gap-3">
              {(categories ?? []).map((c) => {
                const ids = form.einvoice_category_ids ?? [];
                return (
                  <label key={c.id} className="flex items-center gap-2 text-sm text-text-2">
                    <input type="checkbox" checked={ids.includes(c.id)}
                      onChange={(e) => setForm((f) => ({ ...f, einvoice_category_ids: e.target.checked ? [...ids, c.id] : ids.filter((x) => x !== c.id) }))} />
                    {c.name}
                  </label>
                );
              })}
            </div>
          </div>
        )}
      </section>

      {error && <p className="text-sm text-danger">{error}</p>}
      <div className="flex items-center gap-3">
        <Button type="submit" disabled={mutation.isPending}>
          <Save className="h-4 w-4" /> {mutation.isPending ? t("common.saving") : t("loc.saveSettings")}
        </Button>
        {saved && <span className="text-sm text-positive">{t("loc.savedDot")}</span>}
      </div>
    </form>
  );
}

function Field({
  id,
  label: text,
  value,
  onChange,
  type = "text",
  hint,
}: {
  id: string;
  label: string;
  value: unknown;
  onChange: (e: { target: { value: string } }) => void;
  type?: string;
  hint?: string;
}) {
  return (
    <div className="space-y-1.5">
      <Label htmlFor={id}>{text}</Label>
      <Input id={id} type={type} value={(value as string) ?? ""} onChange={onChange} />
      {hint && <p className="text-xs text-text-3">{hint}</p>}
    </div>
  );
}

function MappingsTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [draft, setDraft] = useState<Record<string, string>>({});
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({
    queryKey: ["account-mappings"],
    queryFn: listAccountMappings,
  });
  const { data: accounts } = useQuery({ queryKey: ["accounts"], queryFn: () => listAccounts() });

  const saveMutation = useMutation({
    mutationFn: () =>
      updateAccountMappings(
        Object.entries(draft).map(([key, account_code]) => ({ key, account_code }))
      ),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["account-mappings"] });
      setDraft({});
      setMessage(t("loc.mappingUpdated"));
      setError("");
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("loc.couldNotSaveMapping")),
  });

  const templateMutation = useMutation({
    mutationFn: (template: "tunisia" | "default") => applyChartTemplate(template),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ["account-mappings"] });
      setMessage(res.detail);
      setError("");
    },
  });

  if (isLoading) return <TableSkeleton rows={8} />;

  const rows = data?.results ?? [];

  return (
    <div className="space-y-4">
      <div className="erp-card space-y-3 p-5">
        <h3 className="text-sm font-semibold">{t("loc.chartTemplate")}</h3>
        <p className="text-sm text-text-2">
          {t("loc.chartNote")}
        </p>
        <div className="flex gap-2">
          <Button size="sm" onClick={() => templateMutation.mutate("tunisia")}>
            <BookOpen className="h-4 w-4" /> {t("loc.applyTunisian")}
          </Button>
          <Button size="sm" variant="secondary" onClick={() => templateMutation.mutate("default")}>
            {t("loc.restoreGeneric")}
          </Button>
        </div>
        <p className="text-xs text-text-3">
          {t("loc.chartHint")}
        </p>
      </div>

      {message && <p className="text-sm text-positive">{message}</p>}
      {error && <p className="text-sm text-danger">{error}</p>}

      <Table>
        <THead>
          <tr>
            <Th>{t("loc.movement")}</Th>
            <Th>{t("loc.meaning")}</Th>
            <Th>{t("acc.account")}</Th>
          </tr>
        </THead>
        <TBody>
          {rows.map((m) => (
            <tr key={m.id}>
              <Td className="font-medium">{m.label || m.key}</Td>
              <Td className="text-text-3">{m.description || m.key}</Td>
              <Td>
                <Select
                  value={draft[m.key] ?? m.account_code}
                  onChange={(e) => setDraft((d) => ({ ...d, [m.key]: e.target.value }))}
                  className="max-w-xs"
                >
                  {!m.account_exists && (
                    <option value={m.account_code}>
                      {m.account_code} — {t("loc.missing")}
                    </option>
                  )}
                  {(accounts ?? []).map((a) => (
                    <option key={a.id} value={a.code}>{a.code} · {a.name}</option>
                  ))}
                </Select>
              </Td>
            </tr>
          ))}
        </TBody>
      </Table>

      <Button
        disabled={Object.keys(draft).length === 0 || saveMutation.isPending}
        onClick={() => saveMutation.mutate()}
      >
        <Save className="h-4 w-4" />
        {saveMutation.isPending ? t("common.saving") : `${t("adm.savePrefix")} ${Object.keys(draft).length} ${t("loc.changesSuffix")}`}
      </Button>
    </div>
  );
}

function JournalsTab() {
  const { t, lang } = useI18n();
  const { data, isLoading } = useQuery({ queryKey: ["journals"], queryFn: listJournals });

  if (isLoading) return <TableSkeleton rows={6} />;

  return (
    <div className="space-y-3">
      <p className="text-sm text-text-2">
        {t("loc.journalsNote")}
      </p>
      <Table>
        <THead>
          <tr>
            <Th>{t("adm.code")}</Th>
            <Th>{t("loc.journal")}</Th>
            <Th>{lang === "fr" ? null : t("loc.libelle")}</Th>
            <Th>{t("adm.type")}</Th>
          </tr>
        </THead>
        <TBody>
          {(data ?? []).map((j) => (
            <tr key={j.id}>
              <Td className="font-mono font-medium">{j.code}</Td>
              <Td>{lang === "fr" ? j.name_fr : j.name}</Td>
              <Td className="text-text-3">{lang === "fr" ? "" : j.name_fr}</Td>
              <Td>
                <Badge tone="employee">{t(`jrn.${j.type}`)}</Badge>
              </Td>
            </tr>
          ))}
        </TBody>
      </Table>
    </div>
  );
}

/** Optional timbre scale by invoice amount; empty = the flat amount above. */
function StampBrackets({
  value, onChange,
}: {
  value: { from: number; amount: number }[];
  onChange: (rows: { from: number; amount: number }[]) => void;
}) {
  const { t } = useI18n();
  const update = (i: number, key: "from" | "amount", v: string) =>
    onChange(value.map((r, j) => (j === i ? { ...r, [key]: Number(v) } : r)));
  return (
    <div className="ms-6 max-w-md space-y-2 rounded-lg border border-border p-3">
      <div className="text-sm font-medium">{t("loc.stampBrackets")}</div>
      <p className="text-xs text-text-3">{t("loc.stampBracketsHint")}</p>
      {value.map((r, i) => (
        <div key={i} className="grid grid-cols-[1fr_1fr_auto] items-end gap-2">
          <div className="space-y-1">
            <Label htmlFor={`sb-from-${i}`}>{t("loc.stampFrom")}</Label>
            <Input id={`sb-from-${i}`} type="number" step="0.001" min="0" value={r.from} onChange={(e) => update(i, "from", e.target.value)} />
          </div>
          <div className="space-y-1">
            <Label htmlFor={`sb-amount-${i}`}>{t("loc.stampDuty")}</Label>
            <Input id={`sb-amount-${i}`} type="number" step="0.001" min="0" value={r.amount} onChange={(e) => update(i, "amount", e.target.value)} />
          </div>
          <Button type="button" variant="ghost" size="sm" onClick={() => onChange(value.filter((_, j) => j !== i))}>✕</Button>
        </div>
      ))}
      <Button type="button" variant="outline" size="sm" onClick={() => onChange([...value, { from: 0, amount: 1 }])}>
        + {t("loc.stampAddBracket")}
      </Button>
    </div>
  );
}

/** The retenue à la source table: one rate per type of payment. */
function WithholdingRatesTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["withholding-rates"], queryFn: listWithholdingRates });
  const [drafts, setDrafts] = useState<Record<number, Partial<WithholdingRate>>>({});
  const [adding, setAdding] = useState({ code: "", label: "", rate: "", threshold: "0" });
  const [error, setError] = useState("");
  const refresh = () => qc.invalidateQueries({ queryKey: ["withholding-rates"] });

  const save = useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: Partial<WithholdingRate> }) => updateWithholdingRate(id, patch),
    onSuccess: (_, { id }) => { setDrafts((d) => { const n = { ...d }; delete n[id]; return n; }); refresh(); },
    onError: (e: any) => setError(e?.response?.data?.message ?? t("adm.couldNotSave")),
  });
  const add = useMutation({
    mutationFn: () => createWithholdingRate({ ...adding, rate: adding.rate, threshold: adding.threshold }),
    onSuccess: () => { setAdding({ code: "", label: "", rate: "", threshold: "0" }); refresh(); },
    onError: (e: any) => setError(e?.response?.data?.message ?? t("adm.couldNotSave")),
  });

  if (q.isLoading) return <TableSkeleton rows={5} />;
  const val = (r: WithholdingRate, k: keyof WithholdingRate) => (drafts[r.id]?.[k] ?? r[k]) as any;
  const setDraft = (id: number, k: keyof WithholdingRate, v: unknown) => setDrafts((d) => ({ ...d, [id]: { ...d[id], [k]: v } }));

  return (
    <section className="space-y-4">
      <p className="text-sm text-text-3">{t("loc.whSub")}</p>
      <Table>
        <THead>
          <tr><Th>{t("loc.whCode")}</Th><Th>{t("loc.whLabel")}</Th><Th>{t("wh.rate")}</Th><Th>{t("loc.whThreshold")}</Th><Th>{t("tej.operationCode")}</Th><Th>{t("loc.whActive")}</Th><Th /></tr>
        </THead>
        <TBody>
          {(q.data ?? []).map((r) => (
            <tr key={r.id}>
              <Td className="font-mono text-xs">{r.code}</Td>
              <Td><Input className="min-w-[18rem]" aria-label={t("loc.whLabel")} value={val(r, "label")} onChange={(e) => setDraft(r.id, "label", e.target.value)} /></Td>
              <Td><Input className="w-24" aria-label={t("wh.rate")} type="number" step="0.01" min="0" value={val(r, "rate")} onChange={(e) => setDraft(r.id, "rate", e.target.value)} /></Td>
              <Td><Input className="w-32" aria-label={t("loc.whThreshold")} type="number" step="0.001" min="0" value={val(r, "threshold")} onChange={(e) => setDraft(r.id, "threshold", e.target.value)} /></Td>
              <Td><Input className="w-32 font-mono text-xs" aria-label={t("tej.operationCode")} placeholder="RS7_000001" value={val(r, "tej_operation_code") ?? ""}
                onChange={(e) => setDraft(r.id, "tej_operation_code", e.target.value.trim().toUpperCase() || null)} /></Td>
              <Td><input type="checkbox" aria-label={t("loc.whActive")} checked={!!val(r, "is_active")} onChange={(e) => setDraft(r.id, "is_active", e.target.checked)} /></Td>
              <Td>
                {drafts[r.id] && (
                  <Button size="sm" onClick={() => save.mutate({ id: r.id, patch: drafts[r.id] })} disabled={save.isPending}>
                    <Save className="h-3.5 w-3.5" />
                  </Button>
                )}
              </Td>
            </tr>
          ))}
          <tr>
            <Td><Input className="w-32" aria-label={t("loc.whCode")} placeholder="code" value={adding.code} onChange={(e) => setAdding((a) => ({ ...a, code: e.target.value }))} /></Td>
            <Td><Input className="min-w-[18rem]" aria-label={t("loc.whLabel")} value={adding.label} onChange={(e) => setAdding((a) => ({ ...a, label: e.target.value }))} /></Td>
            <Td><Input className="w-24" aria-label={t("wh.rate")} type="number" step="0.01" min="0" value={adding.rate} onChange={(e) => setAdding((a) => ({ ...a, rate: e.target.value }))} /></Td>
            <Td><Input className="w-32" aria-label={t("loc.whThreshold")} type="number" step="0.001" min="0" value={adding.threshold} onChange={(e) => setAdding((a) => ({ ...a, threshold: e.target.value }))} /></Td>
            <Td />
            <Td />
            <Td>
              <Button size="sm" variant="outline" disabled={!adding.code || !adding.label || adding.rate === "" || add.isPending} onClick={() => add.mutate()}>
                + {t("loc.whAdd")}
              </Button>
            </Td>
          </tr>
        </TBody>
      </Table>
      {error && <p className="text-sm text-danger">{error}</p>}
      <p className="text-xs text-text-3">{t("loc.whConfirm")}</p>
    </section>
  );
}

/** The recurring tax deadlines: due months, day, alert window. */
function DeadlinesTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["fiscal-obligations"], queryFn: listObligations });
  const [drafts, setDrafts] = useState<Record<number, { months?: string; day?: string; alert_days?: string; is_active?: boolean }>>({});
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: (o: Obligation) => {
      const d = drafts[o.id] ?? {};
      return updateObligation(o.id, {
        ...(d.months !== undefined ? { months: d.months.split(/[ ,;]+/).filter(Boolean).map(Number) } : {}),
        ...(d.day !== undefined ? { day: d.day === "" ? null : Number(d.day) } : {}),
        ...(d.alert_days !== undefined ? { alert_days: Number(d.alert_days) } : {}),
        ...(d.is_active !== undefined ? { is_active: d.is_active } : {}),
      });
    },
    onSuccess: (o) => { setDrafts((x) => { const n = { ...x }; delete n[o.id]; return n; }); qc.invalidateQueries({ queryKey: ["fiscal-obligations"] }); qc.invalidateQueries({ queryKey: ["fiscal-calendar"] }); },
    onError: (e: any) => setError(e?.response?.data?.message ?? t("adm.couldNotSave")),
  });
  if (q.isLoading) return <TableSkeleton rows={5} />;
  const set = (id: number, k: string, v: unknown) => setDrafts((d) => ({ ...d, [id]: { ...d[id], [k]: v } }));
  return (
    <section className="space-y-4">
      <p className="text-sm text-text-3">{t("loc.dlSub")}</p>
      <Table>
        <THead><tr><Th>{t("fc.obligation")}</Th><Th>{t("loc.dlMonths")}</Th><Th>{t("loc.dlDay")}</Th><Th>{t("fc.alertDays")}</Th><Th>{t("loc.whActive")}</Th><Th /></tr></THead>
        <TBody>
          {(q.data ?? []).map((o) => {
            const d = drafts[o.id] ?? {};
            return (
              <tr key={o.id}>
                <Td className="min-w-[14rem]">{o.label}</Td>
                <Td><Input className="w-40" aria-label={t("loc.dlMonths")} value={d.months ?? o.months.join(", ")} onChange={(e) => set(o.id, "months", e.target.value)} /></Td>
                <Td><Input className="w-20" aria-label={t("loc.dlDay")} type="number" min="1" max="31" placeholder={t("loc.dlDayDefault")} value={d.day ?? (o.day ?? "")} onChange={(e) => set(o.id, "day", e.target.value)} /></Td>
                <Td><Input className="w-20" aria-label={t("fc.alertDays")} type="number" min="0" value={d.alert_days ?? o.alert_days} onChange={(e) => set(o.id, "alert_days", e.target.value)} /></Td>
                <Td><input type="checkbox" aria-label={t("loc.whActive")} checked={d.is_active ?? o.is_active} onChange={(e) => set(o.id, "is_active", e.target.checked)} /></Td>
                <Td>{drafts[o.id] && <Button size="sm" onClick={() => save.mutate(o)} disabled={save.isPending}><Save className="h-3.5 w-3.5" /></Button>}</Td>
              </tr>
            );
          })}
        </TBody>
      </Table>
      {error && <p className="text-sm text-danger">{error}</p>}
      <p className="text-xs text-text-3">{t("loc.dlConfirm")}</p>
    </section>
  );
}
