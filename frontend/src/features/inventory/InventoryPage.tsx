import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { History } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { createMovement, listMovements } from "@/api/inventory";
import { listProducts } from "@/api/catalog";
import { listWarehouses, transferStock } from "@/api/crm";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { TableSkeleton } from "@/components/ui/skeleton";
import { FilterBar, Pager, useServerFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { useAuth } from "@/features/auth/AuthContext";
import { dateTimeLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { StockList } from "./StockList";
import { RoutesCard } from "@/features/inventory/RoutesCard";

const typeTone: Record<string, string> = { in: "green", out: "red", adjustment: "manager" };

function TransferCard({
  warehouses,
  products,
}: {
  warehouses: import("@/types").Warehouse[];
  products: import("@/types").Product[];
}) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [form, setForm] = useState({ product: "", from: "", to: "", quantity: "" });
  const [error, setError] = useState("");

  const mutation = useMutation({
    mutationFn: () =>
      transferStock({
        product: Number(form.product),
        from_warehouse: Number(form.from),
        to_warehouse: Number(form.to),
        quantity: form.quantity,
      }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["movements"] });
      qc.invalidateQueries({ queryKey: ["products"] });
      setForm((f) => ({ ...f, quantity: "" }));
      setError("");
    },
    onError: (e: any) =>
      setError(e?.response?.data?.detail ?? t("inv.transferFailed")),
  });

  const set = (k: keyof typeof form) => (e: { target: { value: string } }) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));

  return (
    <Card>
      <CardHeader>
        <CardTitle>{t("inv.transfer")}</CardTitle>
      </CardHeader>
      <CardContent>
        <form
          className="space-y-3"
          onSubmit={(e) => {
            e.preventDefault();
            mutation.mutate();
          }}
        >
          <Select value={form.product} onChange={set("product")} required aria-label={t("products.product")}>
            <option value="">{t("docs.productPlaceholder")}</option>
            {products.map((p) => (
              <option key={p.id} value={p.id}>{p.sku} — {p.name}</option>
            ))}
          </Select>
          <div className="grid grid-cols-2 gap-3">
            <Select value={form.from} onChange={set("from")} required aria-label={t("inv.from")}>
              <option value="">{t("inv.from")}</option>
              {warehouses.map((w) => (
                <option key={w.id} value={w.id}>{w.name}</option>
              ))}
            </Select>
            <Select value={form.to} onChange={set("to")} required aria-label={t("inv.to")}>
              <option value="">{t("inv.to")}</option>
              {warehouses.map((w) => (
                <option key={w.id} value={w.id}>{w.name}</option>
              ))}
            </Select>
          </div>
          <Input
            type="number"
            step="0.001"
            min="0.001"
            placeholder={t("inv.quantity")}
            value={form.quantity}
            onChange={set("quantity")}
            required
            aria-label={t("inv.quantity")}
          />
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={mutation.isPending}>
            {mutation.isPending ? t("inv.transferring") : t("inv.transferBtn")}
          </Button>
        </form>
      </CardContent>
    </Card>
  );
}

export default function InventoryPage() {
  const { user } = useAuth();
  const { t } = useI18n();
  const canWrite = user!.role !== "employee";
  const [url, setUrl] = useSearchParams();
  const tab = url.get("tab") ?? "list";
  const tabs = [
    { value: "list", label: t("stk.tab.list") },
    ...(canWrite ? [{ value: "move", label: t("stk.tab.move") }] : []),
    { value: "history", label: t("inv.history") },
  ];
  return (
    <div className="space-y-5">
      <Segmented id="inv-tab" value={tab} options={tabs} onChange={(v) => setUrl(v === "list" ? {} : { tab: v })} />
      {tab === "list" && <StockList onMove={canWrite ? (id) => setUrl({ tab: "move", product: String(id) }) : undefined} />}
      {tab === "move" && canWrite && <MovementForms key={url.get("product") ?? ""} product={url.get("product") ?? ""} />}
      {tab === "history" && <MovementHistory />}
    </div>
  );
}

/** Add, remove or move stock by hand, and the products that run low. */
function MovementForms({ product }: { product: string }) {
  const { t } = useI18n();
  const canWrite = true;
  const qc = useQueryClient();
  const { data: lowStock } = useQuery({
    queryKey: ["products", "low"],
    queryFn: () => listProducts({ low_stock: "true", is_active: "true", page_size: 100 }),
  });
  const { data: products } = useQuery({
    queryKey: ["products", "all"],
    queryFn: () => listProducts({ page_size: 100, is_active: "true" }),
  });
  const { data: warehouses = [] } = useQuery({
    queryKey: ["warehouses"],
    queryFn: listWarehouses,
  });

  const [form, setForm] = useState({ product, movement_type: "in", quantity: "", reason: "", warehouse: "" });
  const [error, setError] = useState("");

  const mutation = useMutation({
    mutationFn: () =>
      createMovement({
        product: Number(form.product),
        movement_type: form.movement_type,
        quantity: form.quantity,
        reason: form.reason,
        ...(form.warehouse ? { warehouse: Number(form.warehouse) } : {}),
      } as any),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["movements"] });
      qc.invalidateQueries({ queryKey: ["products"] });
      setForm((f) => ({ ...f, quantity: "", reason: "" }));
      setError("");
    },
    onError: (err: any) => {
      const data = err?.response?.data;
      setError(
        data ? Object.values(data).flat().join(" ") : t("inv.recordFailed")
      );
    },
  });

  function submit(e: FormEvent) {
    e.preventDefault();
    mutation.mutate();
  }

  return (
    <div className="space-y-6">
      <p className="text-sm text-text-3">
        {t("inv.intro")}
      </p>

      <div className="grid gap-6 lg:grid-cols-3">
        {canWrite && (
          <Card>
            <CardHeader>
              <CardTitle>{t("inv.record")}</CardTitle>
            </CardHeader>
            <CardContent>
              <form onSubmit={submit} className="space-y-3">
                <div className="space-y-1.5">
                  <Label htmlFor="product">{t("field.product")}</Label>
                  <Select
                    id="product"
                    value={form.product}
                    onChange={(e) => setForm((f) => ({ ...f, product: e.target.value }))}
                    required
                  >
                    <option value="">{t("inv.selectProduct")}</option>
                    {products?.results.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.sku} — {p.name} ({t("stk.left").replace("{n}", String(Number(p.quantity_in_stock)))})
                      </option>
                    ))}
                  </Select>
                </div>
                <div className="grid grid-cols-2 gap-3">
                  <div className="space-y-1.5">
                    <Label htmlFor="movement_type">{t("inv.type")}</Label>
                    <Select
                      id="movement_type"
                      value={form.movement_type}
                      onChange={(e) =>
                        setForm((f) => ({ ...f, movement_type: e.target.value }))
                      }
                    >
                      <option value="in">{t("inv.typeIn")}</option>
                      <option value="out">{t("inv.typeOut")}</option>
                      <option value="adjustment">{t("inv.typeAdj")}</option>
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label htmlFor="quantity">{t("inv.quantity")}</Label>
                    <Input
                      id="quantity"
                      type="number"
                      step="0.001"
                      value={form.quantity}
                      onChange={(e) => setForm((f) => ({ ...f, quantity: e.target.value }))}
                      required
                    />
                  </div>
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="warehouse">{t("inv.warehouse")}</Label>
                  <Select
                    id="warehouse"
                    value={form.warehouse}
                    onChange={(e) => setForm((f) => ({ ...f, warehouse: e.target.value }))}
                  >
                    {warehouses.filter((w) => w.is_active).map((w) => (
                      <option key={w.id} value={w.is_default ? "" : w.id}>
                        {w.name}{w.is_default ? ` ${t("inv.default")}` : ""}
                      </option>
                    ))}
                  </Select>
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="reason">{t("inv.reason")}</Label>
                  <Input
                    id="reason"
                    value={form.reason}
                    onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))}
                    placeholder={t("inv.reasonPlaceholder")}
                  />
                </div>
                {error && <p className="text-sm text-danger">{error}</p>}
                <Button type="submit" className="w-full" disabled={mutation.isPending}>
                  {mutation.isPending ? t("common.saving") : t("inv.recordBtn")}
                </Button>
              </form>
            </CardContent>
          </Card>
        )}

        {canWrite && warehouses.length > 1 && (
          <TransferCard warehouses={warehouses} products={products?.results ?? []} />
        )}

        <Card className={canWrite ? (warehouses.length > 1 ? "" : "lg:col-span-2") : "lg:col-span-3"}>
          <CardHeader>
            <CardTitle>
              {t("inv.lowStock")}{" "}
              {lowStock && lowStock.count > 0 && (
                <Badge tone="red" className="ml-1">{lowStock.count}</Badge>
              )}
            </CardTitle>
          </CardHeader>
          <CardContent>
            {!lowStock || lowStock.count === 0 ? (
              <p className="text-sm text-text-2">{t("inv.noLow")}</p>
            ) : (
              <ul className="divide-y divide-stroke-soft text-sm">
                {lowStock.results.map((p) => (
                  <li key={p.id} className="flex justify-between py-2">
                    <span>
                      <span className="font-mono text-xs text-text-2">{p.sku}</span>{" "}
                      {p.name}
                    </span>
                    <span className="text-danger">
                      {Number(p.quantity_in_stock)} / {t("inv.min")} {Number(p.min_stock_level)}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      </div>

      {canWrite && <RoutesCard warehouses={warehouses} />}
    </div>
  );
}

function MovementHistory() {
  const { t, lang } = useI18n();
  const sourceLabel = (type: string) => { const k = `inv.src.${type}`; const x = t(k); return x === k ? type || "—" : x; };
  const filter = useServerFilter();
  const { data: movements, isLoading } = useQuery({ queryKey: ["movements", filter.params], queryFn: () => listMovements(filter.params), placeholderData: (p) => p });
  const { data: warehouses = [] } = useQuery({ queryKey: ["warehouses"], queryFn: listWarehouses });
  return (
    <div>
      <p className="mb-4 text-sm text-text-3">{t("inv.intro")}</p>
      <FilterBar {...filter.bar} count={movements?.count} defs={[
        { key: "search", type: "search", label: t("flt.search") },
        { key: "movement_type", type: "select", label: t("inv.type"), options: ["in", "out", "adjustment"].map((v) => ({ value: v, label: t(`inv.mt.${v}`) })) },
        { key: "warehouse", type: "select", label: t("inv.warehouse"), options: warehouses.map((w) => ({ value: String(w.id), label: w.name })) },
        { key: "from", type: "date", label: t("flt.from") },
        { key: "to", type: "date", label: t("flt.to") },
      ]} />
        {isLoading ? (
        <TableSkeleton rows={6} />
      ) : movements!.results.length === 0 ? (
        <EmptyState
          icon={History}
          title={t("inv.noMovements")}
          hint={t("inv.noMovementsHint")}
        />
      ) : (
        <Table filter={false}>
          <THead>
            <tr>
              <Th>{t("common.date")}</Th>
              <Th>{t("field.product")}</Th>
              <Th>{t("inv.type")}</Th>
              <Th className="text-right">{t("docs.qty")}</Th>
              <Th>{t("inv.warehouse")}</Th>
              <Th>{t("inv.reason")}</Th>
              <Th>{t("inv.source")}</Th>
              <Th>{t("docs.col.by")}</Th>
            </tr>
          </THead>
          <TBody>
            {movements!.results.map((m) => (
              <tr key={m.id}>
                <Td className="whitespace-nowrap text-xs text-text-2">
                  {dateTimeLabel(m.created_at, lang)}
                </Td>
                <Td>
                  <span className="font-mono text-xs text-text-2">{m.product_sku}</span>{" "}
                  {m.product_name}
                </Td>
                <Td>
                  <Badge tone={typeTone[m.movement_type]}>{t(`inv.mt.${m.movement_type}`)}</Badge>
                </Td>
                <Td className="text-right">{Number(m.quantity)}</Td>
                <Td className="text-text-2">{m.warehouse_name ?? "—"}</Td>
                <Td className="text-text-2">{m.reason || "—"}</Td>
                <Td className="text-text-2">{sourceLabel(m.reference_type)}</Td>
                <Td className="text-xs text-text-2">{m.created_by_email}</Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      <Pager page={filter.page} count={movements?.count ?? 0} onPage={filter.setPage} />
    </div>
  );
}
