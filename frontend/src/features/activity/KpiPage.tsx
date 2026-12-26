import { useState } from "react";
import { PageHead } from "@/components/ui/page-head";
import { PeriodPicker } from "@/components/ui/period-picker";
import { useI18n } from "@/lib/i18n";
import { isValid, thisMonth } from "@/lib/period";
import { ActivityReport } from "./ActivityReport";

export default function KpiPage() {
  const { t } = useI18n();
  const [period, setPeriod] = useState(thisMonth);
  return (
    <div>
      <PageHead title={t("nav.kpi")} sub={t("kpi.sub")} />
      <ActivityReport kind="kpi" params={{ from: period.from, to: period.to }} enabled={isValid(period)} tools={<PeriodPicker value={period} onChange={setPeriod} />} />
    </div>
  );
}
