import { useMemo, useState } from "react";
import { keepPreviousData, useQuery } from "@tanstack/react-query";
import { Check, Sparkles } from "lucide-react";
import { getDashboardStats, getForecast } from "@/api/reports";
import { TreasuryCards } from "@/features/dashboard/TreasuryCards";
import { useAuth } from "@/features/auth/AuthContext";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { KpiCard } from "@/components/ui/kpi-card";
import { PageHead } from "@/components/ui/page-head";
import { Skeleton } from "@/components/ui/skeleton";
import { Sparkline } from "@/components/ui/sparkline";
import { useNavigate } from "react-router-dom";
import { PeriodPicker } from "@/components/ui/period-picker";
import { useI18n } from "@/lib/i18n";
import { localeOf } from "@/lib/dates";
import { isValid, paramsOf, periodLabel, previous, thisMonth } from "@/lib/period";

/** Change in percent, or null when there was nothing before to compare with. */
function pctDelta(current: number, previous: number): number | null {
  if (!previous) return null;
  return Math.round(((current - previous) / previous) * 1000) / 10;
}
function greetingKey() {
  const h = new Date().getHours();
  if (h < 12) return "dash.morning";
  if (h < 18) return "dash.afternoon";
  return "dash.evening";
}

export default function DashboardPage() {
  const { user } = useAuth();
  // Treasury figures and purchase orders are manager-level (see the rights
  // matrix); the API refuses them to employees, so the UI does not offer them.
  const canManage = user?.role === "admin" || user?.role === "manager" || user?.role === "super_admin";
  const { t, lang } = useI18n();
  const navigate = useNavigate();
  const [period, setPeriod] = useState(thisMonth);
  const [dismissed, setDismissed] = useState(false);
  const prev = useMemo(() => previous(period), [period]);
  const compared = t("per.compared").replace("{period}", periodLabel(prev, lang, t));
  const num = (n: number) => n.toLocaleString(localeOf(lang), { maximumFractionDigits: 3 });

  const { data, isLoading } = useQuery({
    queryKey: ["dashboard", period.from, period.to],
    queryFn: () => getDashboardStats(paramsOf(period)),
    enabled: isValid(period),
    placeholderData: keepPreviousData,
  });
  const { data: prevData } = useQuery({
    queryKey: ["dashboard", prev.from, prev.to],
    queryFn: () => getDashboardStats(paramsOf(prev)),
    enabled: isValid(period),
  });
  const { data: forecast } = useQuery({ queryKey: ["forecast"], queryFn: getForecast });

  const series = data?.series ?? [];
  const revenueSeries = series.map((d) => d.revenue);
  const firstName = user?.first_name || (user?.email?.split("@")[0] ?? "");

  // headline insight, derived from the most urgent real signal
  const risk = forecast?.stockout_risk?.[0];
  const low = data?.low_stock?.[0];
  const fill = (key: string, values: Record<string, string | number>) =>
    Object.entries(values).reduce((text, [k, v]) => text.replace(`{${k}}`, String(v)), t(key));
  const insight = risk
    ? `${fill("dash.insight.risk", { name: risk.name, perDay: risk.daily_consumption, days: risk.days_until_stockout ?? 0 })} ${t(canManage ? "dash.insight.order" : "dash.insight.tell")}`
    : low
      ? `${fill("dash.insight.low", { name: low.name, left: Number(low.quantity_in_stock), min: Number(low.min_stock_level) })} ${t(canManage ? "dash.insight.order" : "dash.insight.tell")}`
      : t("dash.insight.ok");

  return (
    <div>
      <PageHead title={`${t(greetingKey())}, ${firstName}`} sub={t("dash.sub")}>
        <Button variant="primary" size="md" icon={<Sparkles size={16} />} onClick={() => navigate("/assistant")}>
          {t("top.askAI")}
        </Button>
      </PageHead>

      <div className="mb-5"><PeriodPicker value={period} onChange={setPeriod} /></div>

      {/* KPI row */}
      <div className="mb-5 grid gap-4" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(210px, 1fr))" }}>
        {isLoading || !data ? (
          Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-[128px] rounded-lg" />)
        ) : (
          <>
            {(() => {
              const d = pctDelta(data.revenue, prevData?.revenue ?? 0);
              return (
                <KpiCard
                  label={t("dash.revenue")}
                  value={num(data.revenue)}
                  unit="TND"
                  delta={d}
                  spark={revenueSeries}
                  compared={compared}
                />
              );
            })()}
            {(() => {
              const d = pctDelta(data.sales_count, prevData?.sales_count ?? 0);
              return (
                <KpiCard label={t("dash.salesOrders")} value={num(data.sales_count)} delta={d} spark={series.map((x) => x.sales_count)} compared={compared} />
              );
            })()}
            {(() => {
              const d = pctDelta(data.purchases_count, prevData?.purchases_count ?? 0);
              return (
                <KpiCard label={t("dash.purchaseOrders")} value={num(data.purchases_count)} delta={d} spark={series.map((x) => x.purchases_count)} compared={compared} />
              );
            })()}
            {(() => {
              const d = pctDelta(data.purchases_amount, prevData?.purchases_amount ?? 0);
              return (
                <KpiCard label={t("dash.purchases")} value={num(data.purchases_amount)} unit="TND" delta={d} spark={series.map((x) => x.purchases_amount)} compared={compared} />
              );
            })()}
          </>
        )}
      </div>

      {data?.revenue_breakdown && (
        <p className="mb-4" style={{ marginTop: -8, fontSize: 12, color: "var(--text-muted)" }}>
          {t("dash.revenueBreakdown")
            .replace("{sales}", data.revenue_breakdown.sales.toLocaleString(localeOf(lang), { minimumFractionDigits: 3 }))
            .replace("{pos}", data.revenue_breakdown.pos.toLocaleString(localeOf(lang), { minimumFractionDigits: 3 }))
            .replace("{returns}", data.revenue_breakdown.returns.toLocaleString(localeOf(lang), { minimumFractionDigits: 3 }))}
        </p>
      )}

      {canManage && <TreasuryCards period={period} />}

      {/* Revenue trend + AI insight */}
      <div className="mb-5 grid gap-4" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(300px, 1fr))" }}>
        <div className="erp-card" style={{ padding: 22 }}>
          <div className="mb-4 flex items-start justify-between">
            <div>
              <span className="eyebrow">{t(data?.series_by === "month" ? "dash.perMonth" : "dash.perDayTitle")}</span>
              <p style={{ margin: "6px 0 0", fontSize: 12, color: "var(--text-muted)" }}>{periodLabel(period, lang, t)}</p>
              <div className="tnum" style={{ font: "600 26px/1 var(--font-sans)", letterSpacing: "-0.03em", color: "var(--text-strong)", marginTop: 8 }}>
                {num(data?.revenue ?? 0)}{" "}
                <span style={{ font: "500 14px/1 var(--font-sans)", color: "var(--text-muted)" }}>TND</span>
              </div>
            </div>
          </div>
          {revenueSeries.length >= 2 && revenueSeries.some((v) => v !== 0) ? (
            <Sparkline data={revenueSeries} up fill w={640} h={150} className="w-full" />
          ) : (
            <div style={{ height: 150 }} className="grid place-items-center text-sm" >
              <span style={{ color: "var(--text-faint)" }}>{t("dash.notEnough")}</span>
            </div>
          )}
        </div>

        {!dismissed && <div
          className="erp-card relative overflow-hidden"
          style={{ padding: 0, background: "linear-gradient(160deg, color-mix(in oklab, var(--emerald-500) 12%, var(--surface-card)), var(--surface-card))" }}
        >
          <div className="flex h-full flex-col gap-3.5" style={{ padding: 22 }}>
            <div className="flex items-center gap-2.5">
              <div className="grid place-items-center rounded-[10px]" style={{ width: 34, height: 34, background: "var(--emerald-glow)", color: "var(--emerald-400)" }}>
                <Sparkles size={18} />
              </div>
              <span style={{ font: "600 15px/1 var(--font-sans)", color: "var(--text-strong)" }}>{t("dash.aiInsight")}</span>
            </div>
            <p style={{ margin: 0, font: "400 14px/1.55 var(--font-sans)", color: "var(--text-body)" }}>{insight}</p>
            <div className="mt-auto flex gap-2">
              {canManage && (
                <Button variant="primary" size="sm" icon={<Check size={14} />} onClick={() => navigate("/purchases")}>
                  {t("dash.draftPO")}
                </Button>
              )}
              <Button variant="ghost" size="sm" onClick={() => setDismissed(true)}>{t("dash.dismiss")}</Button>
            </div>
          </div>
        </div>}
      </div>

      {/* Top products + Low stock */}
      <div className="grid gap-4" style={{ gridTemplateColumns: "1fr 1fr" }}>
        <SectionCard
          title={t("dash.topProducts")}
          action={
            <Button variant="ghost" size="sm" iconRight={<span aria-hidden>→</span>} onClick={() => navigate("/products")}>
              {t("dash.viewAll")}
            </Button>
          }
        >
          {(data?.top_products ?? []).length === 0 ? (
            <EmptyRow text={t("dash.noSales")} />
          ) : (
            data!.top_products.map((p) => (
              <div key={p.product__id} className="flex items-center justify-between" style={{ padding: "12px 0", borderBottom: "1px solid var(--border-subtle)" }}>
                <div className="flex flex-col gap-1">
                  <span style={{ font: "500 14px/1 var(--font-sans)", color: "var(--text-strong)" }}>{p.product__name}</span>
                  <span style={{ font: "400 12px/1 var(--font-mono)", color: "var(--text-faint)" }}>
                    {p.product__sku} · {Number(p.quantity_sold)} {t("dash.sold")}
                  </span>
                </div>
                <span style={{ font: "500 14px/1 var(--font-mono)", color: "var(--emerald-400)" }}>
                  {num(Number(p.revenue))}
                </span>
              </div>
            ))
          )}
        </SectionCard>

        <SectionCard
          title={t("dash.lowStock")}
          action={<Badge tone="rose">{data?.low_stock.length ?? 0} {t("dash.items")}</Badge>}
        >
          {(data?.low_stock ?? []).length === 0 ? (
            <EmptyRow text={t("dash.allAbove")} />
          ) : (
            data!.low_stock.map((p) => {
              const qty = Number(p.quantity_in_stock);
              const min = Number(p.min_stock_level) || 1;
              const pct = Math.min(100, (qty / min) * 100);
              return (
                <div key={p.id} style={{ padding: "12px 0", borderBottom: "1px solid var(--border-subtle)" }}>
                  <div className="mb-2 flex justify-between">
                    <span style={{ font: "500 14px/1 var(--font-sans)", color: "var(--text-strong)" }}>{p.name}</span>
                    <span style={{ font: "500 13px/1 var(--font-mono)", color: "var(--rose-400)" }}>{qty} / {Number(p.min_stock_level)}</span>
                  </div>
                  <div style={{ height: 5, borderRadius: 999, background: "var(--surface-hover)", overflow: "hidden" }}>
                    <div style={{ width: `${pct}%`, height: "100%", borderRadius: 999, background: "var(--rose-400)" }} />
                  </div>
                </div>
              );
            })
          )}
        </SectionCard>
      </div>
    </div>
  );
}

function SectionCard({ title, action, children }: { title: string; action?: React.ReactNode; children: React.ReactNode }) {
  return (
    <div className="erp-card flex flex-col">
      <div className="flex items-center justify-between" style={{ padding: "18px 22px", borderBottom: "1px solid var(--border-subtle)" }}>
        <h3 style={{ margin: 0, font: "600 16px/1 var(--font-sans)", letterSpacing: "-0.01em", color: "var(--text-strong)" }}>{title}</h3>
        {action}
      </div>
      <div style={{ padding: "8px 22px 14px" }}>{children}</div>
    </div>
  );
}

function EmptyRow({ text }: { text: string }) {
  return (
    <p style={{ padding: "22px 0", textAlign: "center", font: "400 13px/1.4 var(--font-sans)", color: "var(--text-faint)" }}>
      {text}
    </p>
  );
}
