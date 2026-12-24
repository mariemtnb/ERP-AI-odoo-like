import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Printer } from "lucide-react";
import { generateBarcodes, listProducts } from "@/api/catalog";
import { downloadBlob } from "@/api/reports";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";

/** Internal codes for products without a barcode, and printed labels. */
export function LabelsDialog({ onClose }: { onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [search, setSearch] = useState("");
  const [copies, setCopies] = useState<Record<number, string>>({});
  const [format, setFormat] = useState("a4");
  const [price, setPrice] = useState(true);
  const q = useQuery({ queryKey: ["products", "labels", search], queryFn: () => listProducts({ page_size: 100, is_active: true, ...(search && { search }) }) });
  const rows = q.data?.results ?? [];
  const items = Object.entries(copies).filter(([, n]) => Number(n) >= 1).map(([id, n]) => `${id}:${Math.floor(Number(n))}`);

  const generate = useMutation({ mutationFn: generateBarcodes, onSuccess: () => qc.invalidateQueries({ queryKey: ["products"] }) });
  const print = useMutation({ mutationFn: () => downloadBlob("/products/labels", { items: items.join(","), format, price: price ? "1" : "0" }, "etiquettes.pdf") });

  return (
    <Dialog open onClose={onClose} title={t("bc.labelsTitle")} className="max-w-2xl">
      <div className="space-y-4 text-sm">
        <div className="flex flex-wrap items-center gap-3">
          <Button variant="outline" loading={generate.isPending} onClick={() => generate.mutate()}>{t("bc.generate")}</Button>
          <span className="flex-1 text-xs text-text-3">{generate.isSuccess ? `${generate.data} ${t("bc.generated")}` : t("bc.generateHint")}</span>
        </div>
        <div className="flex gap-2">
          <Input placeholder={t("products.search")} aria-label={t("products.search")} value={search} onChange={(e) => setSearch(e.target.value)} />
          <Button variant="outline" className="shrink-0" onClick={() => setCopies((c) => ({ ...c, ...Object.fromEntries(rows.filter((p) => p.barcode).map((p) => [p.id, "1"])) }))}>{t("bc.oneEach")}</Button>
        </div>
        <ul className="max-h-72 divide-y divide-stroke-soft overflow-y-auto">
          {rows.map((p) => (
            <li key={p.id} className="flex items-center gap-3 py-2 pe-2">
              <span className="min-w-0 flex-1 truncate">{p.name} <span className="text-xs text-text-3">{p.sku}</span></span>
              <span className="font-mono text-xs text-text-3">{p.barcode ?? "—"}</span>
              <Input type="number" min="0" step="1" className="h-8 w-20 text-end" aria-label={`${t("bc.copies")} — ${p.name}`} placeholder="0"
                disabled={!p.barcode} value={copies[p.id] ?? ""} onChange={(e) => setCopies((c) => ({ ...c, [p.id]: e.target.value }))} />
            </li>
          ))}
        </ul>
        <div className="flex flex-wrap items-center gap-3">
          <Select className="w-auto" value={format} onChange={(e) => setFormat(e.target.value)} aria-label={t("bc.format")}>
            <option value="a4">{t("bc.format.a4")}</option>
            <option value="roll">{t("bc.format.roll")}</option>
          </Select>
          <label className="flex items-center gap-2"><input type="checkbox" checked={price} onChange={(e) => setPrice(e.target.checked)} />{t("bc.price")}</label>
          <Button className="ms-auto" disabled={items.length === 0} loading={print.isPending} onClick={() => print.mutate()}><Printer className="h-4 w-4" /> {t("bc.print")}</Button>
        </div>
        {(generate.isError || print.isError) && <p className="text-danger">{t("common.requestFailed")}</p>}
      </div>
    </Dialog>
  );
}
