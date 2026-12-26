import { useState } from "react";
import { PageHead } from "@/components/ui/page-head";
import { PeriodPicker } from "@/components/ui/period-picker";
import { Segmented } from "@/components/ui/segmented";
import { ActivityReport } from "@/features/activity/ActivityReport";
import { useI18n } from "@/lib/i18n";
import { isValid, thisMonth } from "@/lib/period";
import { Boms } from "./Boms";
import { MaterialNeeds } from "./MaterialNeeds";
import { Planning } from "./Planning";
import { WorkOrders } from "./WorkOrders";

const TABS = ["orders", "plan", "needs", "boms", "report"] as const;

export default function ManufacturingPage() {
  const { t } = useI18n();
  const [tab, setTab] = useState<(typeof TABS)[number]>("orders");
  const [period, setPeriod] = useState(thisMonth);
  return (
    <div>
      <PageHead title={t("nav.manufacturing")} sub={t("mfg.sub")} />
      <div className="mb-5"><Segmented id="mfg" options={TABS.map((v) => ({ value: v, label: t(`mfg.tab.${v}`) }))} value={tab} onChange={setTab} /></div>
      {tab === "orders" && <WorkOrders />}
      {tab === "plan" && <Planning />}
      {tab === "needs" && <MaterialNeeds />}
      {tab === "boms" && <Boms />}
      {tab === "report" && <ActivityReport kind="production" from="workshop" params={{ from: period.from, to: period.to }} enabled={isValid(period)} tools={<PeriodPicker value={period} onChange={setPeriod} />} />}
    </div>
  );
}
