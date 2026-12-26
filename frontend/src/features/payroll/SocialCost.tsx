import { useQuery } from "@tanstack/react-query";
import { simulatePay } from "@/api/workTime";
import { percentLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";

/** What the chosen cover costs each month, for the employee and for the employer. */
export function SocialCost({ fund, schemeId, base }: { fund: string; schemeId: string; base: number }) {
  const { t, lang } = useI18n();
  const { data } = useQuery({
    queryKey: ["pay-simulate", "cover", fund, schemeId, base],
    queryFn: () => simulatePay({ base_salary: base, social_fund: fund, social_scheme_id: schemeId ? Number(schemeId) : null }),
    enabled: fund !== "none",
    placeholderData: (p) => p,
  });
  if (fund === "none") return <p className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-text-2">{t("pay.noCover")}</p>;
  if (!data) return null;
  return (
    <div className="rounded-md bg-surface-2 p-3 text-sm">
      <p className="mb-2 font-medium">{t("pay.toPay")}</p>
      <table className="w-full tabular-nums">
        <thead><tr className="text-xs text-text-3"><th /><th className="text-end font-normal">{t("pay.shareEmployee")}</th><th className="text-end font-normal">{t("pay.shareEmployer")}</th></tr></thead>
        <tbody>
          {data.detail.map((d) => (
            <tr key={d.label}>
              <td className="py-0.5 text-text-2">{d.label}</td>
              <td className="text-end">{formatTnd(d.employee)} <span className="text-xs text-text-3">({percentLabel(d.employee_rate, lang)})</span></td>
              <td className="text-end">{formatTnd(d.employer)} <span className="text-xs text-text-3">({percentLabel(d.employer_rate, lang)})</span></td>
            </tr>
          ))}
          <tr className="border-t border-stroke-soft font-semibold">
            <td className="py-1">{t("common.total")}</td>
            <td className="text-end">{formatTnd(data.cnss_employee)}</td><td className="text-end">{formatTnd(data.cnss_employer)}</td>
          </tr>
        </tbody>
      </table>
      {data.scheme?.to_confirm && <p className="mt-2 text-xs text-warning">{t("pay.confirmRate")} {data.scheme.source}</p>}
    </div>
  );
}
