import { useQuery } from "@tanstack/react-query";
import { listCategories } from "@/api/catalog";
import { useServerFilter, type FilterDef } from "@/components/ui/filter-bar";
import { useI18n } from "@/lib/i18n";

/** Criteria shared by the product list and the stock list: text, category, stock level, then the category's own specifications. */
export function useProductFilter() {
  const { t } = useI18n();
  const f = useServerFilter();
  const { data: categories = [] } = useQuery({ queryKey: ["categories"], queryFn: listCategories });
  const category = categories.find((c) => String(c.id) === f.bar.value.category);
  const defs: FilterDef[] = [
    { key: "search", type: "search", label: t("prd.searchLabel") },
    { key: "category", type: "select", label: t("products.category"), options: categories.map((c) => ({ value: String(c.id), label: c.name })) },
    { key: "stock", type: "select", label: t("stk.level"), options: ["ok", "low", "out"].map((v) => ({ value: v, label: t(`stk.${v}`) })) },
    ...(category?.spec_fields ?? []).filter((s) => s.type === "choice" && s.options?.length)
      .map((s): FilterDef => ({ key: `spec[${s.name}]`, type: "select", label: s.name, options: s.options!.map((o) => ({ value: o, label: o })) })),
  ];
  // Another category has other specifications: forget those chosen for the previous one.
  const onChange = (v: Record<string, string>) =>
    f.bar.onChange(v.category === f.bar.value.category ? v : Object.fromEntries(Object.entries(v).filter(([k]) => !k.startsWith("spec["))));
  return { ...f, defs, categories, bar: { value: f.bar.value, onChange } };
}
