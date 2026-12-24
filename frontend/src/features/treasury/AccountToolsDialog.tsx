import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Printer } from "lucide-react";
import {
  getAccountTools, getBankAccount, printLayoutTest, savePrintLayout, saveRib, saveTransferFormat,
  type AccountTools, type Lang, type PrintLayout, type TransferFormat,
} from "@/api/bankingTools";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { TableSkeleton } from "@/components/ui/skeleton";
import { useI18n } from "@/lib/i18n";
import type { InstrumentKind } from "@/types";

/** Per bank account: where to print on its cheques and traites, and its salary file format. */
export function AccountToolsDialog({ account, onClose }: { account: { id: number; label: string } | null; onClose: () => void }) {
  const { t } = useI18n();
  const [tab, setTab] = useState<InstrumentKind | "transfer">("cheque");
  const { data } = useQuery({
    queryKey: ["bank-account-tools", account?.id],
    queryFn: () => getAccountTools(account!.id),
    enabled: !!account,
  });

  return (
    <Dialog open={!!account} onClose={onClose} title={`${t("bt.settings")} · ${account?.label ?? ""}`} className="max-w-3xl">
      <div className="space-y-4">
        <Segmented id="account-tools" value={tab} onChange={(v) => setTab(v as typeof tab)}
          options={[
            { value: "cheque", label: t("bt.tab.cheque") },
            { value: "traite", label: t("bt.tab.traite") },
            { value: "transfer", label: t("bt.tab.transfer") },
          ]} />
        {!data || !account ? <TableSkeleton rows={4} />
          : tab === "transfer" ? <TransferForm key={account.id} id={account.id} tools={data} />
          : <LayoutForm key={`${account.id}-${tab}`} id={account.id} kind={tab} initial={data.print_layouts[tab]} />}
      </div>
    </Dialog>
  );
}

function useSaved(id: number) {
  const qc = useQueryClient();
  return (d: AccountTools) => qc.setQueryData(["bank-account-tools", id], d);
}

function LayoutForm({ id, kind, initial }: { id: number; kind: InstrumentKind; initial: PrintLayout }) {
  const { t } = useI18n();
  const store = useSaved(id);
  const [f, setF] = useState(initial);
  const [lang, setLang] = useState<Lang>("fr");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const fail = (e: any) => setMsg({ ok: false, text: e?.response?.data?.detail ?? e?.response?.data?.message ?? e?.message ?? t("bt.saveError") });

  const save = useMutation({
    mutationFn: () => savePrintLayout(id, kind, f),
    onSuccess: (d) => { store(d); setMsg({ ok: true, text: t("bt.saved") }); },
    onError: fail,
  });
  // Print what is on screen, so save first.
  const test = useMutation({
    mutationFn: async () => { store(await savePrintLayout(id, kind, f)); await printLayoutTest(id, kind, lang); },
    onSuccess: () => setMsg({ ok: true, text: t("bt.saved") }),
    onError: fail,
  });

  const field = (key: string, patch: Partial<PrintLayout["fields"][string]>) =>
    setF((v) => ({ ...v, fields: { ...v.fields, [key]: { ...v.fields[key], ...patch } } }));

  return (
    <div className="space-y-4">
      <p className="text-sm text-text-3">{t("bt.layoutHint")}</p>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
        {(["width", "height", "offset_x", "offset_y", "line_height"] as const).map((k) => (
          <div key={k} className="space-y-1.5">
            <Label htmlFor={`pl-${k}`}>{t(`bt.pl.${k}`)}</Label>
            <Input id={`pl-${k}`} type="number" step="0.5" value={f[k]} onChange={(e) => setF((v) => ({ ...v, [k]: Number(e.target.value) }))} />
          </div>
        ))}
      </div>
      <div className="overflow-x-auto">
        <table className="w-full min-w-[34rem] text-sm">
          <thead>
            <tr className="text-left text-xs text-text-3">
              <th className="pb-1 font-normal">{t("bt.pl.field")}</th>
              {(["x", "y", "width", "size"] as const).map((k) => <th key={k} className="pb-1 ps-2 font-normal">{t(`bt.pl.f_${k}`)}</th>)}
            </tr>
          </thead>
          <tbody>
            {Object.entries(f.fields).map(([key, v]) => (
              <tr key={key}>
                <td className="py-1">
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={v.show} onChange={(e) => field(key, { show: e.target.checked })} />
                    {t(`bt.f.${key}`)}
                  </label>
                </td>
                {(["x", "y", "width", "size"] as const).map((k) => (
                  <td key={k} className="py-1 ps-2">
                    <Input type="number" step="0.5" min="0" className="h-8 w-20" aria-label={`${t(`bt.f.${key}`)} ${t(`bt.pl.f_${k}`)}`}
                      value={v[k]} onChange={(e) => field(key, { [k]: Number(e.target.value) })} />
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}
      <div className="flex flex-wrap items-center gap-2">
        <Button onClick={() => save.mutate()} disabled={save.isPending}>{t("common.save")}</Button>
        <Button variant="secondary" onClick={() => test.mutate()} disabled={test.isPending}>
          <Printer className="h-4 w-4" /> {t("bt.testPrint")}
        </Button>
        <Select aria-label={t("bt.wordsLang")} className="w-36" value={lang} onChange={(e) => setLang(e.target.value as Lang)}>
          <option value="fr">Français</option>
          <option value="ar">العربية</option>
        </Select>
      </div>
    </div>
  );
}

function TransferForm({ id, tools }: { id: number; tools: AccountTools }) {
  const { t } = useI18n();
  const qc = useQueryClient();
  const store = useSaved(id);
  const [f, setF] = useState<TransferFormat>(tools.transfer_format);
  const [rib, setRib] = useState("");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const { data: account } = useQuery({ queryKey: ["bank-account", id], queryFn: () => getBankAccount(id) });
  useEffect(() => { if (account) setRib(account.rib); }, [account]);

  const save = useMutation({
    mutationFn: async () => {
      if (account && rib !== account.rib) {
        await saveRib(id, rib);
        qc.invalidateQueries({ queryKey: ["bank-account", id] });
        qc.invalidateQueries({ queryKey: ["bank-accounts"] });
      }
      return saveTransferFormat(id, f);
    },
    onSuccess: (d) => { store(d); setMsg({ ok: true, text: t("bt.saved") }); },
    onError: (e: any) => setMsg({ ok: false, text: e?.response?.data?.detail ?? t("bt.saveError") }),
  });
  const set = (k: keyof TransferFormat) => (e: { target: { value: string } }) => setF((v) => ({ ...v, [k]: e.target.value }));

  return (
    <div className="space-y-4">
      <p className="text-sm text-text-3">{t("bt.transferHint")}</p>
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="space-y-1.5">
          <Label htmlFor="tf-rib">{t("bt.ourRib")}</Label>
          <Input id="tf-rib" value={rib} maxLength={30} onChange={(e) => setRib(e.target.value)} disabled={!account} />
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="tf-ext">{t("bt.extension")}</Label>
          <Select id="tf-ext" value={f.extension} onChange={set("extension")}>
            <option value="csv">.csv</option><option value="txt">.txt</option>
          </Select>
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="tf-enc">{t("bt.encoding")}</Label>
          <Select id="tf-enc" value={f.encoding} onChange={set("encoding")}>
            <option value="utf-8">UTF-8</option><option value="windows-1252">Windows-1252</option><option value="ascii">{t("bt.ascii")}</option>
          </Select>
        </div>
      </div>
      {(["header", "line", "footer"] as const).map((k) => (
        <div key={k} className="space-y-1.5">
          <Label htmlFor={`tf-${k}`}>{t(`bt.tf.${k}`)}</Label>
          <Input id={`tf-${k}`} dir="ltr" className="font-mono text-xs" value={f[k]} onChange={set(k)} />
        </div>
      ))}
      <label className="flex items-center gap-2 text-sm text-text-2">
        <input type="checkbox" checked={f.uppercase} onChange={(e) => setF((v) => ({ ...v, uppercase: e.target.checked }))} />
        {t("bt.uppercase")}
      </label>
      <div className="space-y-2 rounded-md bg-surface-2 p-3 text-xs text-text-2">
        <p>{t("bt.tokensLine")}</p>
        <p dir="ltr" className="break-words font-mono">{tools.tokens.line.map((k) => `{${k}}`).join(" ")}</p>
        <p>{t("bt.tokensCommon")}</p>
        <p dir="ltr" className="break-words font-mono">{tools.tokens.common.map((k) => `{${k}}`).join(" ")}</p>
        <p>{t("bt.tokensWidth")}</p>
        <p dir="ltr" className="font-mono">{"{name:30}   {amount_millimes:012}   {total:>15}   {date|dmY}"}</p>
      </div>
      {msg && <p className={`text-sm ${msg.ok ? "text-positive" : "text-danger"}`}>{msg.text}</p>}
      <Button onClick={() => save.mutate()} disabled={save.isPending}>{t("common.save")}</Button>
    </div>
  );
}
