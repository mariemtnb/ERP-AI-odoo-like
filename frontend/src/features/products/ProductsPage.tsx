import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Barcode, Package, Pencil, Plus, Trash2 } from "lucide-react";
import {
  createCategory,
  createProduct,
  deactivateProduct,
  deleteCategory,
  listCategories,
  listProducts,
  updateProduct,
} from "@/api/catalog";
import { Badge } from "@/components/ui/badge";
import { Tooltip } from "@/components/ui/tooltip";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { useI18n } from "@/lib/i18n";
import type { Product } from "@/types";
import { LabelsDialog } from "./LabelsDialog";
import { ProductForm, type ProductFormValues } from "./ProductForm";

function apiError(err: any): string {
  const data = err?.response?.data;
  if (!data) return "Request failed.";
  if (typeof data === "string") return data;
  return Object.entries(data)
    .map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(" ") : v}`)
    .join(" — ");
}

export default function ProductsPage() {
  const { user } = useAuth();
  const { t } = useI18n();
  const canWrite = user!.role !== "employee";
  const qc = useQueryClient();
  const [search, setSearch] = useState("");
  const [labels, setLabels] = useState(false);
  const [dialog, setDialog] = useState<"create" | Product | null>(null);
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({
    queryKey: ["products", search],
    queryFn: () => listProducts(search ? { search } : {}),
  });

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ["products"] });
    qc.invalidateQueries({ queryKey: ["categories"] });
  };

  const saveMutation = useMutation({
    mutationFn: async (values: ProductFormValues) =>
      dialog === "create"
        ? createProduct({ ...values, tax_rate: values.tax_rate === "" ? null : values.tax_rate } as Partial<Product>)
        : updateProduct((dialog as Product).id, { ...values, tax_rate: values.tax_rate === "" ? null : values.tax_rate } as Partial<Product>),
    onSuccess: () => {
      invalidate();
      setDialog(null);
      setError("");
    },
    onError: (err) => setError(apiError(err)),
  });

  const deactivateMutation = useMutation({
    mutationFn: deactivateProduct,
    onSuccess: invalidate,
  });

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div />
        {canWrite && (
          <Button onClick={() => { setError(""); setDialog("create"); }}>
            <Plus className="h-4 w-4" /> {t("products.new")}
          </Button>
        )}
      </div>

      <div className="flex gap-3">
        <Input
          placeholder={t("products.search")}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="max-w-xs"
        />
        <CategoriesManager canWrite={canWrite} />
        {canWrite && <Button variant="outline" onClick={() => setLabels(true)}><Barcode className="h-4 w-4" /> {t("bc.labels")}</Button>}
      </div>
      {labels && <LabelsDialog onClose={() => setLabels(false)} />}

      {isLoading ? (
        <TableSkeleton rows={5} />
      ) : data!.results.length === 0 ? (
        <EmptyState
          icon={Package}
          title={search ? t("products.emptySearch") : t("products.empty")}
          hint={search ? t("products.searchHint") : t("products.emptyHint")}
          action={
            canWrite && !search ? (
              <Button onClick={() => { setError(""); setDialog("create"); }}>
                <Plus className="h-4 w-4" /> {t("products.new")}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("products.sku")}</Th>
              <Th>{t("field.name")}</Th>
              <Th>{t("products.category")}</Th>
              <Th className="text-right">{t("products.stock")}</Th>
              <Th className="text-right">{t("products.salePrice")}</Th>
              <Th>{t("common.status")}</Th>
              {canWrite && <Th />}
            </tr>
          </THead>
          <TBody>
            {data!.results.map((p) => (
              <tr key={p.id} className={!p.is_active ? "opacity-50" : undefined}>
                <Td className="font-mono text-xs">{p.sku}{p.barcode && <div className="text-text-3">{p.barcode}</div>}</Td>
                <Td>{p.name}</Td>
                <Td>{p.category_name ?? "—"}</Td>
                <Td className="text-right">
                  {Number(p.quantity_in_stock)} {p.unit}
                  {p.is_low_stock && p.is_active && (
                    <Badge tone="red" className="ml-2">{t("products.low")}</Badge>
                  )}
                </Td>
                <Td className="text-right">{Number(p.sale_price).toFixed(3)}</Td>
                <Td>
                  <Badge tone={p.is_active ? "green" : "red"}>
                    {p.is_active ? t("common.active") : t("common.inactive")}
                  </Badge>
                </Td>
                {canWrite && (
                  <Td className="text-right">
                    <Tooltip label={t("products.editTip")}>
                      <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t("products.edit")}
                        onClick={() => { setError(""); setDialog(p); }}
                      >
                        <Pencil className="h-4 w-4" />
                      </Button>
                    </Tooltip>
                    {p.is_active && (
                      <Tooltip label={t("products.hideTip")}>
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
        title={dialog === "create" ? t("products.new") : t("products.edit")}
      >
        {dialog !== null && (
          <ProductForm
            initial={dialog === "create" ? undefined : dialog}
            onSubmit={(v) => saveMutation.mutate(v)}
            busy={saveMutation.isPending}
            error={error}
          />
        )}
      </Dialog>
    </div>
  );
}

function CategoriesManager({ canWrite }: { canWrite: boolean }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [name, setName] = useState("");
  const [error, setError] = useState("");

  const { data: categories = [] } = useQuery({
    queryKey: ["categories"],
    queryFn: listCategories,
  });

  const addMutation = useMutation({
    mutationFn: () => createCategory({ name }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["categories"] });
      setName("");
      setError("");
    },
    onError: (err) => setError(apiError(err)),
  });

  const removeMutation = useMutation({
    mutationFn: deleteCategory,
    onSuccess: () => qc.invalidateQueries({ queryKey: ["categories"] }),
    onError: (err) => setError(apiError(err)),
  });

  return (
    <>
      <Button variant="outline" onClick={() => setOpen(true)}>
        {t("products.categories")} ({categories.length})
      </Button>
      <Dialog open={open} onClose={() => setOpen(false)} title={t("products.categories")}>
        <div className="space-y-4">
          {canWrite && (
            <form
              className="flex gap-2"
              onSubmit={(e) => {
                e.preventDefault();
                if (name.trim()) addMutation.mutate();
              }}
            >
              <Input
                placeholder={t("products.newCategory")}
                value={name}
                onChange={(e) => setName(e.target.value)}
              />
              <Button type="submit" disabled={addMutation.isPending}>
                {t("common.add")}
              </Button>
            </form>
          )}
          {error && <p className="text-sm text-danger">{error}</p>}
          <ul className="divide-y divide-stroke-soft">
            {categories.map((c) => (
              <li key={c.id} className="flex items-center justify-between py-2">
                <span>
                  {c.name}{" "}
                  <span className="text-xs text-text-3">
                    ({c.product_count} {t("products.productsWord")})
                  </span>
                </span>
                {canWrite && c.product_count === 0 && (
                  <Button
                    variant="ghost"
                    size="icon"
                    onClick={() => removeMutation.mutate(c.id)}
                  >
                    <Trash2 className="h-4 w-4 text-danger" />
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </div>
      </Dialog>
    </>
  );
}
