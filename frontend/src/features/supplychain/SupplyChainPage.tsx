import { useState } from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { setExpectedDate } from "@/api/activity";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PageHead } from "@/components/ui/page-head";
import { PeriodPicker } from "@/components/ui/period-picker";
import { Segmented } from "@/components/ui/segmented";
import { Select } from "@/components/ui/select";
import { ActivityReport } from "@/features/activity/ActivityReport";
import { RequestSelected } from "@/features/purchaserequests/RequestSelected";
import { apiError } from "@/lib/apiError";
import { useI18n } from "@/lib/i18n";
import { isValid, thisYear } from "@/lib/period";

const TABS = ["demand", "tracking", "suppliers"] as const;

export default function SupplyChainPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const [tab, setTab] = useState<(typeof TABS)[number]>("demand");
  const [period, setPeriod] = useState(thisYear);
  const [span, setSpan] = useState({ past: 6, ahead: 1 });
  const [picked, setPicked] = useState<Record<number, number>>({});
  const date = useMutation({ mutationFn: ({ id, value }: { id: number; value: string }) => setExpectedDate(id, value || null), onSuccess: () => qc.invalidateQueries({ queryKey: ["activity"] }) });
  const months = (n: number) => (n === 1 ? t("sc.month1") : t("sc.months").replace("{n}", String(n)));
  return (
    <div>
      <PageHead title={t("nav.supplyChain")} sub={t("sc.sub")} />
      <div className="mb-5"><Segmented id="supply" options={TABS.map((v) => ({ value: v, label: t(`act.title.${v}`) }))} value={tab} onChange={setTab} /></div>
      {tab === "demand" && (
        <ActivityReport key="demand" kind="demand" from="supply" params={span}
          tools={<>
            <div className="space-y-1.5"><Label htmlFor="sc-past">{t("sc.past")}</Label><Select id="sc-past" value={span.past} onChange={(e) => { setSpan({ ...span, past: Number(e.target.value) }); setPicked({}); }}>{[3, 6, 12].map((n) => <option key={n} value={n}>{months(n)}</option>)}</Select></div>
            <div className="space-y-1.5"><Label htmlFor="sc-ahead">{t("sc.ahead")}</Label><Select id="sc-ahead" value={span.ahead} onChange={(e) => { setSpan({ ...span, ahead: Number(e.target.value) }); setPicked({}); }}>{[1, 2, 3, 6].map((n) => <option key={n} value={n}>{months(n)}</option>)}</Select></div>
          </>}
          first={{ head: t("sc.select"), cell: (r) => Number(r.to_get) > 0 && r.how === "buy" && <input type="checkbox" aria-label={`${t("sc.select")} ${r.name}`} checked={Number(r.id) in picked}
            onChange={(e) => setPicked((p) => { const next = { ...p }; if (e.target.checked) next[Number(r.id)] = Number(r.to_get); else delete next[Number(r.id)]; return next; })} /> }}>
          {() => <div className="space-y-2"><RequestSelected reason={t("sc.reason")} lines={Object.entries(picked).map(([id, quantity]) => ({ product: Number(id), quantity }))} onDone={() => setPicked({})} /><p className="text-xs text-text-3">{t("sc.hint")}</p></div>}
        </ActivityReport>
      )}
      {tab === "tracking" && <>
        {date.error && <p role="alert" className="mb-3 text-sm text-danger">{apiError(date.error, t("common.requestFailed"))}</p>}
        <ActivityReport key="tracking" kind="tracking" from="supply" params={{}}
          cell={(key, r) => key === "expected" && r.direction === "in"
            ? <Input type="date" className="w-40" aria-label={t("sc.setDate").replace("{n}", String(r.number))} defaultValue={String(r.expected ?? "")} onBlur={(e) => { if (e.target.value !== (r.expected ?? "")) date.mutate({ id: Number(r.id), value: e.target.value }); }} />
            : key === "late_days" && Number(r.late_days) > 0 ? <Badge tone="red">{r.late_days}</Badge> : undefined} />
      </>}
      {tab === "suppliers" && <ActivityReport key="suppliers" kind="suppliers" from="supply" params={{ from: period.from, to: period.to }} enabled={isValid(period)} tools={<PeriodPicker value={period} onChange={setPeriod} />} />}
    </div>
  );
}
