import { useRef, useState } from "react";
import { Link } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Download, FileCheck2, PenLine, RefreshCw, Send, Upload, Wrench } from "lucide-react";
import { PageHead } from "@/components/ui/page-head";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import {
  downloadEInvoice, einvoiceAction, importEInvoice, listEInvoices, prepareEInvoice,
  type EInvoice, type PendingDoc,
} from "@/api/einvoices";
import { formatTnd } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";

const TONE: Record<string, string> = { draft: "sky", signed: "amber", sent: "amber", accepted: "green", rejected: "red" };
const errText = (e: any, fb: string) => e?.response?.data?.detail ?? e?.response?.data?.message ?? fb;

export default function EInvoicesPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["einvoices"], queryFn: listEInvoices });
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const file = useRef<HTMLInputElement>(null);
  const done = (e: EInvoice) => { setMsg({ ok: true, text: `${e.number} : ${t(`ei.st.${e.status}`)}` }); qc.invalidateQueries({ queryKey: ["einvoices"] }); };
  const fail = (e: unknown) => setMsg({ ok: false, text: errText(e, t("fs.error")) });
  const prepare = useMutation({ mutationFn: prepareEInvoice, onSuccess: done, onError: fail });
  const act = useMutation({ mutationFn: ({ id, a }: { id: number; a: "rebuild" | "sign" | "send" | "refresh" }) => einvoiceAction(id, a), onSuccess: done, onError: fail });
  const upload = useMutation({ mutationFn: importEInvoice, onSuccess: done, onError: fail });
  const busy = prepare.isPending || act.isPending || upload.isPending;
  const setup = q.data?.setup;

  return (
    <div className="space-y-6">
      <PageHead title={t("ei.title")} sub={t("ei.sub")}>
        <input ref={file} type="file" accept=".xml,application/xml,text/xml" className="hidden"
          onChange={(e) => { const f = e.target.files?.[0]; if (f) upload.mutate(f); e.target.value = ""; }} />
        <Button variant="secondary" disabled={busy} onClick={() => file.current?.click()}><Upload className="h-4 w-4" /> {t("ei.import")}</Button>
      </PageHead>

      {setup && (
        <div className="grid gap-3 sm:grid-cols-3">
          <SetupCard ok={setup.scope !== "off"} title={t("ei.scope")} value={t(`ei.scope.${setup.scope}`) + (setup.since ? ` · ${t("ei.since")} ${setup.since}` : "")}
            hint={<Link to="/settings/localization" className="underline">{t("ei.changeSettings")}</Link>} />
          <SetupCard ok={setup.certificate.installed} title={t("ei.certificate")}
            value={setup.certificate.installed ? `${setup.certificate.name} · ${t("ei.expires")} ${setup.certificate.expires}` : t("ei.noCertificate")}
            hint={setup.certificate.error ?? t("ei.certificateHint")} />
          <SetupCard ok={setup.connected} title={t("ei.connection")} value={setup.connected ? t("ei.connected") : t("ei.notConnected")} hint={t("ei.connectionHint")} />
        </div>
      )}
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}

      {q.isLoading || !q.data ? <TableSkeleton rows={6} /> : (
        <>
          <section className="space-y-2">
            <h3 className="font-semibold">{t("ei.pending")} ({q.data.pending.length})</h3>
            <Table>
              <THead><tr><Th>{t("ei.document")}</Th><Th>{t("fs.date")}</Th><Th>{t("wh.customer")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th /></tr></THead>
              <TBody>
                {q.data.pending.map((d: PendingDoc) => (
                  <tr key={`${d.document_type}${d.document_id}`}>
                    <Td><span className="font-medium">{d.number}</span> <span className="text-xs text-text-3">{t(`ei.type.${d.document_type}`)}</span></Td>
                    <Td>{d.date}</Td><Td>{d.customer_name}</Td><Td className="text-end">{formatTnd(d.total)}</Td>
                    <Td className="text-end">
                      {d.issues.length > 0
                        ? <span className="text-xs text-danger">{d.issues.map((i) => t(`ei.issue.${i}`)).join(" · ")}</span>
                        : <Button size="sm" disabled={busy} onClick={() => prepare.mutate(d)}><Wrench className="h-4 w-4" /> {t("ei.prepare")}</Button>}
                    </Td>
                  </tr>
                ))}
                {q.data.pending.length === 0 && <tr><Td colSpan={5} className="text-text-3">{setup?.scope === "off" ? t("ei.scopeOff") : t("ei.nonePending")}</Td></tr>}
              </TBody>
            </Table>
          </section>

          <section className="space-y-2">
            <h3 className="font-semibold">{t("ei.list")}</h3>
            <Table>
              <THead><tr><Th>{t("ei.document")}</Th><Th>{t("wh.customer")}</Th><Th className="text-end">{t("decl.amount")}</Th><Th>{t("decl.status")}</Th><Th>{t("ei.ttnRef")}</Th><Th /></tr></THead>
              <TBody>
                {q.data.results.map((e) => (
                  <tr key={e.id}>
                    <Td><span className="font-medium">{e.number}</span> <span className="text-xs text-text-3">{t(`ei.type.${e.document_type}`)}</span></Td>
                    <Td>{e.customer_name}</Td><Td className="text-end">{formatTnd(e.total)}</Td>
                    <Td>
                      <Badge tone={TONE[e.status]}>{t(`ei.st.${e.status}`)}</Badge>
                      {e.signer && <div className="text-xs text-text-3">{t("ei.signedBy")} {e.signer}</div>}
                      {(e.errors.length > 0 || e.ttn_message) && <div className="max-w-xs text-xs text-danger">{[...e.errors, e.ttn_message].filter(Boolean).join(" · ")}</div>}
                    </Td>
                    <Td className="font-mono text-xs">{e.ttn_reference ?? "—"}</Td>
                    <Td>
                      <div className="flex flex-wrap justify-end gap-1">
                        <Button size="sm" variant="ghost" title={t("ei.download")} onClick={() => downloadEInvoice(e)}><Download className="h-4 w-4" /></Button>
                        {e.status === "draft" && <Button size="sm" disabled={busy || !setup?.certificate.installed} title={setup?.certificate.installed ? "" : t("ei.signElsewhere")}
                          onClick={() => act.mutate({ id: e.id, a: "sign" })}><PenLine className="h-4 w-4" /> {t("ei.sign")}</Button>}
                        {e.status === "signed" && <Button size="sm" disabled={busy || !setup?.connected}
                          onClick={() => window.confirm(t("ei.sendConfirm")) && act.mutate({ id: e.id, a: "send" })}><Send className="h-4 w-4" /> {t("ei.send")}</Button>}
                        {e.status === "sent" && <Button size="sm" variant="secondary" disabled={busy} onClick={() => act.mutate({ id: e.id, a: "refresh" })}><RefreshCw className="h-4 w-4" /> {t("ei.refresh")}</Button>}
                        {["draft", "signed", "rejected"].includes(e.status) && <Button size="sm" variant="ghost" disabled={busy}
                          onClick={() => act.mutate({ id: e.id, a: "rebuild" })}><FileCheck2 className="h-4 w-4" /> {t("ei.rebuild")}</Button>}
                      </div>
                    </Td>
                  </tr>
                ))}
                {q.data.results.length === 0 && <tr><Td colSpan={6} className="text-text-3">{t("ei.none")}</Td></tr>}
              </TBody>
            </Table>
          </section>
          <p className="text-xs text-text-3">{t("ei.howto")}</p>
        </>
      )}
    </div>
  );
}

function SetupCard({ ok, title, value, hint }: { ok: boolean; title: string; value: string; hint: React.ReactNode }) {
  return (
    <div className="erp-card space-y-1 p-4">
      <div className="flex items-center justify-between"><span className="text-xs uppercase text-text-3">{title}</span><Badge tone={ok ? "green" : "amber"}>{ok ? "✓" : "!"}</Badge></div>
      <p className="text-sm font-medium">{value}</p>
      <p className="text-xs text-text-3">{hint}</p>
    </div>
  );
}
