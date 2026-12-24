import { useRef, useState, type DragEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Camera, FileUp, ScanLine } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { listScans, setAutoPost, uploadScan, type Scan } from "@/api/scans";
import { useAuth } from "@/features/auth/AuthContext";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { ScanDialog, scanError } from "./ScanDialog";

const TONE: Record<Scan["status"], string> = { reading: "sky", review: "amber", posted: "green" };
const ACCEPT = "image/png,image/jpeg,image/webp,application/pdf";

/** Scan any paper (STEG, SONEDE, receipt, invoice…): it is read and booked by itself. */
export default function ScanPage() {
  const { t } = useI18n();
  const { user } = useAuth();
  const qc = useQueryClient();
  const files = useRef<HTMLInputElement>(null);
  const camera = useRef<HTMLInputElement>(null);
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [openId, setOpenId] = useState<number | null>(null);
  const [errors, setErrors] = useState<string[]>([]);
  const [over, setOver] = useState(false);
  const list = useQuery({
    queryKey: ["scans", status, page],
    queryFn: () => listScans({ page, ...(status ? { status } : {}) }),
    // Follow the papers being read.
    refetchInterval: (q) => (q.state.data?.counts.reading ? 4000 : false),
  });
  const refresh = () => qc.invalidateQueries({ queryKey: ["scans"] });

  const upload = useMutation({
    mutationFn: async (chosen: File[]) => {
      const failed: string[] = [];
      for (const f of chosen) {
        try {
          await uploadScan(f);
        } catch (e) {
          failed.push(`${f.name} : ${scanError(e, t("common.requestFailed"))}`);
        }
      }
      return failed;
    },
    onSuccess: (failed) => { setErrors(failed); setStatus(""); setPage(1); refresh(); },
  });
  const auto = useMutation({ mutationFn: setAutoPost, onSuccess: refresh });
  const send = (l: FileList | null) => { if (l?.length && !upload.isPending) upload.mutate(Array.from(l)); };
  const drop = (e: DragEvent) => { e.preventDefault(); setOver(false); send(e.dataTransfer.files); };

  const d = list.data;
  const counts = d?.counts ?? {};
  const tabs: [string, number][] = [["", (counts.reading ?? 0) + (counts.review ?? 0) + (counts.posted ?? 0)], ["reading", counts.reading ?? 0], ["review", counts.review ?? 0], ["posted", counts.posted ?? 0]];

  return (
    <div className="space-y-5">
      <PageHead title={t("nav.scan")} sub={t("sc.sub")} />

      <section onDragOver={(e) => { e.preventDefault(); setOver(true); }} onDragLeave={() => setOver(false)} onDrop={drop}
        className={`flex flex-col items-center gap-4 rounded-xl border-2 border-dashed p-8 text-center ${over ? "border-accent" : "border-[color:var(--border)]"}`}>
        <ScanLine className="h-8 w-8 text-text-3" />
        <p className="max-w-xl text-sm text-text-2">{t("sc.drop")}</p>
        <div className="flex flex-wrap justify-center gap-3">
          <Button loading={upload.isPending} disabled={upload.isPending} onClick={() => files.current?.click()}><FileUp className="h-4 w-4" /> {t("sc.choose")}</Button>
          <Button variant="outline" disabled={upload.isPending} onClick={() => camera.current?.click()}><Camera className="h-4 w-4" /> {t("sc.camera")}</Button>
        </div>
        <input ref={files} type="file" multiple hidden accept={ACCEPT} aria-label={t("sc.choose")} onChange={(e) => { send(e.target.files); e.target.value = ""; }} />
        <input ref={camera} type="file" hidden accept="image/*" capture="environment" aria-label={t("sc.camera")} onChange={(e) => { send(e.target.files); e.target.value = ""; }} />
        <p className="text-xs text-text-3">{t("sc.formats")}</p>
      </section>
      {errors.length > 0 && <ul role="alert" className="space-y-1 text-sm text-danger">{errors.map((e) => <li key={e}>{e}</li>)}</ul>}

      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap gap-2">
          {tabs.map(([key, n]) => (
            <Button key={key} size="sm" variant={status === key ? "primary" : "outline"} aria-pressed={status === key} onClick={() => { setStatus(key); setPage(1); }}>
              {t(`sc.tab.${key || "all"}`)} ({n})
            </Button>
          ))}
        </div>
        {d && (
          <label className="flex items-center gap-2 text-sm text-text-2">
            <input type="checkbox" checked={d.auto_post} disabled={auto.isPending || user?.role !== "admin"} onChange={(e) => auto.mutate(e.target.checked)} />
            {t("sc.auto")}
          </label>
        )}
      </div>

      {list.isLoading ? <TableSkeleton rows={4} /> : !d ? <p className="text-danger">{t("common.requestFailed")}</p> : d.results.length === 0 ? (
        <EmptyState icon={ScanLine} title={t("sc.empty")} hint={t("sc.emptyHint")} />
      ) : (
        <Table>
          <THead><tr><Th>{t("sc.paper")}</Th><Th>{t("sc.for")}</Th><Th>{t("common.date")}</Th><Th className="text-end">{t("sc.total")}</Th><Th>{t("sc.state")}</Th></tr></THead>
          <TBody>
            {d.results.map((s) => (
              <tr key={s.id}>
                <Td>
                  <button className="text-start font-medium text-accent" onClick={() => setOpenId(s.id)}>{s.supplier_name ?? s.filename}</button>
                  <div className="text-xs text-text-3">{[s.data ? t(`sc.kind.${s.data.kind}`) : null, s.data?.number, s.vendor_bill_number].filter(Boolean).join(" · ") || s.filename}</div>
                </Td>
                <Td>{s.data?.category ? t(`sc.cat.${s.data.category}`) : "—"}</Td>
                <Td>{s.data?.date ?? "—"}</Td>
                <Td className="text-end">{s.data?.total != null ? formatTnd(s.data.total) : "—"}</Td>
                <Td>
                  <Badge tone={TONE[s.status]} className="normal-case">{t(`sc.status.${s.status}`)}</Badge>
                  <div className="mt-1 text-xs text-text-3">
                    {s.status === "posted" ? [t(s.auto_posted ? "sc.byErp" : "sc.byHand"), t(s.vendor_bill_status === "paid" ? "sc.paid" : "sc.toPay")].join(" · ")
                      : s.status === "review" && s.issues[0] ? t(`sc.issue.${s.issues[0]}`) + (s.issues.length > 1 ? ` (+${s.issues.length - 1})` : "") : ""}
                  </div>
                </Td>
              </tr>
            ))}
          </TBody>
        </Table>
      )}
      {d && (d.previous || d.next) && (
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="outline" disabled={!d.previous} onClick={() => setPage((p) => p - 1)}>{t("sc.prev")}</Button>
          <Button size="sm" variant="outline" disabled={!d.next} onClick={() => setPage((p) => p + 1)}>{t("sc.next")}</Button>
        </div>
      )}
      {openId !== null && <ScanDialog key={openId} id={openId} onClose={() => setOpenId(null)} onChanged={refresh} />}
    </div>
  );
}
