import { today } from "@/lib/dates";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Download } from "lucide-react";
import { createRemittance, downloadRemittance, listRemittanceCandidates, listRemittances } from "@/api/bankingTools";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { Table, TBody, Td, Th, THead } from "@/components/ui/table";
import { INSTRUMENT_STATUS, formatTnd, label } from "@/lib/tnLabels";
import { useI18n } from "@/lib/i18n";
import type { InstrumentKind } from "@/types";

/** Bordereau de remise: pick the cheques or traites going to the bank and print the slip. */
export function RemittanceDialog({ open, onClose, kind, bankAccounts, onChanged }: {
  open: boolean;
  onClose: () => void;
  kind: InstrumentKind;
  bankAccounts: { id: number; label: string; bank_name: string | null }[];
  onChanged: () => void;
}) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [chosen, setChosen] = useState("");
  const [date, setDate] = useState(today());
  const [picked, setPicked] = useState<number[]>([]);
  const [error, setError] = useState("");
  const accountId = Number(chosen || (bankAccounts[0]?.id ?? 0));

  const { data: items } = useQuery({
    queryKey: ["remittance-candidates", kind, accountId],
    queryFn: () => listRemittanceCandidates(kind, accountId),
    enabled: open && !!accountId,
  });
  const { data: past } = useQuery({ queryKey: ["remittances", kind], queryFn: () => listRemittances(kind), enabled: open });

  const selected = (items ?? []).filter((i) => picked.includes(i.id));
  const pdf = (r: Parameters<typeof downloadRemittance>[0]) => downloadRemittance(r).catch((e) => setError(e?.message ?? t("bt.downloadError")));
  const create = useMutation({
    mutationFn: () => createRemittance({ kind, bank_account_id: accountId, remittance_date: date, instrument_ids: selected.map((i) => i.id) }),
    onSuccess: (r) => {
      setPicked([]);
      setError("");
      qc.invalidateQueries({ queryKey: ["remittance-candidates"] });
      qc.invalidateQueries({ queryKey: ["remittances"] });
      onChanged();
      pdf(r);
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("bt.saveError")),
  });

  return (
    <Dialog open={open} onClose={onClose} title={t(`bt.rem.title.${kind}`)} className="max-w-3xl">
      <div className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <Label htmlFor="rm-account">{t("inst.depositInto")}</Label>
            <Select id="rm-account" value={accountId || ""} onChange={(e) => { setChosen(e.target.value); setPicked([]); }}>
              {bankAccounts.map((a) => <option key={a.id} value={a.id}>{a.label} · {a.bank_name}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="rm-date">{t("bt.rem.date")}</Label>
            <Input id="rm-date" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
          </div>
        </div>

        {!accountId ? <p className="text-sm text-text-3">{t("bnk.noAccount")}</p> : !items ? <TableSkeleton rows={3} /> : items.length === 0 ? (
          <p className="text-sm text-text-3">{t("bt.rem.none")}</p>
        ) : (
          <Table>
            <THead>
              <tr>
                <Th>
                  <input type="checkbox" aria-label={t("bt.selectAll")} checked={selected.length === items.length}
                    onChange={(e) => setPicked(e.target.checked ? items.map((i) => i.id) : [])} />
                </Th>
                <Th>{t("inst.instrumentNumber")}</Th><Th>{t("inst.counterparty")}</Th><Th>{t("inst.dueDate")}</Th>
                <Th>{t("common.status")}</Th><Th className="text-right">{t("subs.amount")}</Th>
              </tr>
            </THead>
            <TBody>
              {items.map((i) => (
                <tr key={i.id}>
                  <Td>
                    <input type="checkbox" aria-label={i.number} checked={picked.includes(i.id)}
                      onChange={(e) => setPicked((p) => (e.target.checked ? [...p, i.id] : p.filter((x) => x !== i.id)))} />
                  </Td>
                  <Td>{i.instrument_reference || i.number}</Td><Td>{i.counterparty_name || "—"}</Td><Td>{i.due_date ?? "—"}</Td>
                  <Td>{label(INSTRUMENT_STATUS, i.status)}</Td><Td className="text-right">{formatTnd(i.amount)}</Td>
                </tr>
              ))}
            </TBody>
          </Table>
        )}
        <p className="text-xs text-text-3">{t("bt.rem.hint")}</p>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex items-center justify-between gap-3">
          <span className="text-sm text-text-2">
            {selected.length} · <strong>{formatTnd(selected.reduce((s, i) => s + Number(i.amount), 0))}</strong>
          </span>
          <Button onClick={() => create.mutate()} disabled={!selected.length || !date || create.isPending}>{t("bt.rem.create")}</Button>
        </div>

        {(past?.results ?? []).length > 0 && (
          <div className="space-y-2">
            <Label>{t("bt.rem.past")}</Label>
            <ul className="space-y-1 text-sm">
              {past!.results.map((r) => (
                <li key={r.id} className="flex items-center justify-between rounded-md bg-surface-2 p-2">
                  <span>{r.number} · {r.remittance_date} · {r.bank_account_label} · {r.items_count} · {formatTnd(r.total)}</span>
                  <Button size="sm" variant="ghost" onClick={() => pdf(r)}><Download className="h-3.5 w-3.5" /> PDF</Button>
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>
    </Dialog>
  );
}
