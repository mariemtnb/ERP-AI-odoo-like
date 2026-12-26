import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { listSchemes, simulatePay } from "@/api/workTime";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";
import { PayBreakdown } from "./PayBreakdown";

/** Plain explanation of the pay and bonus system, with a calculator on the real rules. */
export function HelpTab() {
  const { t } = useI18n();
  const [f, setF] = useState({ base: "1500", bonus: "150", absence: "0", fund: "cnss", scheme: "", head: false, kids: "0" });
  const schemes = useQuery({ queryKey: ["social-schemes"], queryFn: listSchemes });
  const sim = useQuery({
    queryKey: ["pay-simulate", f],
    queryFn: () => simulatePay({
      base_salary: Number(f.base || 0), bonus: Number(f.bonus || 0), absence: Number(f.absence || 0), social_fund: f.fund,
      social_scheme_id: f.scheme ? Number(f.scheme) : null, head_of_family: f.head, dependent_children: Number(f.kids || 0),
    }),
    placeholderData: (p) => p,
  });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }));
  const options = (schemes.data ?? []).filter((s) => s.fund === f.fund && s.is_active);
  const d = sim.data;

  return (
    <div className="grid gap-8 lg:grid-cols-2">
      <div className="space-y-6">
        <h2 className="text-lg font-semibold">{t("ph.title")}</h2>
        <ol className="space-y-4">
          {[1, 2, 3, 4, 5].map((n) => (
            <li key={n} className="flex gap-3">
              <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-accent/15 text-sm font-semibold text-accent-strong">{n}</span>
              <div><p className="font-medium">{t(`ph.${n}t`)}</p><p className="text-sm text-text-2">{t(`ph.${n}`)}</p></div>
            </li>
          ))}
        </ol>
        {["bonus", "deduct"].map((k) => (
          <div key={k}><p className="font-medium">{t(`ph.${k}T`)}</p><p className="text-sm text-text-2">{t(`ph.${k}`)}</p></div>
        ))}
        <p className="text-xs text-text-3">{t("ph.legal")}</p>
      </div>

      <section className="space-y-4 self-start rounded-xl bg-surface p-5 ring-1 ring-inset ring-white/[0.06]">
        <h2 className="text-lg font-semibold">{t("ph.tryT")}</h2>
        <div className="grid grid-cols-2 gap-3">
          <div className="space-y-1.5"><Label htmlFor="ph-base">{t("pay.baseSalary")}</Label><Input id="ph-base" type="number" min="0" step="10" value={f.base} onChange={set("base")} /></div>
          <div className="space-y-1.5"><Label htmlFor="ph-bonus">{t("ph.bonusIn")}</Label><Input id="ph-bonus" type="number" min="0" step="10" value={f.bonus} onChange={set("bonus")} /></div>
          <div className="space-y-1.5"><Label htmlFor="ph-abs">{t("ph.absenceIn")}</Label><Input id="ph-abs" type="number" min="0" step="10" value={f.absence} onChange={set("absence")} /></div>
          <div className="space-y-1.5"><Label htmlFor="ph-kids">{t("pay.dependentChildren")}</Label><Input id="ph-kids" type="number" min="0" max="20" value={f.kids} onChange={set("kids")} /></div>
          <div className="space-y-1.5"><Label htmlFor="ph-fund">{t("pay.fund")}</Label>
            <Select id="ph-fund" value={f.fund} onChange={(e) => setF((x) => ({ ...x, fund: e.target.value, scheme: "" }))}>
              {["cnss", "cnrps", "none"].map((x) => <option key={x} value={x}>{t(`pay.fund.${x}`)}</option>)}
            </Select></div>
          {f.fund !== "none" && <div className="space-y-1.5"><Label htmlFor="ph-scheme">{t("pay.scheme")}</Label>
            <Select id="ph-scheme" value={f.scheme || String(options.find((s) => s.is_default)?.id ?? "")} onChange={set("scheme")}>
              {options.map((s) => <option key={s.id} value={s.id}>{s.category ? `${s.category} · ` : ""}{s.name}</option>)}
            </Select></div>}
          <label className="col-span-2 flex items-center gap-2 text-sm text-text-2"><input type="checkbox" checked={f.head} onChange={(e) => setF((x) => ({ ...x, head: e.target.checked }))} /> {t("pay.headOfFamily")}</label>
        </div>
        {d && (
          <>
            <PayBreakdown b={{
              base: d.base_salary, gross: d.gross, social: d.detail, taxable: d.taxable_base, irpp: d.irpp, css: d.css, net: d.net, net_lines: [], training: d.tfp + d.foprolos,
              gross_lines: [...(d.bonus ? [{ label: t("ph.bonusIn"), amount: d.bonus }] : []), ...(d.absence ? [{ label: t("ps.timeOff"), amount: -d.absence }] : [])],
            }} />
            <p className="rounded-md bg-accent/10 p-3 text-sm">{t("ph.kept").replace("{gross}", formatTnd(d.gross)).replace("{net}", formatTnd(d.net)).replace("{cost}", formatTnd(d.employer_cost))}</p>
          </>
        )}
      </section>
    </div>
  );
}
