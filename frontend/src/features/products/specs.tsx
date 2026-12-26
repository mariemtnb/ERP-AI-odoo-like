import { useState } from "react";
import { Plus, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import type { Category, Product, SpecField } from "@/types";

const choice = (name: string, options: string): SpecField => ({ name, type: "choice", unit: "", options: options.split("|") });
const number = (name: string, unit: string): SpecField => ({ name, type: "number", unit, options: [] });
const text = (name: string): SpecField => ({ name, type: "text", unit: "", options: [] });
const COLOURS = "Blanc|Noir|Gris|Inox|Beige|Marron|Rouge|Bleu|Vert";

/** Ready-made lists of specifications for common trades; every one can be changed after choosing it. */
export const TEMPLATES: Record<string, SpecField[]> = {
  appliance: [text("Marque"), number("Capacité", "kg"), choice("Couleur", COLOURS), choice("Matière", "Inox|Plastique|Acier émaillé|Verre"), choice("Classe énergétique", "A|B|C|D|E|F|G"), number("Puissance", "W")],
  wood: [choice("Type", "MDF|Stratifié|Mélaminé|Contreplaqué|Bois massif|Blinze"), choice("Couleur", "Blanc|Chêne|Hêtre|Noyer|Wengé|Noir|Gris"), number("Épaisseur", "mm"), number("Longueur", "cm"), number("Largeur", "cm"), text("Marque")],
  clothes: [choice("Taille", "XS|S|M|L|XL|XXL"), choice("Couleur", COLOURS), choice("Matière", "Coton|Polyester|Laine|Lin|Cuir"), text("Marque")],
  electronics: [text("Marque"), text("Modèle"), number("Mémoire", "Go"), choice("Couleur", COLOURS), number("Garantie", "mois")],
  food: [text("Marque"), number("Poids net", "g"), choice("Conservation", "Ambiante|Frais|Surgelé"), text("Origine")],
};

/** "Capacité 8 kg · Couleur Blanc" */
export function specText(p: Pick<Product, "specs" | "category">, categories: Category[] = []) {
  const fields = categories.find((c) => c.id === p.category)?.spec_fields ?? [];
  const order = (k: string) => { const i = fields.findIndex((f) => f.name === k); return i < 0 ? 99 : i; };
  return Object.entries(p.specs ?? {}).sort(([a], [b]) => order(a) - order(b))
    .map(([k, v]) => `${k} ${v}${unitOf(fields, k)}`).join(" · ");
}
const unitOf = (fields: SpecField[], k: string) => { const u = fields.find((f) => f.name === k)?.unit; return u ? ` ${u}` : ""; };

/** The specifications of one product: those of its category, plus any it has of its own. */
export function SpecInputs({ fields, value, onChange }: { fields: SpecField[]; value: Record<string, string>; onChange: (v: Record<string, string>) => void }) {
  const { t } = useI18n();
  const [name, setName] = useState("");
  const own = Object.keys(value).filter((k) => !fields.some((f) => f.name === k));
  const set = (k: string, v: string) => onChange({ ...value, [k]: v });
  const add = () => { const n = name.trim(); if (n && !(n in value)) set(n, ""); setName(""); };
  return (
    <div className="space-y-3">
      <div className="grid gap-4 sm:grid-cols-2">
        {fields.map((f, i) => (
          <div key={f.name} className="space-y-1.5">
            <Label htmlFor={`spec-${i}`} data-help="spc.value">{f.name}{f.unit ? ` (${f.unit})` : ""}</Label>
            {/* A list, but another value can still be typed. */}
            <Input id={`spec-${i}`} type={f.type === "number" ? "number" : "text"} step="any" maxLength={200} list={f.type === "choice" ? `spec-l${i}` : undefined} value={value[f.name] ?? ""} onChange={(e) => set(f.name, e.target.value)} />
            {f.type === "choice" && <datalist id={`spec-l${i}`}>{(f.options ?? []).map((o) => <option key={o} value={o} />)}</datalist>}
          </div>
        ))}
        {own.map((k) => (
          <div key={k} className="space-y-1.5"><Label htmlFor={`own-${k}`} data-help="spc.value">{k}</Label>
            <div className="flex gap-1"><Input id={`own-${k}`} maxLength={200} value={value[k]} onChange={(e) => set(k, e.target.value)} />
              <Button type="button" variant="ghost" size="icon" aria-label={t("common.delete")} onClick={() => { const { [k]: _, ...rest } = value; onChange(rest); }}><Trash2 className="h-3.5 w-3.5" /></Button></div></div>
        ))}
      </div>
      <div className="flex max-w-lg gap-2">
        <Input aria-label={t("spc.addOne")} placeholder={t("spc.addPh")} maxLength={60} value={name} onChange={(e) => setName(e.target.value)} onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); add(); } }} />
        <Button type="button" variant="secondary" disabled={!name.trim()} onClick={add}><Plus className="h-4 w-4" /> {t("spc.addOne")}</Button>
      </div>
    </div>
  );
}

/** Which specifications the products of a category have. */
export function SpecEditor({ value, onChange }: { value: SpecField[]; onChange: (v: SpecField[]) => void }) {
  const { t } = useI18n();
  const patch = (i: number, p: Partial<SpecField>) => onChange(value.map((f, j) => (j === i ? { ...f, ...p } : f)));
  return (
    <div className="space-y-3">
      <div className="space-y-1.5"><Label htmlFor="spc-tpl">{t("spc.template")}</Label>
        <Select id="spc-tpl" value="" onChange={(e) => { const have = new Set(value.map((f) => f.name)); onChange([...value, ...TEMPLATES[e.target.value].filter((f) => !have.has(f.name))]); }}>
          <option value="" disabled>{t("spc.chooseTemplate")}</option>
          {Object.keys(TEMPLATES).map((k) => <option key={k} value={k}>{t(`spc.tpl.${k}`)}</option>)}
        </Select></div>
      {value.map((f, i) => (
        <div key={i} className="grid grid-cols-[1fr_8rem_5rem_auto] items-end gap-2 rounded-md bg-surface-2/60 p-2">
          <Input aria-label={t("spc.name")} placeholder={t("spc.name")} required maxLength={60} value={f.name} onChange={(e) => patch(i, { name: e.target.value })} />
          <Select aria-label={t("spc.type")} value={f.type} onChange={(e) => patch(i, { type: e.target.value as SpecField["type"] })}>
            {["text", "number", "choice"].map((k) => <option key={k} value={k}>{t(`spc.type.${k}`)}</option>)}
          </Select>
          <Input aria-label={t("spc.unit")} placeholder={t("spc.unit")} maxLength={20} value={f.unit ?? ""} onChange={(e) => patch(i, { unit: e.target.value })} />
          <Button type="button" variant="ghost" size="icon" aria-label={t("common.delete")} onClick={() => onChange(value.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button>
          {f.type === "choice" && <Input className="col-span-4" aria-label={t("spc.options")} placeholder={t("spc.options")} value={(f.options ?? []).join(", ")}
            onChange={(e) => patch(i, { options: e.target.value.split(/,\s?/) })} onBlur={() => patch(i, { options: (f.options ?? []).map((o) => o.trim()).filter(Boolean) })} />}
        </div>
      ))}
      <Button type="button" size="sm" variant="secondary" onClick={() => onChange([...value, { name: "", type: "text", unit: "", options: [] }])}><Plus className="h-3.5 w-3.5" /> {t("spc.addOne")}</Button>
    </div>
  );
}
