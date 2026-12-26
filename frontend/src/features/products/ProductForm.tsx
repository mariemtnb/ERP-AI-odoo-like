import { useState, type FormEvent, type ReactNode } from "react";
import { useQuery } from "@tanstack/react-query";
import { listCategories } from "@/api/catalog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import { fixLayout } from "@/lib/scanner";
import type { Product } from "@/types";
import { PriceHelper } from "./PriceHelper";
import { PictureField, type PictureChange } from "./ProductImage";
import { SpecInputs } from "./specs";

export interface ProductFormValues {
  sku: string;
  barcode: string;
  name: string;
  category: number | null;
  unit: string;
  cost_price: string;
  extra_cost: string;
  sale_price: string;
  min_stock_level: string;
  description: string;
  tax_rate: string;
  fodec: boolean;
  consumption_duty_rate: string;
  specs: Record<string, string>;
}

function Section({ title, hint, children }: { title: string; hint?: string; children: ReactNode }) {
  return (
    <fieldset className="border-t border-stroke-soft pt-4">
      <legend className="pe-3 text-sm font-semibold text-text">{title}</legend>
      {hint && <p className="mb-3 text-xs text-text-3">{hint}</p>}
      {children}
    </fieldset>
  );
}

/** `copy` starts a new product from an existing one (same model in another colour, for example). */
export function ProductForm({ initial, copy = false, onSubmit, busy, error }: {
  initial?: Product;
  copy?: boolean;
  onSubmit: (values: ProductFormValues, picture: PictureChange) => void;
  busy: boolean;
  error?: string;
}) {
  const { t } = useI18n();
  const { data: categories = [] } = useQuery({ queryKey: ["categories"], queryFn: listCategories });
  const [values, setValues] = useState<ProductFormValues>({
    sku: copy ? "" : initial?.sku ?? "",
    barcode: copy ? "" : initial?.barcode ?? "",
    name: initial?.name ?? "",
    category: initial?.category ?? null,
    unit: initial?.unit ?? t("products.unitDefault"),
    cost_price: initial?.cost_price ?? "",
    extra_cost: initial && Number(initial.extra_cost) > 0 ? initial.extra_cost : "",
    sale_price: initial?.sale_price ?? "",
    min_stock_level: initial?.min_stock_level ?? "0",
    description: initial?.description ?? "",
    tax_rate: initial?.tax_rate != null ? String(Number(initial.tax_rate)) : "",
    fodec: !!initial?.fodec,
    consumption_duty_rate: initial?.consumption_duty_rate != null && Number(initial.consumption_duty_rate) > 0 ? String(Number(initial.consumption_duty_rate)) : "",
    specs: { ...initial?.specs },
  });
  const [margin, setMargin] = useState<string | null>(null);
  const [picture, setPicture] = useState<PictureChange>(undefined);
  const category = categories.find((c) => c.id === values.category);
  const patch = (p: Partial<ProductFormValues>) => setValues((v) => ({ ...v, ...p }));
  const set = (k: keyof ProductFormValues) => (e: { target: { value: string } }) => patch({ [k]: e.target.value });

  function submit(e: FormEvent) {
    e.preventDefault();
    onSubmit({ ...values, cost_price: values.cost_price || "0", sale_price: values.sale_price || "0", extra_cost: values.extra_cost || "0", min_stock_level: values.min_stock_level || "0" }, picture);
  }

  return (
    <form onSubmit={submit} className="space-y-5">
      <Section title={t("prd.sec.main")}>
        <div className="mb-4"><PictureField product={copy ? undefined : initial} value={picture} onChange={setPicture} /></div>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="name">{t("field.name")}</Label><Input id="name" value={values.name} onChange={set("name")} required maxLength={200} /></div>
          <div className="space-y-1.5"><Label htmlFor="sku">{t("products.sku")}</Label><Input id="sku" value={values.sku} onChange={set("sku")} required maxLength={50} /></div>
          <div className="space-y-1.5"><Label htmlFor="category">{t("products.category")}</Label>
            <Select id="category" value={values.category ?? ""} onChange={(e) => {
              const id = e.target.value ? Number(e.target.value) : null;
              patch({ category: id });
              const usual = categories.find((c) => c.id === id)?.default_margin;
              if (!initial && usual != null && !values.sale_price) setMargin(String(usual));
            }}>
              <option value="">{t("products.none")}</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label htmlFor="barcode">{t("bc.barcode")}</Label>
            {/* A scanner ends with Enter, which must not save the form. */}
            <Input id="barcode" className="font-mono" maxLength={64} value={values.barcode} onChange={set("barcode")} onBlur={() => patch({ barcode: fixLayout(values.barcode) })}
              onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); patch({ barcode: fixLayout(values.barcode) }); } }} /></div>
          <p className="text-xs text-text-3 sm:col-span-2">{t("bc.fieldHint")}</p>
        </div>
      </Section>

      <Section title={t("prd.sec.specs")} hint={category && category.spec_fields.length === 0 ? t("spc.noneForCategory") : !category ? t("spc.chooseCategory") : undefined}>
        <SpecInputs fields={category?.spec_fields ?? []} value={values.specs} onChange={(specs) => patch({ specs })} />
      </Section>

      <Section title={t("prd.sec.price")}>
        <PriceHelper values={values} onChange={patch} avgCost={copy ? 0 : Number(initial?.avg_cost ?? 0)} margin={margin} onMargin={setMargin} />
        <div className="mt-4 grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="tax_rate">{t("products.taxRate")}</Label>
            <Select id="tax_rate" value={values.tax_rate} onChange={set("tax_rate")}>
              <option value="">{t("products.taxRateDefault")}</option>
              {["19", "13", "7", "0"].map((r) => <option key={r} value={r}>{r} %</option>)}
            </Select></div>
          <div className="space-y-1.5"><Label htmlFor="consumption_duty_rate">{t("tva.dutyRate")}</Label>
            <Input id="consumption_duty_rate" type="number" step="0.01" min="0" value={values.consumption_duty_rate} onChange={set("consumption_duty_rate")} placeholder="0" /></div>
          <label className="flex items-center gap-2 text-sm text-text-2 sm:col-span-2">
            <input type="checkbox" checked={values.fodec} onChange={(e) => patch({ fodec: e.target.checked })} /> {t("tva.fodec")}
          </label>
          <p className="text-xs text-text-3 sm:col-span-2">{t("tva.productHint")}</p>
        </div>
      </Section>

      <Section title={t("prd.sec.stock")}>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="unit">{t("products.unit")}</Label><Input id="unit" value={values.unit} onChange={set("unit")} required maxLength={20} /></div>
          <div className="space-y-1.5"><Label htmlFor="min_stock_level">{t("products.minStock")}</Label><Input id="min_stock_level" type="number" step="0.001" min="0" value={values.min_stock_level} onChange={set("min_stock_level")} /></div>
          <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="description">{t("field.description")}</Label><Input id="description" value={values.description} onChange={set("description")} /></div>
        </div>
      </Section>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={busy}>{busy ? t("common.saving") : t("products.save")}</Button>
    </form>
  );
}
