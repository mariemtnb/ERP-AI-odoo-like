import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CalendarPlus, FileText, HandCoins, Plus, UserPlus, Wallet } from "lucide-react";
import {
  addPayslipLine, approveRun, cancelAdvance, createEmployee, updateEmployee, createRun, getRun,
  listAdvances, listEmployees, listRuns, payAdvance, payRun, requestAdvance,
  type EmployeeAdvance,
} from "@/api/payroll";
import { addOvertime, assignGrid, downloadAttestation, getPayrollSettings, listGrids, salaryHistory } from "@/api/labourLaw";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { SalaryTransferPanel } from "./SalaryTransferPanel";

const STATUS_TONE: Record<string, string> = {
  pending: "employee", paid: "sky", recovered: "green", cancelled: "employee",
  draft: "employee", approved: "sky", completed: "green",
};

export default function PayrollPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState("employees");

  return (
    <div className="space-y-6">
      <p className="text-sm text-text-3">
        {t("pay.sub")}
      </p>
      <Segmented
        id="payroll-tab"
        value={tab}
        onChange={setTab}
        options={[
          { value: "employees", label: t("pay.tab.employees") },
          { value: "advances", label: t("pay.tab.advances") },
          { value: "runs", label: t("pay.tab.runs") },
        ]}
      />
      {tab === "employees" && <EmployeesTab />}
      {tab === "advances" && <AdvancesTab />}
      {tab === "runs" && <RunsTab />}
    </div>
  );
}

/* ─────────────── employees ─────────────── */

const emptyEmp = { first_name: "", last_name: "", job_title: "", base_salary: "", head_of_family: false, dependent_children: "", phone: "", rib: "", cin: "", id_type: "2", cnss_number: "", marital_status: "1", address: "", hire_date: "", salary_grid_id: "", leave_opening_balance: "", leave_opening_date: "" };

function EmployeesTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [editId, setEditId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyEmp);
  const [error, setError] = useState("");
  const [origGrid, setOrigGrid] = useState("");
  const [attMsg, setAttMsg] = useState("");

  const { data, isLoading } = useQuery({ queryKey: ["employees"], queryFn: () => listEmployees() });
  const grids = useQuery({ queryKey: ["salary-grids"], queryFn: listGrids });
  const history = useQuery({ queryKey: ["salary-history", editId], queryFn: () => salaryHistory(editId!), enabled: editId !== null && open });

  const create = useMutation({
    mutationFn: async () => {
      const { salary_grid_id, ...rest } = form;
      const body: Record<string, unknown> = {
        ...rest,
        base_salary: Number(form.base_salary),
        dependent_children: Number(form.dependent_children || 0),
        marital_status: Number(form.marital_status || 1),
        hire_date: form.hire_date || null,
        leave_opening_balance: Number(form.leave_opening_balance || 0),
        leave_opening_date: form.leave_opening_date || null,
      };
      if (!editId) return createEmployee({ ...body, salary_grid_id: salary_grid_id ? Number(salary_grid_id) : null });
      const saved = await updateEmployee(editId, body);
      // A new grid cell sets the base salary and starts the échelon count.
      if (salary_grid_id && salary_grid_id !== origGrid) await assignGrid(editId, Number(salary_grid_id));
      return saved;
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ["employees"] });
      setOpen(false);
      setForm(emptyEmp);
      setError("");
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.couldNotSave")),
  });

  const set = (k: keyof typeof emptyEmp) => (e: { target: { value: string } }) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];

  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Button onClick={() => { setError(""); setAttMsg(""); setEditId(null); setOrigGrid(""); setForm(emptyEmp); setOpen(true); }}>
          <UserPlus className="h-4 w-4" /> {t("pay.newEmployee")}
        </Button>
      </div>
      {rows.length === 0 ? (
        <EmptyState icon={Wallet} title={t("pay.noEmployees")} hint={t("pay.noEmployeesHint")} />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("field.name")}</Th><Th>{t("pay.job")}</Th><Th className="text-right">{t("pay.baseSalary")}</Th>
              <Th className="text-right">{t("pay.advanceOwed")}</Th><Th>{t("common.status")}</Th>
            </tr>
          </THead>
          <TBody>
            {rows.map((e) => (
              <tr key={e.id} className="cursor-pointer" onClick={() => {
                setError(""); setAttMsg(""); setEditId(e.id); setOrigGrid(e.salary_grid_id ? String(e.salary_grid_id) : "");
                setForm({
                  hire_date: e.hire_date ?? "", salary_grid_id: e.salary_grid_id ? String(e.salary_grid_id) : "",
                  leave_opening_balance: String(e.leave_opening_balance ?? ""), leave_opening_date: e.leave_opening_date ?? "",
                  first_name: e.first_name, last_name: e.last_name, job_title: e.job_title, base_salary: e.base_salary,
                  head_of_family: e.head_of_family, dependent_children: String(e.dependent_children ?? ""), phone: e.phone, rib: e.rib,
                  cin: e.cin ?? "", id_type: e.id_type ?? "2", cnss_number: e.cnss_number ?? "", marital_status: String(e.marital_status ?? 1), address: e.address ?? "",
                });
                setOpen(true);
              }}>
                <Td>
                  <span className="font-medium">{e.full_name}</span>
                  <span className="ml-2 text-xs text-text-3">{e.code}</span>
                </Td>
                <Td>{e.job_title || "—"}</Td>
                <Td className="text-right">{formatTnd(e.base_salary)}</Td>
                <Td className="text-right">
                  {Number(e.outstanding_advance) > 0 ? formatTnd(e.outstanding_advance) : "—"}
                </Td>
                <Td><Badge tone={e.is_active ? "green" : "red"}>{e.is_active ? t("common.active") : t("common.inactive")}</Badge></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={editId ? t("pay.editEmployeeTitle") : t("pay.newEmployeeTitle")}>
        <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5"><Label htmlFor="e-fn">{t("field.firstName")}</Label>
              <Input id="e-fn" value={form.first_name} onChange={set("first_name")} required /></div>
            <div className="space-y-1.5"><Label htmlFor="e-ln">{t("field.lastName")}</Label>
              <Input id="e-ln" value={form.last_name} onChange={set("last_name")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-job">{t("pay.jobTitle")}</Label>
              <Input id="e-job" value={form.job_title} onChange={set("job_title")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-hire">{t("ll.hireDate")}</Label>
              <Input id="e-hire" type="date" value={form.hire_date} onChange={set("hire_date")} /></div>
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
            <div className="space-y-1.5"><Label htmlFor="e-sal">{t("pay.baseSalary")}</Label>
              <Input id="e-sal" type="number" step="0.001" min="0" value={form.base_salary} onChange={set("base_salary")} required
                readOnly={!!form.salary_grid_id} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-kids">{t("pay.dependentChildren")}</Label>
              <Input id="e-kids" type="number" min="0" max="20" value={form.dependent_children} onChange={set("dependent_children")} /></div>
            <label className="col-span-2 flex items-center gap-2 text-sm text-text-2">
              <input type="checkbox" checked={form.head_of_family}
                onChange={(e) => setForm((f) => ({ ...f, head_of_family: e.target.checked }))} />
              {t("pay.headOfFamily")}
            </label>
            <div className="space-y-1.5"><Label htmlFor="e-ph">{t("field.phone")}</Label>
              <Input id="e-ph" value={form.phone} onChange={set("phone")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-rib">{t("pay.rib")}</Label>
              <Input id="e-rib" value={form.rib} onChange={set("rib")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-idtype">{t("pay.idType")}</Label>
              <Select id="e-idtype" value={form.id_type} onChange={set("id_type")}>
                <option value="2">CIN</option><option value="3">{t("pay.residencePermit")}</option>
              </Select></div>
            <div className="space-y-1.5"><Label htmlFor="e-cin">{t("pay.idNumber")}</Label>
              <Input id="e-cin" value={form.cin} onChange={set("cin")} maxLength={13} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-cnss">{t("pay.cnssNumber")}</Label>
              <Input id="e-cnss" value={form.cnss_number} onChange={set("cnss_number")} placeholder="12345678-90" /></div>
            <div className="space-y-1.5"><Label htmlFor="e-ms">{t("pay.maritalStatus")}</Label>
              <Select id="e-ms" value={form.marital_status} onChange={set("marital_status")}>
                <option value="1">{t("pay.ms.1")}</option><option value="2">{t("pay.ms.2")}</option>
                <option value="3">{t("pay.ms.3")}</option><option value="4">{t("pay.ms.4")}</option>
              </Select></div>
            <div className="col-span-2 space-y-1.5"><Label htmlFor="e-addr">{t("field.address")}</Label>
              <Input id="e-addr" value={form.address} onChange={set("address")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-lob">{t("ll.openingLeave")}</Label>
              <Input id="e-lob" type="number" step="0.5" value={form.leave_opening_balance} onChange={set("leave_opening_balance")} /></div>
            <div className="space-y-1.5"><Label htmlFor="e-lod">{t("ll.openingLeaveDate")}</Label>
              <Input id="e-lod" type="date" value={form.leave_opening_date} onChange={set("leave_opening_date")} /></div>
            <p className="col-span-2 text-xs text-text-3">{t("ll.openingLeaveHint")}</p>
          </div>
          {editId && (history.data ?? []).length > 0 && (
            <div className="space-y-1 text-xs text-text-2">
              <p className="font-medium">{t("ll.salaryHistory")}</p>
              {history.data!.map((h) => (
                <p key={h.id}>{h.effective_date} · {t(`ll.reason.${h.reason}`)} · {formatTnd(h.old_salary)} → <strong>{formatTnd(h.new_salary)}</strong>{h.new_grid ? ` (${h.new_grid})` : ""}</p>
              ))}
            </div>
          )}
          {editId && (
            <div className="flex flex-wrap items-center gap-2">
              <Button type="button" size="sm" variant="secondary" onClick={async () => {
                const e = rows.find((r) => r.id === editId)!;
                const code = await downloadAttestation(e, "travail");
                setAttMsg(code === "no_hire_date" ? t("ll.noHireDate") : code ? t("ll.attestationError") : "");
              }}><FileText className="h-3.5 w-3.5" /> {t("ll.workAttestation")}</Button>
              <Button type="button" size="sm" variant="secondary" onClick={async () => {
                const e = rows.find((r) => r.id === editId)!;
                const code = await downloadAttestation(e, "salaire", { months: 3 });
                setAttMsg(code === "no_payslip" ? t("ll.noPayslip") : code === "no_hire_date" ? t("ll.noHireDate") : code ? t("ll.attestationError") : "");
              }}><FileText className="h-3.5 w-3.5" /> {t("ll.salaryAttestation")}</Button>
              {attMsg && <span className="text-xs text-danger">{attMsg}</span>}
            </div>
          )}
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={create.isPending}>
            {create.isPending ? t("common.saving") : editId ? t("common.save") : t("pay.addEmployee")}
          </Button>
        </form>
      </Dialog>
    </div>
  );
}

/* ─────────────── advances ─────────────── */

function AdvancesTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState({ employee_id: "", amount: "", reason: "", method: "cash" });
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({ queryKey: ["advances"], queryFn: () => listAdvances() });
  const { data: emps } = useQuery({ queryKey: ["employees", "active"], queryFn: () => listEmployees({ active_only: true }) });

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ["advances"] });
    qc.invalidateQueries({ queryKey: ["employees"] });
  };

  const create = useMutation({
    mutationFn: () => requestAdvance({
      employee_id: Number(form.employee_id), amount: Number(form.amount),
      reason: form.reason, method: form.method,
    }),
    onSuccess: () => { invalidate(); setOpen(false); setForm({ employee_id: "", amount: "", reason: "", method: "cash" }); setError(""); },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.couldNotSave")),
  });
  const pay = useMutation({ mutationFn: (a: EmployeeAdvance) => payAdvance(a.id), onSuccess: invalidate });
  const cancel = useMutation({ mutationFn: (a: EmployeeAdvance) => cancelAdvance(a.id), onSuccess: invalidate });

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];

  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Button onClick={() => { setError(""); setOpen(true); }}>
          <HandCoins className="h-4 w-4" /> {t("pay.newAdvance")}
        </Button>
      </div>
      {rows.length === 0 ? (
        <EmptyState icon={HandCoins} title={t("pay.noAdvances")} hint={t("pay.noAdvancesHint")} />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("docs.col.number")}</Th><Th>{t("pay.employee")}</Th><Th>{t("inv.reason")}</Th>
              <Th className="text-right">{t("subs.amount")}</Th><Th className="text-right">{t("pay.leftToRecover")}</Th>
              <Th>{t("common.status")}</Th><Th />
            </tr>
          </THead>
          <TBody>
            {rows.map((a) => (
              <tr key={a.id}>
                <Td className="font-medium">{a.number}</Td>
                <Td>{a.employee_name}</Td>
                <Td>{a.reason || "—"}</Td>
                <Td className="text-right">{formatTnd(a.amount)}</Td>
                <Td className="text-right">{a.status === "paid" ? formatTnd(a.remaining) : "—"}</Td>
                <Td><Badge tone={STATUS_TONE[a.status] ?? "employee"}>{t(`pay.status.${a.status}`)}</Badge></Td>
                <Td className="text-right">
                  {a.status === "pending" && (
                    <>
                      <Button size="sm" onClick={() => pay.mutate(a)}>{t("pay.pay")}</Button>
                      <Button size="sm" variant="ghost" className="ml-1" onClick={() => cancel.mutate(a)}>{t("common.cancel")}</Button>
                    </>
                  )}
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={t("pay.newAdvanceTitle")}>
        <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="space-y-1.5">
            <Label htmlFor="a-emp">{t("pay.employee")}</Label>
            <Select id="a-emp" value={form.employee_id} onChange={(e) => setForm((f) => ({ ...f, employee_id: e.target.value }))} required>
              <option value="">{t("pay.choose")}</option>
              {(emps?.results ?? []).map((e) => <option key={e.id} value={e.id}>{e.full_name}</option>)}
            </Select>
          </div>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5"><Label htmlFor="a-amt">{t("subs.amount")}</Label>
              <Input id="a-amt" type="number" step="0.001" min="0" value={form.amount} onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))} required /></div>
            <div className="space-y-1.5"><Label htmlFor="a-method">{t("pay.method")}</Label>
              <Select id="a-method" value={form.method} onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}>
                <option value="cash">{t("pay.methodCash")}</option><option value="bank_transfer">{t("pay.methodBank")}</option>
              </Select></div>
          </div>
          <div className="space-y-1.5"><Label htmlFor="a-reason">{t("inv.reason")}</Label>
            <Input id="a-reason" value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} placeholder={t("pay.reasonPlaceholder")} /></div>
          <p className="text-xs text-text-3">{t("pay.advanceNote")}</p>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={create.isPending}>
            {create.isPending ? t("common.saving") : t("pay.recordAdvance")}
          </Button>
        </form>
      </Dialog>
    </div>
  );
}

/* ─────────────── pay runs ─────────────── */

function RunsTab() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [month, setMonth] = useState(new Date().toISOString().slice(0, 7));
  const [detailId, setDetailId] = useState<number | null>(null);
  const [error, setError] = useState("");

  const { data, isLoading } = useQuery({ queryKey: ["payroll-runs"], queryFn: () => listRuns() });

  const create = useMutation({
    mutationFn: () => createRun({ period_month: `${month}-01` }),
    onSuccess: (run) => {
      qc.invalidateQueries({ queryKey: ["payroll-runs"] });
      setOpen(false); setError(""); setDetailId(run.id);
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.createRunError")),
  });

  if (isLoading) return <TableSkeleton rows={4} />;
  const rows = data?.results ?? [];

  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Button onClick={() => { setError(""); setOpen(true); }}>
          <CalendarPlus className="h-4 w-4" /> {t("pay.newRun")}
        </Button>
      </div>
      {rows.length === 0 ? (
        <EmptyState icon={Wallet} title={t("pay.noRuns")} hint={t("pay.noRunsHint")} />
      ) : (
        <Table>
          <THead>
            <tr>
              <Th>{t("pay.run")}</Th><Th>{t("pay.period")}</Th><Th className="text-right">{t("pay.staff")}</Th>
              <Th className="text-right">{t("pay.netTotal")}</Th><Th>{t("common.status")}</Th>
            </tr>
          </THead>
          <TBody>
            {rows.map((r) => (
              <tr key={r.id} className="cursor-pointer" onClick={() => setDetailId(r.id)}>
                <Td className="font-medium">{r.number}</Td>
                <Td>{r.period_label}</Td>
                <Td className="text-right">{r.employee_count}</Td>
                <Td className="text-right">{formatTnd(r.net_total)}</Td>
                <Td><Badge tone={STATUS_TONE[r.status] ?? "employee"}>{t(`pay.status.${r.status}`)}</Badge></Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}

      <Dialog open={open} onClose={() => setOpen(false)} title={t("pay.newRun")}>
        <form onSubmit={(ev: FormEvent) => { ev.preventDefault(); create.mutate(); }} className="space-y-4">
          <div className="space-y-1.5">
            <Label htmlFor="r-month">{t("pay.month")}</Label>
            <Input id="r-month" type="month" value={month} onChange={(e) => setMonth(e.target.value)} required />
          </div>
          <p className="text-xs text-text-3">{t("pay.runNote")}</p>
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" className="w-full" disabled={create.isPending}>
            {create.isPending ? t("pay.creating") : t("pay.createRun")}
          </Button>
        </form>
      </Dialog>

      <RunDetail id={detailId} onClose={() => setDetailId(null)} />
    </div>
  );
}

function RunDetail({ id, onClose }: { id: number | null; onClose: () => void }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [error, setError] = useState("");
  const [lineFor, setLineFor] = useState<number | null>(null);
  const [line, setLine] = useState({ type: "earning", label: "", amount: "", is_bonus: true, hours: "", rate: "" });
  const settings = useQuery({ queryKey: ["payroll-settings"], queryFn: getPayrollSettings, enabled: id !== null });
  const rates = settings.data?.overtime_rates ?? [];

  const { data: run } = useQuery({
    queryKey: ["payroll-run", id],
    queryFn: () => getRun(id!),
    enabled: id !== null,
  });

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ["payroll-runs"] });
    qc.invalidateQueries({ queryKey: ["payroll-run", id] });
    qc.invalidateQueries({ queryKey: ["employees"] });
  };

  const approve = useMutation({
    mutationFn: () => approveRun(id!),
    onSuccess: invalidate,
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.couldNotApprove")),
  });
  const pay = useMutation({
    mutationFn: () => payRun(id!, { method: "bank_transfer" }),
    onSuccess: invalidate,
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.couldNotPay")),
  });
  const addLine = useMutation({
    mutationFn: () => line.type === "overtime"
      ? addOvertime(lineFor!, Number(line.hours), line.rate || rates[0]?.code)
      : addPayslipLine(lineFor!, {
        type: line.type, label: line.label, amount: Number(line.amount),
        is_bonus: line.type === "earning" && line.is_bonus,
      }),
    onSuccess: () => { invalidate(); setLineFor(null); setLine({ type: "earning", label: "", amount: "", is_bonus: true, hours: "", rate: "" }); },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pay.addLineError")),
  });

  if (!run) {
    return <Dialog open={id !== null} onClose={onClose} title={t("pay.payRun")}><TableSkeleton rows={3} /></Dialog>;
  }

  const draft = run.status === "draft";

  return (
    <Dialog open={id !== null} onClose={onClose} title={`${run.number} · ${run.period_label}`} className="max-w-3xl">
      <div className="space-y-4">
        <div className="flex items-center gap-3">
          <Badge tone={STATUS_TONE[run.status] ?? "employee"}>{t(`pay.status.${run.status}`)}</Badge>
          <span className="text-sm text-text-2">{t("pay.netTotalLabel")} <strong>{formatTnd(run.net_total)}</strong></span>
          {run.journal_entry_number && <span className="text-xs text-text-3">{t("pay.postedAs")} {run.journal_entry_number}</span>}
        </div>

        <Table>
          <THead>
            <tr>
              <Th>{t("pay.employee")}</Th><Th className="text-right">{t("pay.base")}</Th><Th className="text-right">{t("pay.bonus")}</Th>
              <Th className="text-right">{t("pay.cnss")}</Th><Th className="text-right">{t("pay.irpp")}</Th>
              <Th className="text-right">{t("pay.deductions")}</Th><Th className="text-right">{t("pay.advance")}</Th>
              <Th className="text-right">{t("pay.net")}</Th><Th className="text-right" title={t("ll.leaveBalanceHint")}>{t("ll.leaveBalance")}</Th>{draft && <Th />}
            </tr>
          </THead>
          <TBody>
            {(run.payslips ?? []).map((p) => (
              <tr key={p.id}>
                <Td>{p.employee_name}</Td>
                <Td className="text-right">{formatTnd(p.base_salary)}</Td>
                <Td className="text-right">{Number(p.earnings_total) > 0 ? formatTnd(p.earnings_total) : "—"}</Td>
                <Td className="text-right text-text-2">{Number(p.cnss_employee) > 0 ? formatTnd(p.cnss_employee) : "—"}</Td>
                <Td className="text-right text-text-2">{Number(p.irpp) + Number(p.css) > 0 ? formatTnd(Number(p.irpp) + Number(p.css)) : "—"}</Td>
                <Td className="text-right">{Number(p.deductions_total) > 0 ? formatTnd(p.deductions_total) : "—"}</Td>
                <Td className="text-right">{Number(p.advance_recovered) > 0 ? formatTnd(p.advance_recovered) : "—"}</Td>
                <Td className="text-right font-medium">{formatTnd(p.net_pay)}</Td>
                <Td className="text-right text-text-2">{p.leave_balance ?? 0} {t("hr.dayUnit")}</Td>
                {draft && (
                  <Td className="text-right">
                    <Button size="sm" variant="ghost" onClick={() => { setError(""); setLineFor(p.id); }}>
                      <Plus className="h-3.5 w-3.5" /> {t("pay.line")}
                    </Button>
                  </Td>
                )}
              </tr>
            ))}
          </TBody>
        </Table>

        {error && <p className="text-sm text-danger">{error}</p>}

        <div className="flex gap-2">
          {draft && (
            <Button onClick={() => approve.mutate()} disabled={approve.isPending}>
              {approve.isPending ? t("pay.posting") : t("pay.approvePost")}
            </Button>
          )}
          {run.status === "approved" && (
            <Button onClick={() => pay.mutate()} disabled={pay.isPending}>
              {pay.isPending ? t("pay.paying") : t("pay.markPaid")}
            </Button>
          )}
        </div>

        {!draft && <SalaryTransferPanel key={run.id} runId={run.id} period={run.period_month} />}

        {/* add-line inline form */}
        {lineFor !== null && (
          <div className="space-y-3 rounded-md bg-surface-2 p-3">
            <div className="grid grid-cols-3 gap-3">
              <div className="space-y-1.5"><Label htmlFor="l-type">{t("pay.type")}</Label>
                <Select id="l-type" value={line.type} onChange={(e) => setLine((l) => ({ ...l, type: e.target.value }))}>
                  <option value="earning">{t("pay.bonusEarning")}</option>
                  <option value="deduction">{t("pay.deduction")}</option>
                  <option value="overtime">{t("ll.overtime")}</option>
                </Select></div>
              {line.type === "overtime" ? (
                <>
                  <div className="space-y-1.5"><Label htmlFor="l-rate">{t("ll.ratePct")}</Label>
                    <Select id="l-rate" value={line.rate || rates[0]?.code || ""} onChange={(e) => setLine((l) => ({ ...l, rate: e.target.value }))}>
                      {rates.map((r) => <option key={r.code} value={r.code}>{r.label}</option>)}
                    </Select></div>
                  <div className="space-y-1.5"><Label htmlFor="l-hours">{t("ll.hours")}</Label>
                    <Input id="l-hours" type="number" step="0.25" min="0" value={line.hours} onChange={(e) => setLine((l) => ({ ...l, hours: e.target.value }))} /></div>
                </>
              ) : (
                <>
                  <div className="space-y-1.5"><Label htmlFor="l-label">{t("pay.label")}</Label>
                    <Input id="l-label" value={line.label} onChange={(e) => setLine((l) => ({ ...l, label: e.target.value }))} placeholder={t("pay.linePlaceholder")} /></div>
                  <div className="space-y-1.5"><Label htmlFor="l-amt">{t("subs.amount")}</Label>
                    <Input id="l-amt" type="number" step="0.001" min="0" value={line.amount} onChange={(e) => setLine((l) => ({ ...l, amount: e.target.value }))} /></div>
                </>
              )}
            </div>
            {line.type === "overtime" && <p className="text-xs text-text-3">{t("ll.overtimeLineHint").replace("{h}", String(Math.round((settings.data?.weekly_hours ?? 48) * 52 / 12 * 100) / 100))}</p>}
            <div className="flex gap-2">
              <Button size="sm" onClick={() => addLine.mutate()}
                disabled={(line.type === "overtime" ? !line.hours : !line.label || !line.amount) || addLine.isPending}>{t("common.add")}</Button>
              <Button size="sm" variant="ghost" onClick={() => setLineFor(null)}>{t("common.cancel")}</Button>
            </div>
          </div>
        )}
      </div>
    </Dialog>
  );
}
