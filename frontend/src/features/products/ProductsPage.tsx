import { RemarkButton } from "@/features/remarks/RemarkButton";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Barcode, Copy, Package, Pencil, Plus, Trash2 } from "lucide-react";
import { createProduct, deactivateProduct, deleteProductImage, listProducts, pricingRates, updateProduct, uploadProductImage } from "@/api/catalog";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, Pager } from "@/components/ui/filter-bar";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";
import type { Product } from "@/types";
import { CategoriesManager } from "./CategoriesManager";
import { LabelsDialog } from "./LabelsDialog";
import { ProductForm, type ProductFormValues } from "./ProductForm";
import { ProductThumb, type PictureChange } from "./ProductImage";
import { specText } from "./specs";
import { useProductFilter } from "./useProductFilter";

type DialogState = { mode: "new" } | { mode: "edit" | "copy"; product: Product } | null;

export default function ProductsPage() {
  const { user } = useAuth();
  const { t } = useI18n();
  const canWrite = user!.role !== "employee";
  const qc = useQueryClient();
  const filter = useProductFilter();
  const [labels, setLabels] = useState(false);
  const [dialog, setDialog] = useState<DialogState>(null);
  const [error, setError] = useState("");
  const { data, isLoading } = useQuery({ queryKey: ["products", "list", filter.params], queryFn: () => listProducts(filter.params), placeholderData: (p) => p });
  const filtered = Object.values(filter.bar.value).some(Boolean);

  // Ready before the form opens, so the price is worked out at once.
  useQuery({ queryKey: ["pricing-rates"], queryFn: pricingRates, staleTime: 300_000 });

  const invalidate = () => { for (const k of ["products", "categories"]) qc.invalidateQueries({ queryKey: [k] }); };
  const open = (d: DialogState) => { setError(""); setDialog(d); };

  const save = useMutation({
    mutationFn: async ({ values, picture }: { values: ProductFormValues; picture: PictureChange }) => {
      const body = { ...values, tax_rate: values.tax_rate === "" ? null : values.tax_rate } as Partial<Product>;
      const saved = dialog?.mode === "edit" ? await updateProduct(dialog.product.id, body) : await createProduct(body);
      // From here the product exists: a second attempt must change it, not create it again.
      if (dialog?.mode !== "edit") setDialog({ mode: "edit", product: saved });
      if (picture) await uploadProductImage(saved.id, picture.file, picture.thumb);
      else if (picture === null) await deleteProductImage(saved.id);
    },
    onSuccess: () => { invalidate(); setDialog(null); setError(""); },
    onError: (e) => { invalidate(); setError(apiError(e, t("pay.couldNotSave"))); },
  });
  const deactivate = useMutation({ mutationFn: deactivateProduct, onSuccess: invalidate });
  const rows = data?.results ?? [];

  return (
    <div>
      <div className="mb-5 flex flex-wrap items-center justify-end gap-2">
        <CategoriesManager canWrite={canWrite} />
        {canWrite && <Button variant="outline" onClick={() => setLabels(true)}><Barcode className="h-4 w-4" /> {t("bc.labels")}</Button>}
        {canWrite && <Button onClick={() => open({ mode: "new" })}><Plus className="h-4 w-4" /> {t("products.new")}</Button>}
      </div>
      <FilterBar {...filter.bar} count={data?.count} defs={[...filter.defs,
        { key: "is_active", type: "select", label: t("common.status"), options: [{ value: "true", label: t("common.active") }, { value: "false", label: t("common.inactive") }] }]} />
      {labels && <LabelsDialog onClose={() => setLabels(false)} />}

      {isLoading ? <TableSkeleton rows={5} /> : rows.length === 0 ? (
        <EmptyState icon={Package} title={t(filtered ? "products.emptySearch" : "products.empty")} hint={t(filtered ? "products.searchHint" : "products.emptyHint")}
          action={canWrite && !filtered ? <Button onClick={() => open({ mode: "new" })}><Plus className="h-4 w-4" /> {t("products.new")}</Button> : undefined} />
      ) : (
        <Table filter={false}>
          <THead>
            <tr><Th>{t("img.col")}</Th><Th>{t("field.name")}</Th><Th>{t("products.sku")}</Th><Th>{t("products.category")}</Th>
              <Th className="text-end">{t("products.stock")}</Th><Th className="text-end">{t("prd.priceTtc")}</Th><Th>{t("common.status")}</Th><Th /></tr>
          </THead>
          <TBody>
            {rows.map((p) => (
              <tr key={p.id} className={p.is_active ? undefined : "opacity-50"}>
                <Td className="py-2"><ProductThumb product={p} /></Td>
                <Td><span className="font-medium text-text">{p.name}</span><div className="max-w-md text-xs text-text-3">{specText(p, filter.categories)}</div></Td>
                <Td className="font-mono text-xs">{p.sku}{p.barcode && <div className="text-text-3">{p.barcode}</div>}</Td>
                <Td>{p.category_name ?? "—"}</Td>
                <Td className="whitespace-nowrap text-end">{Number(p.quantity_in_stock)} {p.unit}
                  {p.is_low_stock && p.is_active && <Badge tone="red" className="ms-2">{t("products.low")}</Badge>}</Td>
                <Td className="whitespace-nowrap text-end">{formatTnd(p.sale_price)}</Td>
                <Td><Badge tone={p.is_active ? "green" : "red"}>{p.is_active ? t("common.active") : t("common.inactive")}</Badge></Td>
                <Td className="whitespace-nowrap text-end">
                  <RemarkButton compact type="product" id={p.id} name={p.name} />
                  {canWrite && <>
                    <Button variant="ghost" size="icon" aria-label={t("products.edit")} onClick={() => open({ mode: "edit", product: p })}><Pencil className="h-4 w-4" /></Button>
                    <Button variant="ghost" size="icon" aria-label={t("prd.copy")} onClick={() => open({ mode: "copy", product: p })}><Copy className="h-4 w-4" /></Button>
                    {p.is_active && <Button variant="ghost" size="icon" aria-label={t("common.deactivate")} onClick={() => { if (window.confirm(t("prd.confirmHide").replace("{name}", p.name))) deactivate.mutate(p.id); }}><Trash2 className="h-4 w-4 text-danger" /></Button>}
                  </>}
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      <Pager page={filter.page} count={data?.count ?? 0} onPage={filter.setPage} />

      <Dialog open={dialog !== null} onClose={() => setDialog(null)} className="max-w-3xl" title={t(dialog?.mode === "edit" ? "products.edit" : dialog?.mode === "copy" ? "prd.copy" : "products.new")}>
        {dialog && <ProductForm initial={dialog.mode === "new" ? undefined : dialog.product} copy={dialog.mode === "copy"}
          onSubmit={(values, picture) => save.mutate({ values, picture })} busy={save.isPending} error={error} />}
      </Dialog>
    </div>
  );
}
