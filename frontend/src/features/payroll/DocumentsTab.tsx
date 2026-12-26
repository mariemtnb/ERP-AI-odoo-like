import { useState, type ReactNode } from "react";
import { useQuery } from "@tanstack/react-query";
import { FileDown, FileSpreadsheet } from "lucide-react";
import { Link } from "react-router-dom";
import { saveFile } from "@/api/payAutomation";
import { getRun, listEmployees, listRuns } from "@/api/payroll";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { PeriodPicker } from "@/components/ui/period-picker";
import { Select } from "@/components/ui/select";
import { monthLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { isValid, thisMonth } from "@/lib/period";

/** Every payroll document in one place: payslips, journal, individual record, certificates, declarations. */
export function DocumentsTab() {
  const { t, lang } = useI18n();
  const runs = useQuery({ queryKey: ["payroll-runs"], queryFn: () => listRuns({ page_size: 100 }) }).data?.results ?? [];
  const staff = useQuery({ queryKey: ["employees"], queryFn: () => listEmployees({ page_size: 100 }) }).data?.results ?? [];
  const [period, setPeriod] = useState(thisMonth);
  const [runPick, setRunPick] = useState("");
  const [who, setWho] = useState("");
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<{ at: string; text: string } | null>(null);

  const runId = Number(runPick || (runs[0]?.id ?? 0));
  const run = runs.find((r) => r.id === runId);
  const slips = useQuery({ queryKey: ["payroll-run", runId], queryFn: () => getRun(runId), enabled: !!runId }).data?.payslips ?? [];
  const [slipPick, setSlipPick] = useState("");
  const slip = slips.find((s) => String(s.id) === slipPick);
  const employee = staff.find((e) => String(e.id) === who) ?? staff[0];

  const get = async (at: string, url: string, name: string, params: Record<string, unknown> = {}) => {
    setBusy(true); setError(null);
    try { await saveFile(url, name, params); } catch (e) { setError({ at, text: (e as Error).message || t("common.requestFailed") }); } finally { setBusy(false); }
  };
  const file = (at: string, label: string, url: string, name: string, params?: Record<string, unknown>, icon = <FileDown className="h-4 w-4" />) => (
    <Button type="button" variant="secondary" disabled={busy} onClick={() => get(at, url, name, params)}>{icon} {label}</Button>
  );
  const month = run?.period_month.slice(0, 7) ?? "";

  return (
    <div className="max-w-4xl space-y-8">
      <div className="flex flex-wrap items-center justify-between gap-3"><p className="text-sm text-text-3">{t("pd2.sub")}</p><PrintLangSelect /></div>

      <Block title={t("pd2.payslips")} hint={t("pd2.payslipsHint")} error={error?.at === "slip" ? error.text : ""}>
        {!runs.length ? <p className="text-sm text-text-3">{t("pay.noRuns")}</p> : (
          <>
            <div className="space-y-1.5"><Label htmlFor="d-run">{t("pay.month")}</Label>
              <Select id="d-run" value={String(runId)} onChange={(e) => { setRunPick(e.target.value); setSlipPick(""); }}>
                {runs.map((r) => <option key={r.id} value={r.id}>{monthLabel(r.period_month, lang)} · {t(`pay.status.${r.status}`)}</option>)}
              </Select></div>
            <div className="space-y-1.5"><Label htmlFor="d-slip">{t("pay.employee")}</Label>
              <Select id="d-slip" value={slip ? slipPick : ""} onChange={(e) => setSlipPick(e.target.value)}>
                <option value="">{t("bn.all")}</option>{slips.map((s) => <option key={s.id} value={s.id}>{s.employee_name}</option>)}
              </Select></div>
            {slip ? file("slip", t("pd2.payslip"), `/payroll/payslips/${slip.id}/pdf`, `bulletin-${slip.employee_name}-${month}.pdf`)
              : file("slip", t("pd2.allPayslips"), `/payroll/runs/${runId}/payslips`, `bulletins-${month}.pdf`)}
          </>
        )}
      </Block>

      <Block title={t("pd2.journal")} hint={t("pd2.journalHint")} error={error?.at === "journal" ? error.text : ""}>
        <PeriodPicker value={period} onChange={setPeriod} modes={["month", "quarter", "year"]} />
        {isValid(period) && file("journal", "PDF", "/payroll/journal", `journal-de-paie-${period.from.slice(0, 7)}.pdf`, { from: period.from, to: period.to, export: "pdf" })}
        {isValid(period) && file("journal", t("pd2.sheet"), "/payroll/journal", `journal-de-paie-${period.from.slice(0, 7)}.csv`, { from: period.from, to: period.to, export: "csv" }, <FileSpreadsheet className="h-4 w-4" />)}
      </Block>

      <Block title={t("pd2.employee")} hint={t("pd2.employeeHint")} error={error?.at === "emp" ? error.text : ""}>
        <div className="space-y-1.5"><Label htmlFor="d-emp">{t("pay.employee")}</Label>
          <Select id="d-emp" value={String(employee?.id ?? "")} onChange={(e) => setWho(e.target.value)}>{staff.map((e) => <option key={e.id} value={e.id}>{e.full_name}</option>)}</Select></div>
        <div className="space-y-1.5"><Label htmlFor="d-year">{t("per.year")}</Label>
          <Select id="d-year" className="w-28" value={year} onChange={(e) => setYear(Number(e.target.value))}>{Array.from({ length: 6 }, (_, i) => thisYear - i).map((y) => <option key={y} value={y}>{y}</option>)}</Select></div>
        {employee && (
          <div className="flex basis-full flex-wrap gap-2">
            {file("emp", t("pd2.record"), `/employees/${employee.id}/pay-record/${year}`, `fiche-individuelle-${employee.code}-${year}.pdf`)}
            {file("emp", t("pd2.taxCertificate"), `/employer-declaration/${year}/certificates/${employee.id}`, `certificat-salaires-${year}-${employee.code}.pdf`)}
            {file("emp", t("pd2.taxCertificateAr"), `/employer-declaration/${year}/certificates/${employee.id}/official`, `certificat-salaires-${year}-officiel.pdf`)}
            {file("emp", t("ll.workAttestation"), `/employees/${employee.id}/attestation-travail`, `attestation-travail-${employee.code}.pdf`)}
            {file("emp", t("ll.salaryAttestation"), `/employees/${employee.id}/attestation-salaire`, `attestation-salaire-${employee.code}.pdf`, { months: 3 })}
          </div>
        )}
      </Block>

      <Block title={t("pd2.declarations")} hint={t("pd2.declarationsHint")} error={error?.at === "decl" ? error.text : ""}>
        {file("decl", `${t("pd2.employer")} ${year}`, `/employer-declaration/${year}/official`, `declaration-employeur-${year}-officielle.pdf`)}
        <Link to="/payroll-declarations" className="text-sm font-medium text-accent-strong underline-offset-4 hover:underline">{t("pd2.openDeclarations")}</Link>
        <Link to="/hr" className="text-sm font-medium text-accent-strong underline-offset-4 hover:underline">{t("pd2.openLeave")}</Link>
      </Block>
    </div>
  );
}

function Block({ title, hint, error, children }: { title: string; hint: string; error: string; children: ReactNode }) {
  return (
    <section className="space-y-3 border-t border-stroke-soft pt-5">
      <div><h2 className="font-semibold">{title}</h2><p className="text-sm text-text-3">{hint}</p></div>
      <div className="flex flex-wrap items-end gap-3">{children}</div>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
    </section>
  );
}
