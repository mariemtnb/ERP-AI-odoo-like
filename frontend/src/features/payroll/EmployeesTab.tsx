import { RemarkButton } from "@/features/remarks/RemarkButton";
import { useState, type FormEvent, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { FileText, UserPlus, Wallet } from "lucide-react";
import { assignGrid, downloadAttestation, listGrids, salaryHistory } from "@/api/labourLaw";
import { createEmployee, listEmployees, updateEmployee, type Employee } from "@/api/payroll";
import { listSchemes } from "@/api/workTime";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, matchesText, optionsOf, useListFilter } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel, today } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { formatTnd } from "@/lib/tnLabels";
import { SocialCost } from "./SocialCost";

const empty = {
  title: "", first_name: "", last_name: "", job_title: "", department: "", qualifications: "", base_salary: "",
  head_of_family: false, dependent_children: "", phone: "", rib: "", cin: "", id_type: "2", cnss_number: "",
  social_fund: "cnss", social_scheme_id: "", marital_status: "1", address: "", hire_date: "", salary_grid_id: "",
  leave_opening_balance: "", leave_opening_date: "", is_active: true,
};
type Form = typeof empty;

const toForm = (e: Employee): Form => ({
  title: e.title ?? "", first_name: e.first_name, last_name: e.last_name, job_title: e.job_title, department: e.department ?? "",
  qualifications: e.qualifications ?? "", base_salary: e.base_salary, head_of_family: e.head_of_family,
  dependent_children: String(e.dependent_children ?? ""), phone: e.phone, rib: e.rib, cin: e.cin ?? "", id_type: e.id_type ?? "2",
  cnss_number: e.cnss_number ?? "", social_fund: e.social_fund ?? "cnss", social_scheme_id: e.social_scheme_id ? String(e.social_scheme_id) : "",
  marital_status: String(e.marital_status ?? 1), address: e.address ?? "", hire_date: e.hire_date ?? "",
  salary_grid_id: e.salary_grid_id ? String(e.salary_grid_id) : "", leave_opening_balance: String(e.leave_opening_balance ?? ""),
  leave_opening_date: e.leave_opening_date ?? "", is_active: e.is_active,
});

export function EmployeesTab() {
  const { t } = useI18n();
  const [dialog, setDialog] = useState<"new" | Employee | null>(null);
  const { data, isLoading } = useQuery({ queryKey: ["employees"], queryFn: () => listEmployees({ page_size: 100 }) });
  const list = useListFilter(data?.results, {
    q: (e, v) => matchesText(v, e.full_name, e.code, e.job_title, e.qualifications, e.cin, e.cnss_number, e.phone),
    department: (e, v) => e.department === v,
    fund: (e, v) => e.social_fund === v,
    status: (e, v) => e.is_active === (v === "active"),
  });

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];
  const fundName = (f: string) => (f === "none" ? t("pay.fund.none") : f.toUpperCase());

  return (
    <div className="space-y-4">
      <FilterBar {...list.bar} defs={[
        { key: "q", type: "search", label: t("flt.search") },
        { key: "department", type: "select", label: t("pay.department"), options: optionsOf(rows, (e) => e.department) },
        { key: "fund", type: "select", label: t("pay.fund"), options: optionsOf(rows, (e) => e.social_fund, fundName) },
        { key: "status", type: "select", label: t("pay.filter.status"), options: [{ value: "active", label: t("common.active") }, { value: "inactive", label: t("common.inactive") }] },
      ]}>
        <Button onClick={() => setDialog("new")}><UserPlus className="h-4 w-4" /> {t("pay.newEmployee")}</Button>
      </FilterBar>
      {rows.length === 0 ? (
        <EmptyState icon={Wallet} title={t("pay.noEmployees")} hint={t("pay.noEmployeesHint")} />
      ) : (
        <Table filter={false}>
          <THead>
            <tr>
              <Th>{t("field.name")}</Th><Th>{t("pay.position")}</Th><Th>{t("pay.department")}</Th><Th>{t("pay.fund")}</Th>
              <Th className="text-end">{t("pay.baseSalary")}</Th><Th className="text-end">{t("pay.advanceOwed")}</Th><Th>{t("common.status")}</Th><Th />
            </tr>
          </THead>
          <TBody>
            {list.rows.map((e) => (
              <tr key={e.id} className="cursor-pointer" onClick={() => setDialog(e)}>
                <Td>
                  <span className="font-medium">{[e.title, e.full_name].filter(Boolean).join(" ")}</span>
                  <span className="ms-2 text-xs text-text-3">{e.code}</span>
                </Td>
                <Td>{e.job_title || "—"}</Td>
                <Td>{e.department || "—"}</Td>
                <Td>{e.social_fund === "none" ? <Badge tone="amber">{t("pay.fund.none")}</Badge>
                  : <>{fundName(e.social_fund)}{e.social_scheme?.category && <span className="ms-1 text-xs text-text-3">{t("pay.schemeCat")} {e.social_scheme.category}</span>}</>}</Td>
                <Td className="text-end">{formatTnd(e.base_salary)}</Td>
                <Td className="text-end">{Number(e.outstanding_advance) > 0 ? formatTnd(e.outstanding_advance) : "—"}</Td>
                <Td><Badge tone={e.is_active ? "green" : "red"}>{e.is_active ? t("common.active") : t("common.inactive")}</Badge></Td>
                <Td><RemarkButton compact type="employee" id={e.id} name={e.full_name} /></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      <Dialog open={dialog !== null} onClose={() => setDialog(null)} className="max-w-3xl"
        title={dialog === "new" || !dialog ? t("pay.newEmployeeTitle") : t("pay.editEmployeeTitle")}>
        {dialog && <EmployeeForm key={dialog === "new" ? "new" : dialog.id} employee={dialog === "new" ? null : dialog} onDone={() => setDialog(null)} />}
      </Dialog>
    </div>
  );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <fieldset className="border-t border-stroke-soft pt-4">
      <legend className="pe-3 text-sm font-semibold text-text">{title}</legend>
      <div className="grid gap-4 sm:grid-cols-2">{children}</div>
    </fieldset>
  );
}

function EmployeeForm({ employee, onDone }: { employee: Employee | null; onDone: () => void }) {
  const { t, lang } = useI18n();
  const qc = useQueryClient();
  const [form, setForm] = useState<Form>(employee ? toForm(employee) : empty);
  const [error, setError] = useState("");
  const [attMsg, setAttMsg] = useState("");
  const [salaryFrom, setSalaryFrom] = useState(`${today().slice(0, 7)}-01`);
  const newGrid = !!employee && !!form.salary_grid_id && form.salary_grid_id !== String(employee.salary_grid_id ?? "");
  const newSalary = !!employee && (newGrid || Number(form.base_salary) !== Number(employee.base_salary));
  const grids = useQuery({ queryKey: ["salary-grids"], queryFn: listGrids });
  const schemes = useQuery({ queryKey: ["social-schemes"], queryFn: listSchemes });
  const history = useQuery({ queryKey: ["salary-history", employee?.id], queryFn: () => salaryHistory(employee!.id), enabled: !!employee });
  const fundSchemes = (schemes.data ?? []).filter((s) => s.fund === form.social_fund && (s.is_active || String(s.id) === form.social_scheme_id));

  const save = useMutation({
    mutationFn: async () => {
      const { salary_grid_id, ...rest } = form;
      const body: Record<string, unknown> = {
        ...rest,
        base_salary: Number(form.base_salary),
        dependent_children: Number(form.dependent_children || 0),
        marital_status: Number(form.marital_status || 1),
        hire_date: form.hire_date || null,
        social_scheme_id: form.social_fund !== "none" && form.social_scheme_id ? Number(form.social_scheme_id) : null,
        leave_opening_balance: Number(form.leave_opening_balance || 0),
        leave_opening_date: form.leave_opening_date || null,
      };
      if (!employee) return createEmployee({ ...body, salary_grid_id: salary_grid_id ? Number(salary_grid_id) : null });
      if (newGrid) delete body.base_salary;
      else if (newSalary) body.salary_from = salaryFrom;
      const saved = await updateEmployee(employee.id, body);
      // A new grid cell sets the base salary and starts the échelon count.
      if (newGrid) await assignGrid(employee.id, Number(salary_grid_id), salaryFrom);
      return saved;
    },
    onSuccess: () => {
      for (const k of ["employees", "hr-employees", "payroll-run", "payroll-runs", "salary-history", "back-pay", "employee-items", "pay-taxes", "tax-steps"]) qc.invalidateQueries({ queryKey: [k] });
      onDone();
    },
    onError: (e) => setError(apiError(e, t("pay.couldNotSave"))),
  });

  const set = (k: keyof Form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const text = (k: keyof Form, label: string, props: Record<string, unknown> = {}) => (
    <div className="space-y-1.5"><Label htmlFor={`e-${k}`}>{label}</Label>
      <Input id={`e-${k}`} value={form[k] as string} onChange={set(k)} {...props} /></div>
  );
  const attest = async (kind: "travail" | "salaire") => {
    const code = await downloadAttestation(employee!, kind, kind === "salaire" ? { months: 3 } : {});
    setAttMsg(code === "no_payslip" ? t("ll.noPayslip") : code === "no_hire_date" ? t("ll.noHireDate") : code ? t("ll.attestationError") : "");
  };

  return (
    <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); setError(""); save.mutate(); }} className="space-y-5">
      <Section title={t("pay.sec.identity")}>
        {text("title", t("pay.title"), { list: "e-titles", maxLength: 60, placeholder: t("pay.titlePh") })}
        <datalist id="e-titles">{(lang === "en" ? ["Mr", "Ms", "Dr", "Eng."] : ["M.", "Mme", "Mlle", "Dr", "Ing.", "Me"]).map((x) => <option key={x} value={x} />)}</datalist>
        {text("first_name", t("field.firstName"), { required: true })}
        {text("last_name", t("field.lastName"))}
        {text("phone", t("field.phone"))}
        <div className="space-y-1.5"><Label htmlFor="e-idtype">{t("pay.idType")}</Label>
          <Select id="e-idtype" value={form.id_type} onChange={set("id_type")}>
            <option value="2">CIN</option><option value="3">{t("pay.residencePermit")}</option>
          </Select></div>
        {text("cin", t("pay.idNumber"), { maxLength: 13 })}
        <div className="space-y-1.5"><Label htmlFor="e-ms">{t("pay.maritalStatus")}</Label>
          <Select id="e-ms" value={form.marital_status} onChange={set("marital_status")}>
            {["1", "2", "3", "4"].map((n) => <option key={n} value={n}>{t(`pay.ms.${n}`)}</option>)}
          </Select></div>
        {text("dependent_children", t("pay.dependentChildren"), { type: "number", min: 0, max: 20 })}
        <label className="flex items-center gap-2 text-sm text-text-2 sm:col-span-2">
          <input type="checkbox" checked={form.head_of_family} onChange={(e) => setForm((f) => ({ ...f, head_of_family: e.target.checked }))} />
          {t("pay.headOfFamily")}
        </label>
        <div className="sm:col-span-2">{text("address", t("field.address"))}</div>
      </Section>

      <Section title={t("pay.sec.job")}>
        {text("job_title", t("pay.position"))}
        {text("department", t("pay.department"))}
        {text("hire_date", t("ll.hireDate"), { type: "date" })}
        {employee && (
          <label className="flex items-end gap-2 pb-2 text-sm text-text-2">
            <input type="checkbox" checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} /> {t("common.active")}
          </label>
        )}
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="e-qual">{t("pay.qualifications")}</Label>
          <textarea id="e-qual" rows={2} maxLength={2000} value={form.qualifications} onChange={set("qualifications")} placeholder={t("pay.qualificationsPh")}
            className="w-full rounded-md bg-surface-2 px-3.5 py-2 text-sm text-text shadow-[inset_0_0_0_1px_hsl(var(--stroke-soft))] focus:outline-none focus:shadow-[inset_0_0_0_1.5px_hsl(var(--accent)/0.8)]" /></div>
      </Section>

      <Section title={t("pay.sec.pay")}>
        <div className="space-y-1.5"><Label htmlFor="e-grid">{t("ll.grid")}</Label>
          <Select id="e-grid" value={form.salary_grid_id} onChange={(ev) => {
            const g = (grids.data ?? []).find((x) => String(x.id) === ev.target.value);
            setForm((f) => ({ ...f, salary_grid_id: ev.target.value, base_salary: g ? g.base_salary : f.base_salary }));
          }}>
            <option value="">{t("ll.noGrid")}</option>
            {(grids.data ?? []).filter((g) => g.is_active || String(g.id) === form.salary_grid_id).map((g) => (
              <option key={g.id} value={g.id}>{g.label} · {formatTnd(g.base_salary)}</option>
            ))}
          </Select></div>
        {text("base_salary", t("pay.baseSalary"), { type: "number", step: "0.001", min: 0, required: true, readOnly: !!form.salary_grid_id })}
        {newSalary && (
          <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="e-salary-from">{t("bp.from")}</Label>
            <Input id="e-salary-from" type="date" required className="max-w-xs" value={salaryFrom} onChange={(e) => setSalaryFrom(e.target.value)} />
            <p className="text-xs text-text-3">{t("bp.raiseHint")}</p></div>
        )}
        <div className="sm:col-span-2">{text("rib", t("pay.rib"))}</div>
      </Section>

      <Section title={t("pay.sec.social")}>
        <div className="space-y-1.5"><Label htmlFor="e-fund">{t("pay.fund")}</Label>
          <Select id="e-fund" value={form.social_fund} onChange={(e) => setForm((f) => ({ ...f, social_fund: e.target.value, social_scheme_id: "" }))}>
            {["cnss", "cnrps", "none"].map((f) => <option key={f} value={f}>{t(`pay.fund.${f}`)}</option>)}
          </Select></div>
        {form.social_fund !== "none" && (
          <>
            <div className="space-y-1.5"><Label htmlFor="e-scheme">{t("pay.scheme")}</Label>
              <Select id="e-scheme" value={form.social_scheme_id || String(fundSchemes.find((s) => s.is_default)?.id ?? "")} onChange={set("social_scheme_id")}>
                {fundSchemes.map((s) => <option key={s.id} value={s.id}>{s.category ? `${s.category} · ` : ""}{s.name}</option>)}
              </Select></div>
            {text("cnss_number", t("pay.insuredNumber"), { placeholder: "12345678-90", maxLength: 12 })}
          </>
        )}
        <div className="sm:col-span-2">
          <SocialCost fund={form.social_fund} schemeId={form.social_scheme_id} base={Number(form.base_salary || 0)} />
        </div>
      </Section>

      <Section title={t("pay.sec.leave")}>
        {text("leave_opening_balance", t("ll.openingLeave"), { type: "number", step: "0.5" })}
        {text("leave_opening_date", t("ll.openingLeaveDate"), { type: "date" })}
        <p className="text-xs text-text-3 sm:col-span-2">{t("ll.openingLeaveHint")}</p>
      </Section>

      {(history.data ?? []).length > 0 && (
        <div className="space-y-1 text-xs text-text-2">
          <p className="font-medium">{t("ll.salaryHistory")}</p>
          {history.data!.map((h) => (
            <p key={h.id}>{dayLabel(h.effective_date, lang)} · {t(`ll.reason.${h.reason}`)} · {formatTnd(h.old_salary)} → <strong>{formatTnd(h.new_salary)}</strong>{h.new_grid ? ` (${h.new_grid})` : ""}</p>
          ))}
        </div>
      )}
      {employee && (
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" size="sm" variant="secondary" onClick={() => attest("travail")}><FileText className="h-3.5 w-3.5" /> {t("ll.workAttestation")}</Button>
          <Button type="button" size="sm" variant="secondary" onClick={() => attest("salaire")}><FileText className="h-3.5 w-3.5" /> {t("ll.salaryAttestation")}</Button>
          {attMsg && <span className="text-xs text-danger">{attMsg}</span>}
        </div>
      )}
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" className="w-full" disabled={save.isPending}>
        {save.isPending ? t("common.saving") : employee ? t("common.save") : t("pay.addEmployee")}
      </Button>
    </form>
  );
}
