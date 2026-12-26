import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { FileDown, MessageSquareText, Plus } from "lucide-react";
import { listRemarks, REMARK_KINDS, SUBJECTS, type Remark } from "@/api/activity";
import { saveFile } from "@/api/payAutomation";
import { PrintLangSelect } from "@/components/PrintLangSelect";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { FilterBar, matchesText, type FilterValues } from "@/components/ui/filter-bar";
import { PageHead } from "@/components/ui/page-head";
import { PeriodPicker } from "@/components/ui/period-picker";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { apiError } from "@/lib/apiError";
import { dayLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import { allTime, isValid } from "@/lib/period";
import { RemarkForm } from "./RemarkForm";
import { KIND_TONE, RemarkView, STATUS_TONE } from "./RemarkView";

export default function RemarksPage() {
  const { t, lang } = useI18n();
  const [period, setPeriod] = useState(allTime);
  const [f, setF] = useState<FilterValues>({});
  const [open, setOpen] = useState<Remark | "new" | null>(null);
  const [error, setError] = useState("");
  const params = { subject_type: f.subject || undefined, kind: f.kind || undefined, status: f.status || undefined, from: period.from || undefined, to: period.to || undefined };
  const q = useQuery({ queryKey: ["remarks", "list", params], queryFn: () => listRemarks(params), enabled: isValid(period), placeholderData: (p) => p });
  const rows = (q.data ?? []).filter((r) => !f.q || matchesText(f.q, r.number, r.title, r.body, r.subject_name, r.author, r.assignee));
  const words = (group: string, keys: readonly string[]) => keys.map((value) => ({ value, label: t(`act.${group}.${value}`) }));
  return (
    <div>
      <PageHead title={t("nav.remarks")} sub={t("rmk.sub")}><Button onClick={() => setOpen("new")}><Plus className="h-4 w-4" /> {t("rmk.new")}</Button></PageHead>
      <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
        <PeriodPicker value={period} onChange={setPeriod} modes={["all", "month", "quarter", "year", "dates"]} />
        <div className="flex items-center gap-2"><PrintLangSelect />
          <Button variant="outline" onClick={() => saveFile("/remarks/pdf", "remarques.pdf", params).then(() => setError("")).catch((e) => setError(e.message || t("common.requestFailed")))}><FileDown className="h-4 w-4" /> {t("act.pdf")}</Button></div>
      </div>
      <FilterBar value={f} onChange={setF} count={rows.length} defs={[
        { key: "q", type: "search", label: t("flt.search") }, { key: "subject", type: "select", label: t("rmk.about"), options: words("subject", SUBJECTS) },
        { key: "kind", type: "select", label: t("rmk.kind"), options: words("kind", REMARK_KINDS) }, { key: "status", type: "select", label: t("rmk.status"), options: words("remark_status", ["open", "in_progress", "resolved"]) },
      ]} />
      {(error || q.error) && <p role="alert" className="mb-3 text-sm text-danger">{error || apiError(q.error, t("common.requestFailed"))}</p>}
      {q.isLoading ? <TableSkeleton rows={5} /> : rows.length === 0 ? <EmptyState icon={MessageSquareText} title={t("rmk.empty")} hint={t("rmk.emptyHint")} /> : (
        <Table filter={false}>
          <THead><tr><Th>{t("rmk.date")}</Th><Th>{t("rmk.about")}</Th><Th>{t("rmk.kind")}</Th><Th>{t("rmk.title")}</Th><Th>{t("rmk.author")}</Th><Th>{t("rmk.assign")}</Th><Th>{t("rmk.due")}</Th><Th>{t("rmk.status")}</Th></tr></THead>
          <TBody>{rows.map((r) => (
            <tr key={r.id} className="cursor-pointer" onClick={() => setOpen(r)}>
              <Td className="whitespace-nowrap">{dayLabel(r.remark_date, lang)}<div className="text-xs text-text-3">{r.number}</div></Td>
              <Td><div className="text-xs text-text-3">{t(`act.subject.${r.subject_type}`)}</div>{r.subject_name}</Td>
              <Td><Badge tone={KIND_TONE[r.kind]}>{t(`act.kind.${r.kind}`)}</Badge></Td>
              <Td className="max-w-xs"><button type="button" className="text-start font-medium hover:underline">{r.title}</button>{r.priority === "high" && <Badge tone="red" className="ms-2">{t("act.priority.high")}</Badge>}</Td>
              <Td>{r.author ?? "—"}</Td><Td>{r.assignee ?? "—"}</Td>
              <Td className="whitespace-nowrap">{r.due_date ? dayLabel(r.due_date, lang) : "—"}{r.late && <Badge tone="red" className="ms-2">{t("rmk.late")}</Badge>}</Td>
              <Td className="whitespace-nowrap"><Badge tone={STATUS_TONE[r.status]}>{t(`act.remark_status.${r.status}`)}</Badge></Td>
            </tr>))}</TBody>
        </Table>
      )}
      <Dialog open={open !== null} onClose={() => setOpen(null)} title={open === "new" || !open ? t("rmk.new") : open.number} className="max-w-2xl">
        {open === "new" ? <RemarkForm onDone={() => setOpen(null)} /> : open && <RemarkView key={open.id + open.status} remark={open} onChange={setOpen} />}
      </Dialog>
    </div>
  );
}
