import { downloadOfficialWithholding } from "@/api/officialForms";
import { useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Download, FileDown, Plus } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { downloadCertificate, downloadWithholdingCsv, listWithholdings } from "@/api/withholding";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import { CustomerWithholdingDialog } from "./PaymentWithWithholdingDialog";

type Direction = "outbound" | "inbound";

export default function WithholdingPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [direction, setDirection] = useState<Direction>("outbound");
  const [recording, setRecording] = useState(false);
  const q = useQuery({ queryKey: ["withholdings", year, direction], queryFn: () => listWithholdings(year, direction) });
  const d = q.data;
  const outbound = direction === "outbound";

  return (
    <div>
      <PageHead title={t("wh.title")} sub={t("wh.sub")}>
        <Button variant="outline" onClick={() => downloadWithholdingCsv(year, direction)}>
          <Download className="h-4 w-4" /> CSV
        </Button>
        {!outbound && (
          <Button onClick={() => setRecording(true)}><Plus className="h-4 w-4" /> {t("wh.recordSuffered")}</Button>
        )}
      </PageHead>

      <div className="mb-5 flex flex-wrap items-end gap-4">
        <div className="w-32">
          <Label htmlFor="wh-year">{t("wh.year")}</Label>
          <Select id="wh-year" value={String(year)} onChange={(e) => setYear(Number(e.target.value))}>
            {[0, 1, 2, 3].map((i) => <option key={i} value={thisYear - i}>{thisYear - i}</option>)}
          </Select>
        </div>
        <Segmented
          id="wh-direction"
          value={direction}
          onChange={(v) => setDirection(v as Direction)}
          options={[
            { value: "outbound", label: t("wh.outbound") },
            { value: "inbound", label: t("wh.inbound") },
          ]}
        />
      </div>

      {q.isLoading || !d ? <TableSkeleton rows={5} /> : (
        <div className="space-y-5">
          <div className="grid gap-4 sm:grid-cols-3">
            <Stat label={t("wh.gross")} value={formatTnd(d.total_gross)} />
            <Stat label={outbound ? t("wh.totalWithheld") : t("wh.totalSuffered")} value={formatTnd(d.total_withholding)} strong />
            <Stat label={t("wh.count")} value={String(d.rows.length)} />
          </div>
          <p className="text-xs text-text-3">{outbound ? t("wh.outboundHint") : t("wh.inboundHint")}</p>

          <div className="grid gap-5 xl:grid-cols-2">
            <div>
              <h3 className="mb-2 text-sm font-semibold">{t("wh.byMonth")}</h3>
              <Table>
                <THead><tr><Th>{t("wh.month")}</Th><Th className="text-end">{t("wh.count")}</Th><Th className="text-end">{t("wh.withholding")}</Th></tr></THead>
                <TBody>
                  {d.by_month.filter((m) => m.count > 0).map((m) => (
                    <tr key={m.month}><Td>{m.month}</Td><Td className="text-end">{m.count}</Td><Td className="text-end">{formatTnd(m.withholding)}</Td></tr>
                  ))}
                  {d.by_month.every((m) => m.count === 0) && <tr><Td colSpan={3} className="text-text-3">{t("wh.empty")}</Td></tr>}
                </TBody>
              </Table>
            </div>
            <div>
              <h3 className="mb-2 text-sm font-semibold">{outbound ? t("wh.bySupplier") : t("wh.byCustomer")}</h3>
              <Table>
                <THead><tr><Th>{t("wh.party")}</Th><Th>{t("partners.taxId")}</Th><Th className="text-end">{t("wh.gross")}</Th><Th className="text-end">{t("wh.withholding")}</Th></tr></THead>
                <TBody>
                  {d.by_party.map((p) => (
                    <tr key={p.party_id ?? 0}>
                      <Td>{p.party_name ?? "—"}</Td>
                      <Td>{p.party_tax_id || <span className="text-amber-500">{t("wh.missing")}</span>}</Td>
                      <Td className="text-end">{formatTnd(p.gross)}</Td>
                      <Td className="text-end">{formatTnd(p.withholding)}</Td>
                    </tr>
                  ))}
                  {d.by_party.length === 0 && <tr><Td colSpan={4} className="text-text-3">{t("wh.empty")}</Td></tr>}
                </TBody>
              </Table>
            </div>
          </div>

          <div>
            <h3 className="mb-2 text-sm font-semibold">{t("wh.details")}</h3>
            <Table>
              <THead>
                <tr>
                  <Th>{t("wh.date")}</Th><Th>{t("wh.certificate")}</Th><Th>{t("wh.party")}</Th>
                  <Th className="text-end">{t("wh.rate")}</Th><Th className="text-end">{t("wh.gross")}</Th>
                  <Th className="text-end">{t("wh.withholding")}</Th><Th className="text-end">{t("wh.net")}</Th><Th />
                </tr>
              </THead>
              <TBody>
                {d.rows.map((r) => (
                  <tr key={r.payment_id}>
                    <Td>{r.date}</Td>
                    <Td>{r.certificate_number || "—"}</Td>
                    <Td>{r.party_name ?? "—"}</Td>
                    <Td className="text-end">{r.rate} %</Td>
                    <Td className="text-end">{formatTnd(r.gross)}</Td>
                    <Td className="text-end">{formatTnd(r.withholding)}</Td>
                    <Td className="text-end">{formatTnd(r.net)}</Td>
                    <Td className="text-end">
                      {outbound && (
                        <Button size="sm" variant="ghost" onClick={() => downloadCertificate(r.payment_id, r.certificate_number)}>
                          <FileDown className="h-4 w-4" /> PDF
                        </Button>
                      )}
                      {outbound && (
                        <Button size="sm" variant="ghost" onClick={() => downloadOfficialWithholding(r.payment_id, r.certificate_number)}>
                          <FileDown className="h-4 w-4" /> {t("form.official")}
                        </Button>
                      )}
                    </Td>
                  </tr>
                ))}
                {d.rows.length === 0 && <tr><Td colSpan={8} className="text-text-3">{t("wh.empty")}</Td></tr>}
              </TBody>
            </Table>
          </div>
        </div>
      )}

      {recording && (
        <CustomerWithholdingDialog
          onClose={() => setRecording(false)}
          onSaved={() => { setRecording(false); qc.invalidateQueries({ queryKey: ["withholdings"] }); }}
        />
      )}
    </div>
  );
}

function Stat({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className="rounded-xl border border-border bg-surface-card p-4">
      <div className="text-xs uppercase tracking-wide text-text-3">{label}</div>
      <div className="mt-1 font-semibold" style={{ fontSize: strong ? 24 : 20, color: strong ? "var(--amber-400)" : undefined }}>{value}</div>
    </div>
  );
}
