import { amount } from "@/lib/tnLabels";
import { useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PageHead } from "@/components/ui/page-head";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { listProducts, lookupProduct } from "@/api/catalog";
import {
  checkout as apiCheckout,
  closeSession as apiClose,
  getCurrentSession,
  openSession as apiOpen,
  type PosMode,
  type PosSession,
} from "@/api/pos";
import { printTicket, type PosTicket } from "@/api/posRegister";
import { getCompanyProfile } from "@/api/tunisia";
import { Segmented } from "@/components/ui/segmented";
import { useI18n } from "@/lib/i18n";
import { fixLayout, useScanner } from "@/lib/scanner";
import type { Product } from "@/types";

type BasketLine = { product: Product; quantity: number };
type Method = "cash" | "card" | "cheque";

const money = amount;

export default function PosPage() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const sessionQ = useQuery({ queryKey: ["pos-session"], queryFn: getCurrentSession });
  const session = sessionQ.data ?? null;

  if (sessionQ.isLoading) {
    return (
      <div>
        <PageHead title={t("nav.pos")} sub={t("pos.loading")} />
      </div>
    );
  }

  return session && session.status === "open" ? (
    <Register session={session} onChanged={() => qc.invalidateQueries({ queryKey: ["pos-session"] })} />
  ) : (
    <OpenTill onOpened={() => qc.invalidateQueries({ queryKey: ["pos-session"] })} />
  );
}

/* ---------- opening the till ---------- */
function OpenTill({ onOpened }: { onOpened: () => void }) {
  const { t } = useI18n();
  const [float, setFloat] = useState("0");
  const [error, setError] = useState<string | null>(null);
  const open = useMutation({
    mutationFn: () => apiOpen(Number(float) || 0),
    onSuccess: onOpened,
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pos.couldNotOpen")),
  });

  return (
    <div>
      <PageHead title={t("nav.pos")} sub={t("pos.openSub")} />
      <div
        style={{
          maxWidth: 380,
          background: "var(--surface)",
          border: "1px solid var(--border)",
          borderRadius: 14,
          padding: 24,
        }}
      >
        <label style={{ font: "500 13px var(--font-sans)", color: "var(--text-muted)" }}>
          {t("pos.openingFloat")}
        </label>
        <Input
          type="number"
          min={0}
          step="0.001"
          value={float}
          onChange={(e) => setFloat(e.target.value)}
          style={{ marginTop: 8 }}
        />
        {error && <p style={{ color: "var(--rose-400)", fontSize: 13, marginTop: 10 }}>{error}</p>}
        <Button style={{ marginTop: 16, width: "100%" }} loading={open.isPending} onClick={() => open.mutate()}>
          {t("pos.openTill")}
        </Button>
      </div>
    </div>
  );
}

/* ---------- the register ---------- */
function Register({ session, onChanged }: { session: PosSession; onChanged: () => void }) {
  const { t } = useI18n();
  const [search, setSearch] = useState("");
  const [basket, setBasket] = useState<BasketLine[]>([]);
  const [method, setMethod] = useState<Method>("cash");
  const [mode, setMode] = useState<PosMode>("sale");
  const [ticket, setTicket] = useState<PosTicket | null>(null);
  const [tendered, setTendered] = useState("");
  const [payerName, setPayerName] = useState("");
  const [payerId, setPayerId] = useState("");
  const profile = useQuery({ queryKey: ["company-profile"], queryFn: getCompanyProfile, staleTime: 300_000 });
  const cashLimit = Number(profile.data?.cash_limit ?? 5000);
  const [flash, setFlash] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [closing, setClosing] = useState(false);

  const productsQ = useQuery({
    queryKey: ["pos-products", search],
    queryFn: () => listProducts({ search, page_size: 20, is_active: true }),
  });

  const total = useMemo(
    () => basket.reduce((s, l) => s + Number(l.product.sale_price) * l.quantity, 0),
    [basket]
  );
  const change = Math.max(0, (Number(tendered) || 0) - total);

  const add = (p: Product) =>
    setBasket((b) => {
      const found = b.find((l) => l.product.id === p.id);
      return found
        ? b.map((l) => (l.product.id === p.id ? { ...l, quantity: l.quantity + 1 } : l))
        : [...b, { product: p, quantity: 1 }];
    });
  // A scanned code (or Enter in the search box) adds the product straight to the basket.
  const [scanned, setScanned] = useState<{ ok: boolean; text: string } | null>(null);
  const scan = async (raw: string) => {
    const code = raw.trim();
    if (closing || !code) return;
    try {
      const p = await lookupProduct(code);
      if (p) {
        add(p);
        setSearch("");
      }
      setScanned(p ? { ok: true, text: `+1 ${p.name}` } : { ok: false, text: `${t("bc.unknown")} ${code}` });
    } catch {
      setScanned({ ok: false, text: t("bc.failed") });
    }
  };
  useScanner(scan);
  const setQty = (id: number, q: number) =>
    setBasket((b) => b.flatMap((l) => (l.product.id === id ? (q > 0 ? [{ ...l, quantity: q }] : []) : [l])));

  const charge = useMutation({
    mutationFn: () =>
      apiCheckout({
        mode,
        lines: basket.map((l) => ({
          product: l.product.id,
          quantity: l.quantity,
          unit_price: Number(l.product.sale_price),
        })),
        payments: [{ method, amount: method === "cash" ? Number(tendered) || total : total }],
        ...(needsPayer ? { payer_name: payerName, payer_identity: payerId } : {}),
      }),
    onSuccess: (order) => {
      setFlash(order.number ? `${order.number} ${t("pos.chargedChange")} ${money(Number(order.change_due))} TND` : `${t("pos.issued")} ${order.ticket.number}`);
      setTicket(order.ticket);
      setMode("sale");
      setBasket([]);
      setTendered("");
      setPayerName("");
      setPayerId("");
      setError(null);
      onChanged();
    },
    onError: (e: any) => setError(e?.response?.data?.detail ?? t("pos.checkoutFailed")),
  });

  const print = useMutation({
    mutationFn: printTicket,
    onSuccess: () => setTicket(null), // the original prints once
    onError: (e: any) => setError(e?.message ?? t("reg.error")),
  });

  // Cash kept from the legal limit needs the payer identified (CIN, passport).
  const needsPayer = mode === "sale" && method === "cash" && total + 0.0005 >= cashLimit;
  const canCharge =
    basket.length > 0 && (mode === "proforma" || method !== "cash" || (Number(tendered) || 0) + 0.001 >= total) && (!needsPayer || payerId.trim() !== "") && !charge.isPending;

  return (
    <div>
      <PageHead title={t("nav.pos")} sub={`${t("pos.tillOpen")} · ${session.orders_count} ${t("pos.sales")} · ${t("pos.float")} ${session.opening_float} TND`}>
        <Button variant="outline" onClick={() => setClosing(true)}>
          {t("pos.closeTill")}
        </Button>
      </PageHead>

      {flash && (
        <div
          style={{
            background: "color-mix(in oklab, var(--emerald-500) 12%, transparent)",
            border: "1px solid var(--emerald-500)",
            color: "var(--text-strong)",
            borderRadius: 10,
            padding: "10px 14px",
            marginBottom: 14,
            fontSize: 14,
            display: "flex",
            alignItems: "center",
            justifyContent: "space-between",
            gap: 12,
          }}
        >
          <span>{flash}</span>
          {ticket && (
            <Button size="sm" variant="outline" loading={print.isPending} onClick={() => print.mutate(ticket)}>
              {t("pos.printTicket")}
            </Button>
          )}
        </div>
      )}

      <div style={{ display: "grid", gridTemplateColumns: "1.3fr 1fr", gap: 18, alignItems: "start" }}>
        {/* catalog */}
        <div style={{ background: "var(--surface)", border: "1px solid var(--border)", borderRadius: 14, padding: 16 }}>
          <Input autoFocus data-scan placeholder={t("pos.searchProduct")} aria-label={t("pos.searchProduct")} value={search}
            onChange={(e) => { setSearch(e.target.value); setScanned(null); }}
            onFocus={(e) => e.target.select()}
            onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); scan(fixLayout(e.currentTarget.value)); e.currentTarget.select(); } }} />
          {scanned && <p role="status" className={`mt-2 text-sm ${scanned.ok ? "text-positive" : "text-danger"}`}>{scanned.text}</p>}
          <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 8, marginTop: 14 }}>
            {(productsQ.data?.results ?? []).map((p) => (
              <button
                key={p.id}
                data-help="pos.tile"
                onClick={() => add(p)}
                style={{
                  textAlign: "left",
                  background: "var(--surface-hover)",
                  border: "1px solid var(--border)",
                  borderRadius: 10,
                  padding: "10px 12px",
                  cursor: "pointer",
                }}
              >
                <div style={{ font: "600 14px var(--font-sans)", color: "var(--text-strong)" }}>{p.name}</div>
                <div style={{ fontSize: 12, color: "var(--text-muted)" }}>
                  {p.sku} · {money(Number(p.sale_price))} TND · {t("pos.stock")} {Number(p.quantity_in_stock)}
                </div>
              </button>
            ))}
            {productsQ.data?.results.length === 0 && (
              <p style={{ color: "var(--text-muted)", fontSize: 13 }}>{t("pos.noProductMatch")} “{search}”.</p>
            )}
          </div>
        </div>

        {/* basket */}
        <div style={{ background: "var(--surface)", border: "1px solid var(--border)", borderRadius: 14, padding: 16 }}>
          <h3 style={{ margin: "0 0 10px", font: "600 15px var(--font-sans)", color: "var(--text-strong)" }}>{t("pos.basket")}</h3>
          <Segmented<PosMode> id="pos-mode" value={mode} onChange={setMode}
            options={(["sale", "training", "proforma"] as PosMode[]).map((m) => ({ value: m, label: t(`pos.mode.${m}`) }))} />
          {mode !== "sale" && <p style={{ color: "var(--amber-400)", fontSize: 12, margin: "8px 0 0" }}>{t(`pos.modeHint.${mode}`)}</p>}
          {basket.length === 0 && <p style={{ color: "var(--text-muted)", fontSize: 13 }}>{t("pos.tapToAdd")}</p>}
          {basket.map((l) => (
            <div key={l.product.id} style={{ display: "flex", alignItems: "center", gap: 8, padding: "6px 0" }}>
              <div style={{ flex: 1 }}>
                <div style={{ font: "500 14px var(--font-sans)", color: "var(--text-strong)" }}>{l.product.name}</div>
                <div style={{ fontSize: 12, color: "var(--text-muted)" }}>{money(Number(l.product.sale_price))} TND / {t("pos.each")}</div>
              </div>
              <input
                type="number"
                min={0}
                value={l.quantity}
                onChange={(e) => setQty(l.product.id, Number(e.target.value))}
                style={{ width: 56, textAlign: "center", background: "var(--surface-hover)", border: "1px solid var(--border)", borderRadius: 8, padding: "6px" }}
              />
              <div style={{ width: 78, textAlign: "right", fontVariantNumeric: "tabular-nums", color: "var(--text-strong)" }}>
                {money(Number(l.product.sale_price) * l.quantity)}
              </div>
            </div>
          ))}

          <div style={{ borderTop: "1px solid var(--border)", margin: "12px 0", paddingTop: 12, display: "flex", justifyContent: "space-between", font: "700 18px var(--font-sans)", color: "var(--text-strong)" }}>
            <span>{t("common.total")}</span>
            <span style={{ fontVariantNumeric: "tabular-nums" }}>{money(total)} TND</span>
          </div>

          {mode !== "proforma" && <div style={{ display: "flex", gap: 6, marginBottom: 10 }}>
            {(["cash", "card", "cheque"] as Method[]).map((m) => (
              <button
                key={m}
                onClick={() => setMethod(m)}
                style={{
                  flex: 1,
                  textTransform: "capitalize",
                  padding: "7px 0",
                  borderRadius: 8,
                  cursor: "pointer",
                  border: "1px solid " + (method === m ? "var(--emerald-500)" : "var(--border)"),
                  background: method === m ? "color-mix(in oklab, var(--emerald-500) 14%, transparent)" : "var(--surface-hover)",
                  color: method === m ? "var(--text-strong)" : "var(--text-muted)",
                  fontSize: 13,
                }}
              >
                {t(`pos.${m}`)}
              </button>
            ))}
          </div>}

          {mode !== "proforma" && method === "cash" && (
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 10 }}>
              <span style={{ fontSize: 13, color: "var(--text-muted)" }}>{t("pos.cashTendered")}</span>
              <input
                type="number"
                min={0}
                step="0.001"
                value={tendered}
                placeholder={money(total)}
                onChange={(e) => setTendered(e.target.value)}
                style={{ width: 110, textAlign: "right", background: "var(--surface-hover)", border: "1px solid var(--border)", borderRadius: 8, padding: "7px 8px" }}
              />
            </div>
          )}
          {mode !== "proforma" && method === "cash" && Number(tendered) > 0 && (
            <div style={{ display: "flex", justifyContent: "space-between", fontSize: 14, color: "var(--text-strong)", marginBottom: 10 }}>
              <span>{t("pos.change")}</span>
              <span style={{ fontVariantNumeric: "tabular-nums" }}>{money(change)} TND</span>
            </div>
          )}

          {needsPayer && (
            <div style={{ display: "grid", gap: 6, marginBottom: 10 }}>
              <span style={{ fontSize: 12, color: "var(--amber-400)" }}>{t("cash.posHint")}</span>
              <input value={payerName} onChange={(e) => setPayerName(e.target.value)} placeholder={t("cash.payerName")} aria-label={t("cash.payerName")}
                style={{ background: "var(--surface-hover)", border: "1px solid var(--border)", borderRadius: 8, padding: "7px 8px" }} />
              <input value={payerId} onChange={(e) => setPayerId(e.target.value)} placeholder={t("cash.payerIdentity")} aria-label={t("cash.payerIdentity")}
                style={{ background: "var(--surface-hover)", border: "1px solid var(--border)", borderRadius: 8, padding: "7px 8px" }} />
            </div>
          )}
          {error && <p style={{ color: "var(--rose-400)", fontSize: 13, marginBottom: 8 }}>{error}</p>}
          <Button style={{ width: "100%" }} disabled={!canCharge} loading={charge.isPending} onClick={() => charge.mutate()}>
            {mode === "sale" ? t("pos.charge") : t("pos.issue")} {money(total)} TND
          </Button>
        </div>
      </div>

      {closing && <CloseDialog session={session} onDone={onChanged} onClose={() => setClosing(false)} />}
    </div>
  );
}

/* ---------- closing the till ---------- */
function CloseDialog({ session, onDone, onClose }: { session: PosSession; onDone: () => void; onClose: () => void }) {
  const { t } = useI18n();
  const [counted, setCounted] = useState("");
  const [result, setResult] = useState<PosSession | null>(null);
  const close = useMutation({
    mutationFn: () => apiClose(session.id, Number(counted) || 0),
    onSuccess: (s) => setResult(s),
  });

  return (
    <div
      role="dialog"
      style={{ position: "fixed", inset: 0, background: "rgba(0,0,0,.45)", display: "grid", placeItems: "center", zIndex: 50 }}
      onClick={onClose}
    >
      <div
        onClick={(e) => e.stopPropagation()}
        style={{ width: 360, background: "var(--surface)", border: "1px solid var(--border)", borderRadius: 14, padding: 22 }}
      >
        {result ? (
          <>
            <h3 style={{ margin: "0 0 12px", color: "var(--text-strong)" }}>{t("pos.tillClosed")}</h3>
            <Row label={t("pos.expected")} value={`${result.expected_cash} TND`} />
            <Row label={t("pos.counted")} value={`${result.closing_counted} TND`} />
            <Row
              label={t("pos.variance")}
              value={`${(result.variance ?? 0) >= 0 ? "+" : ""}${money(result.variance ?? 0)} TND`}
              strong
            />
            <Button style={{ marginTop: 16, width: "100%" }} onClick={() => { onDone(); onClose(); }}>
              {t("common.done")}
            </Button>
          </>
        ) : (
          <>
            <h3 style={{ margin: "0 0 6px", color: "var(--text-strong)" }}>{t("pos.closeTill")}</h3>
            <p style={{ fontSize: 13, color: "var(--text-muted)", marginTop: 0 }}>
              {t("pos.closeSub")}
            </p>
            <input
              type="number"
              min={0}
              step="0.001"
              value={counted}
              onChange={(e) => setCounted(e.target.value)}
              placeholder={t("pos.countedPlaceholder")}
              style={{ width: "100%", background: "var(--surface-hover)", border: "1px solid var(--border)", borderRadius: 8, padding: "9px 10px", marginBottom: 14 }}
            />
            <div style={{ display: "flex", gap: 8 }}>
              <Button variant="outline" style={{ flex: 1 }} onClick={onClose}>{t("common.cancel")}</Button>
              <Button style={{ flex: 1 }} loading={close.isPending} onClick={() => close.mutate()}>{t("pos.close")}</Button>
            </div>
          </>
        )}
      </div>
    </div>
  );
}

function Row({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div style={{ display: "flex", justifyContent: "space-between", padding: "6px 0", fontSize: 14, color: strong ? "var(--text-strong)" : "var(--text-muted)", fontWeight: strong ? 700 : 400 }}>
      <span>{label}</span>
      <span style={{ fontVariantNumeric: "tabular-nums" }}>{value}</span>
    </div>
  );
}
