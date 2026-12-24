import { useMemo, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Trash2, Truck, UserSquare2 } from "lucide-react";
import { partnersApi } from "@/api/partners";
import { Badge } from "@/components/ui/badge";
import { Tooltip } from "@/components/ui/tooltip";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { useI18n } from "@/lib/i18n";
import type { Partner } from "@/types";
import { Select } from "@/components/ui/select";
import { listWithholdingRates } from "@/api/withholding";

const empty = { name: "", email: "", phone: "", address: "", notes: "", tax_id: "", stamp_exempt: false, country: "TN", einvoice_mode: "auto", withholding_code: "", credit_limit: "", payment_terms_days: "", credit_hold: false,
  tej_id_type: "mf", tej_id_number: "", birth_date: "", is_resident: true, activity: "", tej_operation_code: "",
  vat_regime: "normal", vat_document_number: "", vat_document_date: "", vat_document_valid_until: "", is_public_body: false };

export default function PartnersPage({
  kind,
}: {
  kind: "customers" | "suppliers";
  title?: string;
}) {
  const { user } = useAuth();
  const { t } = useI18n();
  const isEmployee = user!.role === "employee";
  // Employees may create customers but not edit; suppliers are read-only for them.
  const canCreate = kind === "customers" || !isEmployee;
  const canModify = !isEmployee;

  const client = useMemo(() => partnersApi(kind), [kind]);
  const qc = useQueryClient();
  const [search, setSearch] = useState("");
  const [dialog, setDialog] = useState<"create" | Partner | null>(null);
  const [form, setForm] = useState(empty);
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({
    queryKey: [kind, search],
    queryFn: () => client.list(search ? { search } : {}),
  });

  const invalidate = () => qc.invalidateQueries({ queryKey: [kind] });

  function payload() {
    const { stamp_exempt, country, einvoice_mode, withholding_code, credit_limit, payment_terms_days, credit_hold,
      tej_id_type, tej_id_number, birth_date, is_resident, activity, tej_operation_code,
      vat_regime, vat_document_number, vat_document_date, vat_document_valid_until, is_public_body, ...common } = form;
    return kind === "customers"
      ? { ...common, stamp_exempt, credit_hold, country: (country || "TN").toUpperCase(), einvoice_mode: einvoice_mode as Partner["einvoice_mode"],
          credit_limit: credit_limit === "" ? null : Number(credit_limit),
          payment_terms_days: payment_terms_days === "" ? null : Number(payment_terms_days),
          vat_regime: vat_regime as Partner["vat_regime"], vat_document_number,
          vat_document_date: vat_document_date || null, vat_document_valid_until: vat_document_valid_until || null, is_public_body }
      : { ...common, withholding_code: withholding_code || null, country: (country || "TN").toUpperCase(),
          tej_id_type: tej_id_type as Partner["tej_id_type"], tej_id_number, birth_date: birth_date || null, is_resident, activity,
          tej_operation_code: tej_operation_code.trim().toUpperCase() || null };
  }

  const saveMutation = useMutation({
    mutationFn: () =>
      dialog === "create"
        ? client.create(payload())
        : client.update((dialog as Partner).id, payload()),
    onSuccess: () => {
      invalidate();
      setDialog(null);
    },
    onError: (err: any) => {
      const data = err?.response?.data;
      setError(data ? Object.values(data).flat().join(" ") : t("common.requestFailed"));
    },
  });

  const deactivateMutation = useMutation({
    mutationFn: client.deactivate,
    onSuccess: invalidate,
  });

  function openDialog(target: "create" | Partner) {
    setError("");
    setForm(
      target === "create"
        ? empty
        : {
            name: target.name,
            email: target.email,
            phone: target.phone,
            address: target.address,
            notes: target.notes,
            tax_id: target.tax_id ?? "",
            stamp_exempt: !!target.stamp_exempt,
            country: target.country ?? "TN",
            einvoice_mode: target.einvoice_mode ?? "auto",
            withholding_code: target.withholding_code ?? "",
            credit_limit: target.credit_limit != null ? String(target.credit_limit) : "",
            payment_terms_days: target.payment_terms_days != null ? String(target.payment_terms_days) : "",
            credit_hold: !!target.credit_hold,
            tej_id_type: target.tej_id_type ?? "mf",
            tej_id_number: target.tej_id_number ?? "",
            birth_date: target.birth_date ?? "",
            is_resident: target.is_resident ?? true,
            activity: target.activity ?? "",
            tej_operation_code: target.tej_operation_code ?? "",
            vat_regime: target.vat_regime ?? "normal",
            vat_document_number: target.vat_document_number ?? "",
            vat_document_date: target.vat_document_date ?? "",
            vat_document_valid_until: target.vat_document_valid_until ?? "",
            is_public_body: !!target.is_public_body,
          }
    );
    setDialog(target);
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    saveMutation.mutate();
  }

  const set = (k: keyof typeof empty) => (e: { target: { value: string } }) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));
  const rates = useQuery({ queryKey: ["withholding-rates"], queryFn: listWithholdingRates, enabled: kind === "suppliers" && canModify });

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div />
        {canCreate && (
          <Button onClick={() => openDialog("create")}>
            <Plus className="h-4 w-4" /> {t(`partners.new.${kind}`)}
          </Button>
        )}
      </div>

      <Input
        placeholder={t("partners.search")}
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        className="max-w-xs"
      />

      {isLoading ? (
        <TableSkeleton rows={5} />
      ) : data!.results.length === 0 ? (
        <EmptyState
          icon={kind === "customers" ? UserSquare2 : Truck}
          title={search ? t("partners.noMatches") : t(`partners.empty.${kind}`)}
          hint={search ? t("partners.searchHint") : t(`partners.emptyHint.${kind}`)}
          action={
            canCreate && !search ? (
              <Button onClick={() => openDialog("create")}>
                <Plus className="h-4 w-4" /> {t(`partners.new.${kind}`)}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("field.name")}</Th>
              <Th>{t("field.email")}</Th>
              <Th>{t("field.phone")}</Th>
              <Th>{t("common.status")}</Th>
              {canModify && <Th />}
            </tr>
          </THead>
          <TBody>
            {data!.results.map((p) => (
              <tr key={p.id} className={!p.is_active ? "opacity-50" : undefined}>
                <Td>{p.name}</Td>
                <Td className="text-text-2">{p.email || "—"}</Td>
                <Td className="text-text-2">{p.phone || "—"}</Td>
                <Td>
                  <Badge tone={p.is_active ? "green" : "red"}>
                    {p.is_active ? t("common.active") : t("common.inactive")}
                  </Badge>
                </Td>
                {canModify && (
                  <Td className="text-right">
                    <Tooltip label={t("partners.editDetails")}>
                      <Button variant="ghost" size="icon" aria-label={t("common.edit")} onClick={() => openDialog(p)}>
                        <Pencil className="h-4 w-4" />
                      </Button>
                    </Tooltip>
                    {p.is_active && (
                      <Tooltip label={t("partners.hideContact")}>
                        <Button
                          variant="ghost"
                          size="icon"
                          aria-label={t("common.deactivate")}
                          onClick={() => deactivateMutation.mutate(p.id)}
                        >
                          <Trash2 className="h-4 w-4 text-danger" />
                        </Button>
                      </Tooltip>
                    )}
                  </Td>
                )}
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog
        open={dialog !== null}
        onClose={() => setDialog(null)}
        title={dialog === "create" ? t(`partners.new.${kind}`) : t(`partners.edit.${kind}`)}
      >
        <form onSubmit={submit} className="space-y-4">
          <div className="space-y-1.5">
            <Label htmlFor="p-name">{t("field.name")}</Label>
            <Input id="p-name" value={form.name} onChange={set("name")} required />
          </div>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5">
              <Label htmlFor="p-email">{t("field.email")}</Label>
              <Input id="p-email" type="email" value={form.email} onChange={set("email")} />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="p-phone">{t("field.phone")}</Label>
              <Input id="p-phone" value={form.phone} onChange={set("phone")} />
            </div>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="p-address">{t("field.address")}</Label>
            <Input id="p-address" value={form.address} onChange={set("address")} />
          </div>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5">
              <Label htmlFor="p-taxid">{t("partners.taxId")}</Label>
              <Input id="p-taxid" value={form.tax_id} onChange={set("tax_id")} placeholder="1234567/A/M/000" />
            </div>
            {kind === "suppliers" ? (
              <div className="space-y-1.5">
                <Label htmlFor="p-wh">{t("partners.withholding")}</Label>
                <Select id="p-wh" value={form.withholding_code} onChange={set("withholding_code")}>
                  <option value="">{t("wh.none")}</option>
                  {(rates.data ?? []).filter((r) => r.is_active).map((r) => (
                    <option key={r.code} value={r.code}>{r.label} — {Number(r.rate)} %</option>
                  ))}
                </Select>
              </div>
            ) : (
              <label className="mt-6 flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={form.stamp_exempt}
                  onChange={(e) => setForm((f) => ({ ...f, stamp_exempt: e.target.checked }))} />
                {t("partners.stampExempt")}
              </label>
            )}
          </div>
          {kind === "suppliers" && (
            <fieldset className="grid grid-cols-2 gap-4 rounded-md border border-border p-3">
              <legend className="px-1 text-xs font-medium text-text-2">{t("tej.supplierBlock")}</legend>
              <div className="space-y-1.5">
                <Label htmlFor="p-tejtype">{t("tej.idType")}</Label>
                <Select id="p-tejtype" value={form.tej_id_type} onChange={set("tej_id_type")}>
                  {["mf", "cin", "passport", "residence", "other"].map((k) => <option key={k} value={k}>{t(`tej.id.${k}`)}</option>)}
                </Select>
              </div>
              {form.tej_id_type !== "mf" && (
                <div className="space-y-1.5">
                  <Label htmlFor="p-tejnum">{t("tej.idNumber")}</Label>
                  <Input id="p-tejnum" value={form.tej_id_number} onChange={set("tej_id_number")} placeholder={form.tej_id_type === "cin" ? "01234567" : ""} />
                </div>
              )}
              {["cin", "passport", "residence"].includes(form.tej_id_type) && (
                <div className="space-y-1.5">
                  <Label htmlFor="p-birth">{t("tej.birthDate")}</Label>
                  <Input id="p-birth" type="date" value={form.birth_date} onChange={set("birth_date")} />
                </div>
              )}
              {["passport", "residence", "other"].includes(form.tej_id_type) && (
                <div className="space-y-1.5">
                  <Label htmlFor="p-scountry">{t("ei.country")}</Label>
                  <Input id="p-scountry" maxLength={2} value={form.country} onChange={set("country")} placeholder="FR" />
                </div>
              )}
              <div className="space-y-1.5">
                <Label htmlFor="p-activity">{t("tej.activity")}</Label>
                <Input id="p-activity" value={form.activity} onChange={set("activity")} />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="p-tejop">{t("tej.operationCode")}</Label>
                <Input id="p-tejop" value={form.tej_operation_code} onChange={set("tej_operation_code")} placeholder={t("tej.operationCodeHint")} />
              </div>
              <label className="col-span-2 flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={form.is_resident} onChange={(e) => setForm((f) => ({ ...f, is_resident: e.target.checked }))} />
                {t("tej.resident")}
              </label>
              <p className="col-span-2 text-xs text-text-3">{t("tej.supplierHint")}</p>
            </fieldset>
          )}
          {kind === "customers" && (
            <div className="grid grid-cols-2 gap-4">
              <div className="space-y-1.5">
                <Label htmlFor="p-limit">{t("cc.creditLimit")}</Label>
                <Input id="p-limit" type="number" step="0.001" min="0" value={form.credit_limit} onChange={set("credit_limit")} placeholder={t("cc.noLimit")} />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="p-terms">{t("cc.paymentTerms")}</Label>
                <Input id="p-terms" type="number" min="0" value={form.payment_terms_days} onChange={set("payment_terms_days")} placeholder={t("cc.companyDefault")} />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="p-country">{t("ei.country")}</Label>
                <Input id="p-country" maxLength={2} value={form.country} onChange={set("country")} placeholder="TN" />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="p-einvoice">{t("ei.customerMode")}</Label>
                <Select id="p-einvoice" value={form.einvoice_mode} onChange={set("einvoice_mode")}>
                  {["auto", "always", "never"].map((m) => <option key={m} value={m}>{t(`ei.mode.${m}`)}</option>)}
                </Select>
              </div>
              <label className="col-span-2 flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={form.credit_hold} onChange={(e) => setForm((f) => ({ ...f, credit_hold: e.target.checked }))} />
                {t("cc.hold")}
              </label>
              <div className="space-y-1.5">
                <Label htmlFor="p-vatregime">{t("tva.regime")}</Label>
                <Select id="p-vatregime" value={form.vat_regime} onChange={set("vat_regime")}>
                  {["normal", "suspension", "exempt"].map((r) => <option key={r} value={r}>{t(`tva.regime.${r}`)}</option>)}
                </Select>
              </div>
              {form.vat_regime !== "normal" ? (
                <div className="space-y-1.5">
                  <Label htmlFor="p-vatdoc">{t(form.vat_regime === "suspension" ? "tva.visa" : "tva.attestation")}</Label>
                  <Input id="p-vatdoc" value={form.vat_document_number} onChange={set("vat_document_number")} />
                </div>
              ) : <div />}
              {form.vat_regime !== "normal" && (
                <>
                  <div className="space-y-1.5">
                    <Label htmlFor="p-vatdate">{t("tva.docDate")}</Label>
                    <Input id="p-vatdate" type="date" value={form.vat_document_date} onChange={set("vat_document_date")} />
                  </div>
                  <div className="space-y-1.5">
                    <Label htmlFor="p-vatvalid">{t("tva.docValid")}</Label>
                    <Input id="p-vatvalid" type="date" value={form.vat_document_valid_until} onChange={set("vat_document_valid_until")} />
                  </div>
                </>
              )}
              <label className="col-span-2 flex items-center gap-2 text-sm text-text-2">
                <input type="checkbox" checked={form.is_public_body} onChange={(e) => setForm((f) => ({ ...f, is_public_body: e.target.checked }))} />
                {t("tva.publicBody")}
              </label>
            </div>
          )}
          <div className="space-y-1.5">
            <Label htmlFor="p-notes">{t("field.notes")}</Label>
            <Input id="p-notes" value={form.notes} onChange={set("notes")} />
          </div>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={saveMutation.isPending}>
            {saveMutation.isPending ? t("common.saving") : t("common.save")}
          </Button>
        </form>
      </Dialog>
    </div>
  );
}
