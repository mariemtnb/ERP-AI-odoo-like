import { useEffect, useRef, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { ImageOff, ImagePlus, Trash2 } from "lucide-react";
import { productImage } from "@/api/catalog";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { useI18n } from "@/lib/i18n";
import type { Product } from "@/types";

/** A blob as an address the page can show, freed when it is no longer used. */
function useObjectUrl(blob: Blob | null | undefined) {
  const [url, setUrl] = useState("");
  useEffect(() => {
    if (!blob) { setUrl(""); return; }
    const u = URL.createObjectURL(blob);
    setUrl(u);
    return () => URL.revokeObjectURL(u);
  }, [blob]);
  return url;
}

function usePicture(p: Pick<Product, "id" | "image">, size: "small" | "large", enabled = true) {
  const { data } = useQuery({ queryKey: ["product-image", p.id, p.image, size], queryFn: () => productImage(p.id, size), enabled: enabled && !!p.image, staleTime: Infinity });
  return useObjectUrl(data);
}

/** Small picture in a table; a click shows it large. */
export function ProductThumb({ product }: { product: Pick<Product, "id" | "image" | "name"> }) {
  const { t } = useI18n();
  const [open, setOpen] = useState(false);
  const small = usePicture(product, "small");
  const large = usePicture(product, "large", open);
  if (!product.image) return <span className="flex h-11 w-11 items-center justify-center rounded-md bg-surface-2 text-text-3"><ImageOff className="h-4 w-4" aria-label={t("img.none")} /></span>;
  return (
    <span onClick={(e) => e.stopPropagation()}>
      <button type="button" aria-label={t("img.enlarge")} onClick={() => setOpen(true)} className="block h-11 w-11 overflow-hidden rounded-md bg-surface-2 ring-1 ring-stroke-soft transition-shadow hover:ring-2 hover:ring-accent">
        {small && <img src={small} alt={product.name} className="h-full w-full object-cover" />}
      </button>
      <Dialog open={open} onClose={() => setOpen(false)} title={product.name} className="max-w-4xl">
        {(large || small) && <img src={large || small} alt={product.name} className="mx-auto max-h-[70vh] w-auto max-w-full rounded-md object-contain" />}
      </Dialog>
    </span>
  );
}

/** Redraws a photo as JPEG no larger than `max` pixels: small files, upright, without the place it was taken. */
async function shrink(file: Blob, max: number): Promise<Blob> {
  const img = await createImageBitmap(file, { imageOrientation: "from-image" });
  const scale = Math.min(1, max / Math.max(img.width, img.height));
  const canvas = document.createElement("canvas");
  canvas.width = Math.max(1, Math.round(img.width * scale));
  canvas.height = Math.max(1, Math.round(img.height * scale));
  const ctx = canvas.getContext("2d")!;
  ctx.fillStyle = "#fff";
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
  img.close();
  return new Promise((ok, no) => canvas.toBlob((b) => (b ? ok(b) : no(new Error("image"))), "image/jpeg", 0.85));
}

/** undefined = unchanged, null = remove, otherwise the new picture. */
export type PictureChange = { file: Blob; thumb: Blob } | null | undefined;

export function PictureField({ product, value, onChange }: { product?: Product; value: PictureChange; onChange: (v: PictureChange) => void }) {
  const { t } = useI18n();
  const [error, setError] = useState("");
  const input = useRef<HTMLInputElement>(null);
  const current = usePicture(product ?? { id: 0, image: null }, "large", value === undefined);
  const picked = useObjectUrl(value?.file);
  const url = value === undefined ? current : picked;
  const pick = async (file?: File) => {
    if (!file) return;
    setError("");
    try { onChange({ file: await shrink(file, 1400), thumb: await shrink(file, 160) }); } catch { setError(t("img.bad")); }
  };
  return (
    <div className="flex items-center gap-4">
      <div className="flex h-24 w-24 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-text-3">
        {url ? <img src={url} alt="" className="h-full w-full object-cover" /> : <ImagePlus className="h-6 w-6" />}
      </div>
      <div className="space-y-1.5">
        <p className="text-[13px] font-medium text-text-2">{t("img.label")}</p>
        {/* The browser's own file button would be in the browser's language. */}
        <input ref={input} id="p-img" type="file" accept="image/*" hidden onChange={(e) => { pick(e.target.files?.[0]); e.target.value = ""; }} />
        <Button type="button" size="sm" variant="secondary" onClick={() => input.current?.click()}><ImagePlus className="h-3.5 w-3.5" /> {t(url ? "img.change" : "img.choose")}</Button>
        {url && <Button type="button" size="sm" variant="ghost" onClick={() => onChange(product?.image ? null : undefined)}><Trash2 className="h-3.5 w-3.5" /> {t("img.remove")}</Button>}
        {error && <p role="alert" className="text-xs text-danger">{error}</p>}
      </div>
    </div>
  );
}
