import { useEffect, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Trash2 } from "lucide-react";
import { getPayrollSettings, updatePayrollSettings, type AbsenceType, type LabourSettings } from "@/api/labourLaw";
import { listItems, listSchemes, saveItem, saveScheme, type PayrollItem, type SocialScheme } from "@/api/workTime";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { FilterBar, matchesText, useListFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { percentLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

const pct = (n: number) => String(Math.round(n * 1e6) / 1e4);

/** Saves part of the payroll settings and says whether it worked. */
function useSaveSettings() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [msg, setMsg] = useState("");
  const save = useMutation({
    mutationFn: (input: Partial<LabourSettings>) => updatePayrollSettings(input),
    onSuccess: () => { for (const k of ["payroll-settings", "social-schemes", "pay-simulate"]) qc.invalidateQueries({ queryKey: [k] }); setMsg(t("ll.saved")); },
    onError: (e) => setMsg(apiError(e, t("pay.couldNotSave"))),
  });
  return { save, msg };
}

/* ─────────────── CNSS / CNRPS ─────────────── */

const RATES = [
  ["cnss_employee_rate", "sc.cnssEmployee"], ["cnss_employer_rate", "sc.cnssEmployer"],
  ["job_loss_employee_rate", "sc.jobEmployee"], ["job_loss_employer_rate", "sc.jobEmployer"],
] as const;

export function SchemesTab() {
  const { t, lang } = useI18n();
  const settings = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const schemes = useQuery({ queryKey: ["social-schemes"], queryFn: listSchemes });
  const { save, msg } = useSaveSettings();
  const [rates, setRates] = useState<Record<string, string>>({});
  const [dialog, setDialog] = useState<"new" | SocialScheme | null>(null);
  const list = useListFilter(schemes.data, {
    q: (s, v) => matchesText(v, s.name, s.category, s.source),
    fund: (s, v) => s.fund === v,
    confirm: (s, v) => s.to_confirm === (v === "1"),
  });
  useEffect(() => { if (settings.data) setRates(Object.fromEntries(RATES.map(([k]) => [k, pct(settings.data[k])]))); }, [settings.data]);
  if (!schemes.data || !settings.data) return <TableSkeleton rows={6} />;

  return (
    <div className="space-y-6">
      <form className="max-w-3xl space-y-3" onSubmit={(e: FormEvent) => { e.preventDefault(); save.mutate(Object.fromEntries(RATES.map(([k]) => [k, Number(rates[k]) / 100]))); }}>
        <h3 className="font-semibold">{t("sc.general")}</h3>
        <div className="grid gap-4 sm:grid-cols-2">
          {RATES.map(([k, label]) => (
            <div key={k} className="space-y-1.5"><Label htmlFor={`r-${k}`}>{t(label)}</Label>
              <Input id={`r-${k}`} type="number" min="0" max="100" step="0.01" required value={rates[k] ?? ""} onChange={(e) => setRates({ ...rates, [k]: e.target.value })} /></div>
          ))}
        </div>
        <div className="flex items-center gap-3"><Button type="submit" disabled={save.isPending}>{t("common.save")}</Button>{msg && <span role="status" className="text-sm text-text-2">{msg}</span>}</div>
      </form>

      <section>
        <p className="mb-3 text-sm text-text-2">{t("sc.intro")}</p>
        <FilterBar {...list.bar} defs={[
          { key: "q", type: "search", label: t("flt.search") },
          { key: "fund", type: "select", label: t("sc.fund"), options: [{ value: "cnss", label: "CNSS" }, { value: "cnrps", label: "CNRPS" }] },
          { key: "confirm", type: "select", label: t("sc.toConfirm"), options: [{ value: "1", label: t("common.yes") }, { value: "0", label: t("common.no") }] },
        ]}><Button onClick={() => setDialog("new")}><Plus className="h-4 w-4" /> {t("sc.new")}</Button></FilterBar>
        <Table filter={false}>
          <THead><tr><Th>{t("sc.fund")}</Th><Th>{t("sc.name")}</Th><Th>{t("sc.category")}</Th><Th className="text-end">{t("sc.employee")}</Th><Th className="text-end">{t("sc.employer")}</Th><Th>{t("sc.base")}</Th><Th /></tr></THead>
          <TBody>
            {list.rows.map((s) => (
              <tr key={s.id} className={s.is_active ? "" : "opacity-50"}>
                <Td>{s.fund.toUpperCase()}</Td>
                <Td className="font-medium">{s.name}{s.to_confirm && <Badge tone="amber" className="ms-2">{t("sc.toConfirm")}</Badge>}
                  {s.source && <div className="max-w-md text-xs font-normal text-text-3">{s.source}</div>}</Td>
                <Td>{s.category || "—"}</Td>
                <Td className="text-end">{percentLabel(s.employee_rate, lang)}</Td><Td className="text-end">{percentLabel(s.employer_rate, lang)}</Td>
                <Td>{s.base_mode === "fixed" ? formatTnd(s.fixed_base ?? 0) : t(`sc.base.${s.components.some((c) => c.base === "permanent") ? "permanent" : "gross"}`)}</Td>
                <Td className="text-end">{!s.uses_settings && <Button size="sm" variant="ghost" aria-label={t("common.edit")} onClick={() => setDialog(s)}><Pencil className="h-3.5 w-3.5" /></Button>}</Td>
              </tr>
            ))}
          </TBody>
        </Table>
      </section>
      <Dialog open={dialog !== null} onClose={() => setDialog(null)} title={t(dialog === "new" ? "sc.new" : "sc.edit")} className="max-w-3xl">
        {dialog && <SchemeForm scheme={dialog === "new" ? null : dialog} onDone={() => setDialog(null)} />}
      </Dialog>
    </div>
  );
}

function SchemeForm({ scheme, onDone }: { scheme: SocialScheme | null; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [f, setF] = useState({
    fund: scheme?.fund ?? ("cnss" as "cnss" | "cnrps"), name: scheme?.name ?? "", category: scheme?.category ?? "", base_mode: scheme?.base_mode ?? ("salary" as "salary" | "fixed"),
    fixed_base: scheme?.fixed_base ? String(scheme.fixed_base) : "", source: scheme?.source ?? "", confirmed: scheme ? !scheme.to_confirm : false, is_active: scheme?.is_active ?? true,
  });
  const [parts, setParts] = useState((scheme?.components ?? [{ label: "", employee_rate: 0, employer_rate: 0, base: "gross" as const }])
    .map((c) => ({ ...c, employee_rate: String(c.employee_rate), employer_rate: String(c.employer_rate) })));
  const [error, setError] = useState("");
  const part = (i: number, patch: object) => setParts(parts.map((p, j) => (j === i ? { ...p, ...patch } : p)));
  const save = useMutation({
    mutationFn: () => {
      const { confirmed, ...rest } = f;
      return saveScheme(scheme?.id ?? null, {
        ...rest, to_confirm: !confirmed, fixed_base: f.base_mode === "fixed" ? Number(f.fixed_base) : null,
        components: parts.map((p) => ({ ...p, employee_rate: Number(p.employee_rate), employer_rate: Number(p.employer_rate) })),
      });
    },
    onSuccess: () => { for (const k of ["social-schemes", "pay-simulate", "employees"]) qc.invalidateQueries({ queryKey: [k] }); onDone(); },
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));

  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5"><Label htmlFor="sc-fund">{t("sc.fund")}</Label><Select id="sc-fund" value={f.fund} onChange={set("fund")}><option value="cnss">CNSS</option><option value="cnrps">CNRPS</option></Select></div>
        <div className="space-y-1.5"><Label htmlFor="sc-cat">{t("sc.category")}</Label><Input id="sc-cat" maxLength={60} value={f.category} onChange={set("category")} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="sc-name">{t("sc.name")}</Label><Input id="sc-name" required maxLength={150} value={f.name} onChange={set("name")} /></div>
        <div className="space-y-1.5"><Label htmlFor="sc-mode">{t("sc.base")}</Label>
          <Select id="sc-mode" value={f.base_mode} onChange={set("base_mode")}><option value="salary">{t("sc.base.gross")}</option><option value="fixed">{t("sc.base.fixed")}</option></Select></div>
        {f.base_mode === "fixed" && <div className="space-y-1.5"><Label htmlFor="sc-fixed">{t("sc.fixedBase")}</Label><Input id="sc-fixed" type="number" min="0" step="0.001" required value={f.fixed_base} onChange={set("fixed_base")} /></div>}
      </div>
      <Table filter={false}>
        <THead><tr><Th>{t("sc.component")}</Th><Th>{t("sc.employee")}</Th><Th>{t("sc.employer")}</Th><Th>{t("sc.base")}</Th><Th /></tr></THead>
        <TBody>
          {parts.map((p, i) => (
            <tr key={i}>
              <Td className="px-2"><Input aria-label={t("sc.component")} required maxLength={80} value={p.label} onChange={(e) => part(i, { label: e.target.value })} /></Td>
              <Td className="px-2"><Input aria-label={t("sc.employee")} type="number" min="0" max="100" step="0.01" required className="w-24" value={p.employee_rate} onChange={(e) => part(i, { employee_rate: e.target.value })} /></Td>
              <Td className="px-2"><Input aria-label={t("sc.employer")} type="number" min="0" max="100" step="0.01" required className="w-24" value={p.employer_rate} onChange={(e) => part(i, { employer_rate: e.target.value })} /></Td>
              <Td className="px-2"><Select aria-label={t("sc.base")} value={p.base} onChange={(e) => part(i, { base: e.target.value })}><option value="gross">{t("sc.base.gross")}</option><option value="permanent">{t("sc.base.permanent")}</option></Select></Td>
              <Td className="px-2"><Button type="button" size="sm" variant="ghost" aria-label={t("common.delete")} disabled={parts.length < 2} onClick={() => setParts(parts.filter((_, j) => j !== i))}><Trash2 className="h-3.5 w-3.5" /></Button></Td>
            </tr>
          ))}
        </TBody>
      </Table>
      <Button type="button" size="sm" variant="secondary" onClick={() => setParts([...parts, { label: "", employee_rate: "0", employer_rate: "0", base: "gross" }])}><Plus className="h-3.5 w-3.5" /> {t("sc.addComponent")}</Button>
      <div className="space-y-1.5"><Label htmlFor="sc-src">{t("sc.source")}</Label><Input id="sc-src" maxLength={255} value={f.source} onChange={set("source")} /></div>
      <div className="flex flex-wrap gap-5 text-sm text-text-2">
        <label className="flex items-center gap-2"><input type="checkbox" checked={f.confirmed} onChange={(e) => setF({ ...f, confirmed: e.target.checked })} /> {t("sc.confirmed")}</label>
        <label className="flex items-center gap-2"><input type="checkbox" checked={f.is_active} onChange={(e) => setF({ ...f, is_active: e.target.checked })} /> {t("common.active")}</label>
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
    </form>
  );
}

/* ─────────────── pay items ─────────────── */

export function ItemsTab() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["payroll-items"], queryFn: listItems });
  const [dialog, setDialog] = useState<"new" | PayrollItem | null>(null);
  const list = useListFilter(q.data, { q: (i, v) => matchesText(v, i.code, i.name, i.note), type: (i, v) => i.type === v });
  if (!q.data) return <TableSkeleton rows={6} />;
  const yes = (b: boolean) => (b ? t("common.yes") : t("common.no"));
  return (
    <div>
      <p className="mb-3 text-sm text-text-2">{t("it.hint")}</p>
      <FilterBar {...list.bar} defs={[
        { key: "q", type: "search", label: t("flt.search") },
        { key: "type", type: "select", label: t("it.type"), options: ["earning", "deduction"].map((v) => ({ value: v, label: t(`it.type.${v}`) })) },
      ]}><Button onClick={() => setDialog("new")}><Plus className="h-4 w-4" /> {t("it.new")}</Button></FilterBar>
      <Table filter={false}>
        <THead><tr><Th>{t("it.name")}</Th><Th>{t("it.type")}</Th><Th>{t("it.calc")}</Th><Th className="text-end">{t("it.default")}</Th><Th>{t("it.social")}</Th><Th>{t("it.permanent")}</Th><Th>{t("it.taxable")}</Th><Th /></tr></THead>
        <TBody>
          {list.rows.map((i) => (
            <tr key={i.id} className={i.is_active ? "" : "opacity-50"}>
              <Td className="font-medium">{i.name}{i.note && <div className="text-xs font-normal text-text-3">{i.note}</div>}</Td>
              <Td>{t(`it.type.${i.type}`)}</Td><Td>{t(`it.calc.${i.calc}`)}</Td>
              <Td className="text-end">{i.default_value ? (i.calc === "fixed" ? formatTnd(i.default_value) : `${i.default_value} %`) : "—"}</Td>
              <Td>{yes(i.social)}</Td><Td>{yes(i.permanent)}</Td><Td>{yes(i.taxable)}</Td>
              <Td className="text-end"><Button size="sm" variant="ghost" aria-label={t("common.edit")} onClick={() => setDialog(i)}><Pencil className="h-3.5 w-3.5" /></Button></Td>
            </tr>
          ))}
        </TBody>
      </Table>
      <Dialog open={dialog !== null} onClose={() => setDialog(null)} title={t(dialog === "new" ? "it.new" : "it.edit")}>
        {dialog && <ItemForm item={dialog === "new" ? null : dialog} onDone={() => setDialog(null)} />}
      </Dialog>
    </div>
  );
}

function ItemForm({ item, onDone }: { item: PayrollItem | null; onDone: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [f, setF] = useState({
    code: item?.code ?? "", name: item?.name ?? "", type: item?.type ?? "earning", calc: item?.calc ?? "fixed", default_value: String(item?.default_value ?? ""),
    social: item?.social ?? true, permanent: item?.permanent ?? false, taxable: item?.taxable ?? true, one_off: item?.one_off ?? false, note: item?.note ?? "", is_active: item?.is_active ?? true,
  });
  const [error, setError] = useState("");
  const save = useMutation({
    mutationFn: () => saveItem(item?.id ?? null, { ...f, default_value: Number(f.default_value || 0) } as Partial<PayrollItem>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ["payroll-items"] }); onDone(); },
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const box = (k: "social" | "permanent" | "taxable" | "one_off" | "is_active", label: string) => (
    <label className="flex items-center gap-2 text-sm text-text-2"><input type="checkbox" checked={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.checked })} /> {label}</label>
  );
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); setError(""); save.mutate(); }}>
      <div className="grid grid-cols-2 gap-4">
        <div className="space-y-1.5"><Label htmlFor="it-code">{t("it.code")}</Label><Input id="it-code" required maxLength={30} value={f.code} onChange={(e) => setF({ ...f, code: e.target.value.toUpperCase() })} /></div>
        <div className="space-y-1.5"><Label htmlFor="it-name">{t("it.name")}</Label><Input id="it-name" required maxLength={120} value={f.name} onChange={set("name")} /></div>
        <div className="space-y-1.5"><Label htmlFor="it-type">{t("it.type")}</Label><Select id="it-type" value={f.type} onChange={set("type")}>{["earning", "deduction"].map((v) => <option key={v} value={v}>{t(`it.type.${v}`)}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="it-calc">{t("it.calc")}</Label><Select id="it-calc" value={f.calc} onChange={set("calc")}>{["fixed", "percent", "score"].map((v) => <option key={v} value={v}>{t(`it.calc.${v}`)}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="it-def">{t("it.default")}</Label><Input id="it-def" type="number" min="0" step="0.001" value={f.default_value} onChange={set("default_value")} /></div>
        <div className="space-y-1.5"><Label htmlFor="it-note">{t("pt.note")}</Label><Input id="it-note" maxLength={255} value={f.note} onChange={set("note")} /></div>
        {f.type === "earning" && <>{box("social", t("it.social"))}{box("permanent", t("it.permanent"))}{box("taxable", t("it.taxable"))}{box("one_off", t("it.oneOff"))}</>}
        {box("is_active", t("common.active"))}
      </div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>
    </form>
  );
}

/* ─────────────── absence types ─────────────── */

export function AbsencesTab() {
  const { t } = useI18n();
  const q = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings });
  const { save, msg } = useSaveSettings();
  const [rows, setRows] = useState<AbsenceType[]>([]);
  const [days, setDays] = useState("26");
  useEffect(() => { if (q.data) { setRows(q.data.absence_types); setDays(String(q.data.monthly_days)); } }, [q.data]);
  if (!q.data) return <TableSkeleton rows={5} />;
  const patch = (i: number, p: Partial<AbsenceType>) => setRows(rows.map((r, j) => (j === i ? { ...r, ...p } : r)));
  const submit = (e: FormEvent) => {
    e.preventDefault();
    save.mutate({ monthly_days: Number(days), absence_types: rows.map((r) => ({ ...r, paid_percent: Number(r.paid_percent), paid_percent_cnrps: Number(r.paid_percent_cnrps) })) });
  };
  return (
    <form className="max-w-4xl space-y-4" onSubmit={submit}>
      <div className="max-w-xs space-y-1.5"><Label htmlFor="ab-days">{t("sc.days")}</Label><Input id="ab-days" type="number" min="1" max="31" step="0.01" required value={days} onChange={(e) => setDays(e.target.value)} /></div>
      <p className="text-xs text-text-3">{t("sc.daysHint")}</p>
      <Table filter={false}>
        <THead><tr><Th>{t("pt.absenceType")}</Th><Th>{t("sc.keptCnss")}</Th><Th>{t("sc.keptCnrps")}</Th><Th>{t("sc.needsPaper")}</Th><Th /></tr></THead>
        <TBody>
          {rows.map((r, i) => {
            // These two codes are used by the calculation itself.
            const fixed = r.code === "unjustified" || r.code === "sick";
            return (
              <tr key={r.code}>
                <Td><Input aria-label={t("pt.absenceType")} required maxLength={80} value={r.label} onChange={(e) => patch(i, { label: e.target.value })} /></Td>
                <Td><Input aria-label={t("sc.keptCnss")} type="number" min="0" max="100" required className="w-24" disabled={r.code === "unjustified"} value={r.paid_percent} onChange={(e) => patch(i, { paid_percent: e.target.value as unknown as number })} /></Td>
                <Td><Input aria-label={t("sc.keptCnrps")} type="number" min="0" max="100" required className="w-24" disabled={r.code === "unjustified"} value={r.paid_percent_cnrps} onChange={(e) => patch(i, { paid_percent_cnrps: e.target.value as unknown as number })} /></Td>
                <Td><input aria-label={t("sc.needsPaper")} type="checkbox" checked={r.certificate} onChange={(e) => patch(i, { certificate: e.target.checked })} /></Td>
                <Td className="text-end"><Button type="button" size="sm" variant="ghost" aria-label={t("common.delete")} disabled={fixed} onClick={() => setRows(rows.filter((_, j) => j !== i))}><Trash2 className="h-3.5 w-3.5" /></Button></Td>
              </tr>
            );
          })}
        </TBody>
      </Table>
      <Button type="button" size="sm" variant="secondary" onClick={() => setRows([...rows, { code: `x${Date.now().toString(36)}`, label: "", paid_percent: 100, paid_percent_cnrps: 100, certificate: true }])}><Plus className="h-3.5 w-3.5" /> {t("sc.addAbs")}</Button>
      <p className="text-xs text-text-3">{t("sc.absHint")}</p>
      <div className="flex items-center gap-3"><Button type="submit" disabled={save.isPending}>{save.isPending ? t("common.saving") : t("common.save")}</Button>{msg && <span role="status" className="text-sm text-text-2">{msg}</span>}</div>
    </form>
  );
}
