import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Input } from "@/components/ui/input";
import { useI18n } from "@/lib/i18n";
import { listProducts } from "@/api/catalog";

export interface Pick { id: number; name: string; hint?: string }

/** Choose one record by typing part of its name: works however long the list is. */
export function SearchPick({ id, load, cacheKey, value, onChange, label }: {
  id: string; label?: string; cacheKey: unknown[]; load: (search: string) => Promise<Pick[]>; value: Pick | null; onChange: (v: Pick | null) => void;
}) {
  const { t } = useI18n();
  const [search, setSearch] = useState("");
  const [open, setOpen] = useState(false);
  const q = useQuery({ queryKey: ["pick", ...cacheKey, search], queryFn: () => load(search), enabled: open && !value, placeholderData: (p) => p });
  if (value) {
    return (
      <div className="flex h-10 items-center justify-between gap-2 rounded-md bg-surface-2 px-3.5 text-sm">
        <span className="truncate">{value.name}{value.hint && <span className="ms-2 text-xs text-text-3">{value.hint}</span>}</span>
        <button type="button" className="shrink-0 text-xs text-accent-strong hover:underline" onClick={() => { onChange(null); setOpen(true); }}>{t("pick.change")}</button>
      </div>
    );
  }
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false); }}>
      <Input id={id} aria-label={label} autoComplete="off" placeholder={t("pick.search")} value={search} onFocus={() => setOpen(true)} onChange={(e) => { setSearch(e.target.value); setOpen(true); }} />
      {open && q.data && (
        <div className="absolute inset-x-0 top-11 z-30 max-h-60 overflow-auto rounded-md bg-surface-3 py-1 shadow-2">
          {q.data.map((o) => (
            <button key={o.id} type="button" className="block w-full px-3.5 py-2 text-start text-sm hover:bg-surface-2" onClick={() => { onChange(o); setSearch(""); setOpen(false); }}>
              {o.name}{o.hint && <span className="ms-2 text-xs text-text-3">{o.hint}</span>}
            </button>
          ))}
          {!q.data.length && <p className="px-3.5 py-2 text-sm text-text-3">{t("pick.none")}</p>}
        </div>
      )}
    </div>
  );
}

export function ProductPick({ id, label, value, onChange, not = [] }: { id: string; label?: string; value: Pick | null; onChange: (v: Pick | null) => void; not?: number[] }) {
  return <SearchPick id={id} label={label} value={value} onChange={onChange} cacheKey={["product", ...not]}
    load={async (search) => (await listProducts({ search, page_size: 20, is_active: "true" })).results.filter((p) => !not.includes(p.id)).map((p) => ({ id: p.id, name: p.name, hint: `${p.sku} · ${Number(p.quantity_in_stock)} ${p.unit}` }))} />;
}
