import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Trash2 } from "lucide-react";
import { createCategory, deleteCategory, listCategories, updateCategory } from "@/api/catalog";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import type { Category, SpecField } from "@/types";
import { SpecEditor } from "./specs";

/** Categories, and for each one the specifications its products have and its usual margin. */
export function CategoriesManager({ canWrite }: { canWrite: boolean }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [edit, setEdit] = useState<"new" | Category | null>(null);
  const [error, setError] = useState("");
  const { data: categories = [] } = useQuery({ queryKey: ["categories"], queryFn: listCategories });
  const remove = useMutation({
    mutationFn: deleteCategory,
    onSuccess: () => qc.invalidateQueries({ queryKey: ["categories"] }),
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  return (
    <>
      <Button variant="outline" onClick={() => { setEdit(null); setError(""); setOpen(true); }}>{t("spc.categoriesBtn")} ({categories.length})</Button>
      <Dialog open={open} onClose={() => setOpen(false)} className="max-w-2xl" title={edit === null ? t("spc.categoriesBtn") : edit === "new" ? t("spc.newCategory") : edit.name}>
        {edit !== null ? <CategoryForm category={edit === "new" ? null : edit} onDone={() => setEdit(null)} /> : (
          <div className="space-y-4">
            <p className="text-sm text-text-2">{t("spc.intro")}</p>
            {error && <p role="alert" className="text-sm text-danger">{error}</p>}
            <ul className="divide-y divide-stroke-soft">
              {categories.map((c) => (
                <li key={c.id} className="flex items-center justify-between gap-3 py-2">
                  <span><span className="font-medium">{c.name}</span> <span className="text-xs text-text-3">({c.product_count} {t("products.productsWord")})</span>
                    <span className="block text-xs text-text-3">{c.spec_fields.map((f) => f.name).join(" · ") || t("spc.noneYet")}</span></span>
                  {canWrite && <span className="flex shrink-0">
                    <Button variant="ghost" size="icon" aria-label={t("common.edit")} onClick={() => setEdit(c)}><Pencil className="h-4 w-4" /></Button>
                    {c.product_count === 0 && <Button variant="ghost" size="icon" aria-label={t("common.delete")} onClick={() => remove.mutate(c.id)}><Trash2 className="h-4 w-4 text-danger" /></Button>}
                  </span>}
                </li>
              ))}
            </ul>
            {canWrite && <Button onClick={() => setEdit("new")}><Plus className="h-4 w-4" /> {t("spc.newCategory")}</Button>}
          </div>
        )}
      </Dialog>
    </>
  );
}

function CategoryForm({ category, onDone }: { category: Category | null; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [name, setName] = useState(category?.name ?? "");
  const [margin, setMargin] = useState(category?.default_margin != null ? String(category.default_margin) : "");
  const [fields, setFields] = useState<SpecField[]>(category?.spec_fields ?? []);
  const save = useMutation({
    mutationFn: () => {
      const body = { name, default_margin: margin === "" ? null : Number(margin), spec_fields: fields.map((f) => ({ ...f, name: f.name.trim(), options: f.type === "choice" ? (f.options ?? []).filter(Boolean) : [] })) };
      return category ? updateCategory(category.id, body) : createCategory(body);
    },
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["categories"] }); onDone(); },
  });
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="c-name">{t("field.name")}</Label><Input id="c-name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} /></div>
        <div className="space-y-1.5"><Label htmlFor="c-margin">{t("prc.usual")}</Label><Input id="c-margin" type="number" min="0" max="1000" step="0.1" value={margin} onChange={(e) => setMargin(e.target.value)} /></div>
      </div>
      <SpecEditor value={fields} onChange={setFields} />
      {save.isError && <p role="alert" className="text-sm text-danger">{apiError(save.error, t("pay.couldNotSave"))}</p>}
      <div className="flex gap-2"><Button type="submit" disabled={save.isPending}>{t("common.save")}</Button><Button type="button" variant="ghost" onClick={onDone}>{t("common.back")}</Button></div>
    </form>
  );
}
