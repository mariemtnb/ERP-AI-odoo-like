import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Tag, Trash2 } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import * as pl from "@/api/pricelists";
import { listCategories, listProducts } from "@/api/catalog";
import type { Pricelist } from "@/api/pricelists";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

export default function PricelistsPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const listsQ = useQuery({ queryKey: ["pricelists"], queryFn: () => pl.listPricelists() });
  const [newOpen, setNewOpen] = useState(false);
  const [name, setName] = useState("");
  const [isDefault, setIsDefault] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);

  const refresh = () => qc.invalidateQueries({ queryKey: ["pricelists"] });
  const create = useMutation({
    mutationFn: () => pl.createPricelist({ name, is_default: isDefault }),
    onSuccess: () => { setNewOpen(false); setName(""); setIsDefault(false); refresh(); },
  });
  const remove = useMutation({ mutationFn: (id: number) => pl.deletePricelist(id), onSuccess: refresh });
  const toggleDefault = useMutation({
    mutationFn: (l: Pricelist) => pl.updatePricelist(l.id, { is_default: !l.is_default }),
    onSuccess: refresh,
  });

  if (listsQ.isLoading) return <TableSkeleton rows={4} />;
  const lists = listsQ.data ?? [];

  return (
    <div>
      <PageHead title={t("nav.pricelists")} sub={t("prl.sub")}>
        <Button onClick={() => setNewOpen(true)}><Plus className="h-4 w-4" /> {t("prl.new")}</Button>
      </PageHead>

      {lists.length === 0 ? (
        <EmptyState icon={Tag} title={t("prl.empty")} hint={t("prl.emptyHint")} />
      ) : (
        <Table>
          <THead>
            <tr><Th>{t("field.name")}</Th><Th>{t("prl.rules")}</Th><Th>{t("prl.default")}</Th><Th>{t("common.status")}</Th><Th /></tr>
          </THead>
          <TBody>
            {lists.map((l) => (
              <tr key={l.id}>
                <Td>
                  <button className="font-medium text-accent hover:underline" onClick={() => setOpenId(l.id)}>{l.name}</button>
                </Td>
                <Td>{l.rule_count}</Td>
                <Td>
                  <button onClick={() => toggleDefault.mutate(l)}>
                    <Badge tone={l.is_default ? "emerald" : "neutral"}>{l.is_default ? t("prl.default") : t("prl.setDefault")}</Badge>
                  </button>
                </Td>
                <Td><Badge tone={l.is_active ? "green" : "red"}>{l.is_active ? t("common.active") : t("common.inactive")}</Badge></Td>
                <Td className="text-right">
                  <Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => window.confirm(t("prl.confirmDelete").replace("{name}", l.name)) && remove.mutate(l.id)}><Trash2 className="h-3.5 w-3.5" /></Button>
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={newOpen} onClose={() => setNewOpen(false)} title={t("prl.new")}>
        <form onSubmit={(e: FormEvent) => { e.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="space-y-1.5"><Label htmlFor="pl-name">{t("field.name")}</Label>
            <Input id="pl-name" value={name} onChange={(e) => setName(e.target.value)} placeholder={t("prl.namePh")} required /></div>
          <label className="flex items-center gap-2 text-sm text-text-2">
            <input type="checkbox" checked={isDefault} onChange={(e) => setIsDefault(e.target.checked)} />
            {t("prl.makeDefault")}
          </label>
          <Button type="submit" className="w-full" disabled={!name || create.isPending}>
            {create.isPending ? t("common.saving") : t("common.create")}
          </Button>
        </form>
      </Dialog>

      {openId !== null && <RulesDialog id={openId} onClose={() => { setOpenId(null); refresh(); }} />}
    </div>
  );
}

function RulesDialog({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const detailQ = useQuery({ queryKey: ["pricelist", id], queryFn: () => pl.getPricelist(id) });
  const productsQ = useQuery({ queryKey: ["products", "all"], queryFn: () => listProducts({ page_size: 200 }) });
  const catsQ = useQuery({ queryKey: ["categories"], queryFn: () => listCategories() });

  const [target, setTarget] = useState("all");   // all | product | category
  const [refId, setRefId] = useState("");
  const [minQty, setMinQty] = useState("1");
  const [mode, setMode] = useState<"fixed" | "discount">("fixed");
  const [value, setValue] = useState("");
  const [error, setError] = useState("");

  const invalidate = () => { qc.invalidateQueries({ queryKey: ["pricelist", id] }); qc.invalidateQueries({ queryKey: ["pricelists"] }); };
  const add = useMutation({
    mutationFn: () => pl.addPricelistRule(id, {
      product_id: target === "product" ? Number(refId) : null,
      category_id: target === "category" ? Number(refId) : null,
      min_qty: Number(minQty || 0),
      mode, value: Number(value),
    }),
    onSuccess: () => { invalidate(); setValue(""); setRefId(""); setError(""); },
    onError: (e) => setError(apiError(e, t("prl.addFailed"))),
  });
  const del = useMutation({ mutationFn: (rid: number) => pl.removePricelistRule(rid), onSuccess: invalidate });

  const list = detailQ.data;
  const products = productsQ.data?.results ?? [];
  const cats = catsQ.data ?? [];

  return (
    <Dialog open onClose={onClose} title={list ? `${list.name} — ${t("prl.rules")}` : t("prl.rules")} className="max-w-2xl">
      {!list ? <TableSkeleton rows={3} /> : (
        <div className="space-y-4">
          {(list.rules ?? []).length === 0 ? (
            <p className="text-sm text-text-3">{t("prl.noRules")}</p>
          ) : (
            <Table>
              <THead><tr><Th>{t("prl.appliesTo")}</Th><Th>{t("prl.fromQty")}</Th><Th>{t("prl.rule")}</Th><Th /></tr></THead>
              <TBody>
                {list.rules!.map((r) => (
                  <tr key={r.id}>
                    <Td>{r.product_name ? r.product_name : r.category_name ? `${t("products.category")} : ${r.category_name}` : t("prl.all")}</Td>
                    <Td>{Number(r.min_qty)}</Td>
                    <Td>{r.mode === "discount" ? `−${Number(r.value)} %` : `${t("prl.fixed")} : ${formatTnd(r.value)}`}</Td>
                    <Td className="text-right"><Button size="sm" variant="ghost" aria-label={t("common.delete")} onClick={() => del.mutate(r.id)}><Trash2 className="h-3.5 w-3.5" /></Button></Td>
                  </tr>
                ))}
              </TBody>
            </Table>
          )}

          <form onSubmit={(e: FormEvent) => { e.preventDefault(); add.mutate(); }} className="space-y-3 rounded-md bg-surface-2 p-3">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5"><Label>{t("prl.appliesTo")}</Label>
                <Select value={target} onChange={(e) => { setTarget(e.target.value); setRefId(""); }}>
                  <option value="all">{t("prl.all")}</option>
                  <option value="product">{t("prl.oneProduct")}</option>
                  <option value="category">{t("prl.oneCategory")}</option>
                </Select></div>
              {target === "product" && (
                <div className="space-y-1.5"><Label>{t("products.product")}</Label>
                  <Select value={refId} onChange={(e) => setRefId(e.target.value)} required>
                    <option value="">{t("docs.select")}</option>
                    {products.map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
                  </Select></div>
              )}
              {target === "category" && (
                <div className="space-y-1.5"><Label>{t("products.category")}</Label>
                  <Select value={refId} onChange={(e) => setRefId(e.target.value)} required>
                    <option value="">{t("docs.select")}</option>
                    {cats.map((c: any) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </Select></div>
              )}
              <div className="space-y-1.5"><Label>{t("prl.fromQty")}</Label>
                <Input type="number" min="0" step="0.001" value={minQty} onChange={(e) => setMinQty(e.target.value)} /></div>
              <div className="space-y-1.5"><Label>{t("prl.rule")}</Label>
                <Select value={mode} onChange={(e) => setMode(e.target.value as "fixed" | "discount")}>
                  <option value="fixed">{t("prl.fixed")}</option>
                  <option value="discount">{t("prl.discount")}</option>
                </Select></div>
              <div className="space-y-1.5"><Label>{mode === "discount" ? t("prl.percentOff") : t("docs.price")}</Label>
                <Input type="number" min="0" step="0.001" value={value} onChange={(e) => setValue(e.target.value)} required /></div>
            </div>
            {error && <p className="text-sm text-danger">{error}</p>}
            <Button size="sm" type="submit" disabled={add.isPending || !value || (target !== "all" && !refId)}>
              <Plus className="h-3.5 w-3.5" /> {t("prl.addRule")}
            </Button>
          </form>
        </div>
      )}
    </Dialog>
  );
}
