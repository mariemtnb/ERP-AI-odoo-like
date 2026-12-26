import { PRINT_LANGS } from "@/lib/printLang";
import { amount } from "@/lib/tnLabels";
import { useCallback, useEffect, useState } from "react";
import { useParams } from "react-router-dom";
import { LANGS, useI18n } from "@/lib/i18n";
import { SignaturePad } from "./SignaturePad";

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? "http://localhost:8000/api/v1";

interface PortalSale {
  number: string;
  status: string;
  sale_date: string | null;
  total_amount: string;
  is_invoice: boolean;
  invoice_number: string | null;
  invoice_date: string | null;
  customer: { name: string | null; email: string | null; address: string | null };
  company: { name: string };
  paid_online: boolean;
  can_pay: boolean;
  quote: {
    state: "sent" | "accepted" | "refused" | "expired" | null;
    valid_until: string | null;
    hash: string;
    response: { decision: string; name: string; role: string; reason: string; at: string } | null;
  };
  lines: { product_name: string | null; quantity: string; unit_price: string; discount_pct?: string; subtotal: string }[];
}

/** Public, no-login view of a shared sale; a quote can be signed or refused here. */
export default function PortalSalePage() {
  const { token } = useParams<{ token: string }>();
  const { t, lang, setLang } = useI18n();
  const [sale, setSale] = useState<PortalSale | null>(null);
  const [state, setState] = useState<"loading" | "ok" | "error">("loading");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const url = `${API_BASE}/portal/sales/${token}`;

  const load = useCallback(
    () =>
      fetch(url)
        .then((r) => (r.ok ? r.json() : Promise.reject(r)))
        .then((d) => { setSale(d); setState("ok"); })
        .catch(() => setState("error")),
    [url]
  );
  useEffect(() => { void load(); }, [load]);

  async function send(path: "accept" | "refuse" | "pay", body?: Record<string, unknown>) {
    setBusy(true);
    setError("");
    try {
      const r = await fetch(`${url}/${path}`, {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify(body ?? {}),
      });
      const d = await r.json();
      if (r.ok && path === "pay" && d.checkout_url) { window.location.href = d.checkout_url; return; }
      if (r.ok && path !== "pay") setSale(d);
      else {
        setError(t(path === "pay" ? "ps.payFailed" : r.status === 429 ? "ps.tooMany" : r.status === 409 ? "ps.changed" : "ps.failed"));
        if (r.status === 409) await load(); // show it as it is now
      }
    } catch {
      setError(t(path === "pay" ? "ps.payFailed" : "ps.failed"));
    }
    setBusy(false);
  }

  const q = sale?.quote;
  const isQuote = !!sale && !sale.is_invoice && (sale.status === "draft" || !!q?.response);
  const end = { ...styles.td, textAlign: "end" as const };

  return (
    <div style={styles.page}>
      <div style={styles.card}>
        <div style={styles.langs}>
          {LANGS.map((l) => (
            <button key={l.code} style={{ ...styles.link, fontWeight: l.code === lang ? 700 : 400 }} aria-pressed={l.code === lang} onClick={() => setLang(l.code)}>{l.native}</button>
          ))}
        </div>
        {state === "loading" && <p style={styles.muted}>{t("common.loading")}</p>}
        {state === "error" && (
          <div style={{ textAlign: "center", padding: "40px 0" }}>
            <h1 style={styles.h1}>{t("ps.notFound")}</h1>
            <p style={styles.muted}>{t("ps.notFoundHint")}</p>
          </div>
        )}
        {state === "ok" && sale && q && (
          <>
            <div style={styles.head}>
              <div>
                <div style={styles.brand}>{sale.company.name}</div>
                <div style={styles.docType}>{t(sale.is_invoice ? "ps.invoice" : isQuote ? "ps.quote" : "ps.order")}</div>
              </div>
              <div style={{ textAlign: "end" }}>
                <div style={styles.number}>{sale.is_invoice ? sale.invoice_number : sale.number}</div>
                <div style={styles.muted}>{sale.is_invoice ? sale.invoice_date : sale.sale_date}</div>
                {q.state === "sent" && q.valid_until && <div style={styles.muted}>{t("ps.validUntil")} {q.valid_until}</div>}
              </div>
            </div>

            {sale.status === "cancelled" && <p style={styles.warn}>{t("ps.cancelled")}</p>}
            {q.state === "expired" && <p style={styles.warn}>{t("ps.expired")}</p>}

            <div style={{ marginBottom: 20 }}>
              <div style={styles.label}>{t("ps.for")}</div>
              <div style={{ fontWeight: 600 }}>{sale.customer.name}</div>
              {sale.customer.address && <div style={styles.muted}>{sale.customer.address}</div>}
              {sale.customer.email && <div style={styles.muted}>{sale.customer.email}</div>}
            </div>

            <div style={{ overflowX: "auto" }}>
              <table style={styles.table}>
                <thead>
                  <tr>
                    <th style={styles.th}>{t("ps.item")}</th>
                    {["ps.qty", "ps.unit", "ps.discount", "ps.subtotal"].map((k) => <th key={k} style={{ ...styles.th, textAlign: "end" }}>{t(k)}</th>)}
                  </tr>
                </thead>
                <tbody>
                  {sale.lines.map((l, i) => (
                    <tr key={i}>
                      <td style={styles.td}>{l.product_name}</td>
                      <td style={end}>{Number(l.quantity)}</td>
                      <td style={end}>{amount(l.unit_price)}</td>
                      <td style={end}>{Number(l.discount_pct ?? 0) > 0 ? `${Number(l.discount_pct)}%` : "—"}</td>
                      <td style={end}>{amount(l.subtotal)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div style={styles.totalRow}>
              <span style={styles.label}>{t("ps.total")}</span>
              <span style={styles.total}>{amount(sale.total_amount)} TND</span>
            </div>

            {q.response && (
              <div style={q.response.decision === "accepted" ? styles.good : styles.warn} role="status">
                <strong>{t(q.response.decision === "accepted" ? "ps.accepted" : "ps.refused")}</strong>
                <div>{[q.response.name, q.response.role].filter(Boolean).join(" — ")}</div>
                <div>{new Date(q.response.at).toLocaleString(lang === "ar" ? "ar-TN" : lang)}</div>
                {q.response.reason && <div>{q.response.reason}</div>}
              </div>
            )}
            {error && <p role="alert" style={styles.warn}>{error}</p>}
            {q.state === "sent" && sale.lines.length > 0 && (
              <Answer key={q.hash} busy={busy} onAccept={(b) => send("accept", { ...b, hash: q.hash })} onRefuse={(b) => send("refuse", { ...b, hash: q.hash })} />
            )}

            {sale.paid_online ? <div style={styles.good}>✓ {t("ps.paid")}</div> : sale.can_pay && (
              <button style={styles.primary} disabled={busy} onClick={() => send("pay")}>{t("ps.pay")}</button>
            )}
            {isQuote && (q.state === "accepted"
              ? <p style={{ textAlign: "center", marginTop: 18 }}><a href={`${url}/pdf`} style={styles.link}>{t("ps.signedPdf")}</a></p>
              : <p style={{ textAlign: "center", marginTop: 18 }}>
                  {t("ps.pdf")} : {PRINT_LANGS.map((l) => <a key={l} href={`${url}/pdf?print_lang=${l}`} style={{ ...styles.link, margin: "0 8px" }}>{t(`pl.${l}`)}</a>)}
                </p>)}
          </>
        )}
      </div>
    </div>
  );
}

function Answer({ busy, onAccept, onRefuse }: { busy: boolean; onAccept: (b: Record<string, unknown>) => void; onRefuse: (b: Record<string, unknown>) => void }) {
  const { t } = useI18n();
  const [mode, setMode] = useState<"" | "accept" | "refuse">("");
  const [name, setName] = useState("");
  const [role, setRole] = useState("");
  const [reason, setReason] = useState("");
  const [consent, setConsent] = useState(false);
  const [signature, setSignature] = useState<string | null>(null);

  if (!mode) {
    return (
      <div style={{ display: "flex", gap: 12, marginTop: 20, flexWrap: "wrap" }}>
        <button style={{ ...styles.primary, marginTop: 0, flex: "2 1 220px" }} onClick={() => setMode("accept")}>{t("ps.acceptSign")}</button>
        <button style={{ ...styles.secondary, flex: "1 1 120px" }} onClick={() => setMode("refuse")}>{t("ps.refuse")}</button>
      </div>
    );
  }
  if (mode === "refuse") {
    return (
      <form style={styles.box} onSubmit={(e) => { e.preventDefault(); onRefuse({ reason }); }}>
        <label style={styles.field}>{t("ps.reason")}
          <textarea style={{ ...styles.input, minHeight: 80 }} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} />
        </label>
        <Buttons busy={busy} label={t("ps.confirmRefuse")} onBack={() => setMode("")} />
      </form>
    );
  }
  return (
    <form style={styles.box} onSubmit={(e) => { e.preventDefault(); onAccept({ name, role, consent, signature }); }}>
      <label style={styles.field}>{t("ps.name")}
        <input style={styles.input} required minLength={2} maxLength={150} autoComplete="name" value={name} onChange={(e) => setName(e.target.value)} />
      </label>
      <label style={styles.field}>{t("ps.role")}
        <input style={styles.input} maxLength={100} value={role} onChange={(e) => setRole(e.target.value)} />
      </label>
      <div style={styles.field}>{t("ps.sign")}<SignaturePad onChange={setSignature} clearLabel={t("ps.clear")} label={t("ps.sign")} /></div>
      <label style={{ display: "flex", gap: 8, alignItems: "flex-start", fontSize: 14 }}>
        <input type="checkbox" required checked={consent} onChange={(e) => setConsent(e.target.checked)} style={{ marginTop: 3 }} />{t("ps.consent")}
      </label>
      <p style={{ ...styles.muted, margin: 0 }}>{t("ps.trace")}</p>
      <Buttons busy={busy} label={t("ps.confirmSign")} onBack={() => setMode("")} />
    </form>
  );
}

function Buttons({ busy, label, onBack }: { busy: boolean; label: string; onBack: () => void }) {
  const { t } = useI18n();
  return (
    <div style={{ display: "flex", gap: 12, flexWrap: "wrap" }}>
      <button type="submit" style={{ ...styles.primary, marginTop: 0, flex: "2 1 200px" }} disabled={busy}>{busy ? t("common.loading") : label}</button>
      <button type="button" style={{ ...styles.secondary, flex: "1 1 100px" }} disabled={busy} onClick={onBack}>{t("common.cancel")}</button>
    </div>
  );
}

const green = "#0e7c5a";
const styles: Record<string, React.CSSProperties> = {
  page: { colorScheme: "light", minHeight: "100dvh", background: "#f5f8f6", display: "grid", gridTemplateColumns: "minmax(0, 640px)", justifyContent: "center", alignContent: "start", padding: "40px 16px", fontFamily: "system-ui, Arial, sans-serif", color: "#13211c" },
  card: { background: "#fff", border: "1px solid #e2e9e5", borderRadius: 16, padding: "24px clamp(16px, 5vw, 32px) 32px", boxShadow: "0 10px 40px -24px rgba(0,0,0,.3)" },
  langs: { display: "flex", justifyContent: "flex-end", gap: 12, marginBottom: 16 },
  link: { background: "none", border: "none", padding: 0, color: green, fontSize: 13, cursor: "pointer" },
  head: { display: "flex", justifyContent: "space-between", alignItems: "flex-start", gap: 16, borderBottom: `2px solid ${green}`, paddingBottom: 16, marginBottom: 20 },
  brand: { fontSize: 20, fontWeight: 700, color: green },
  docType: { fontSize: 14, color: "#58665f", marginTop: 2 },
  number: { fontSize: 18, fontWeight: 700 },
  label: { fontSize: 13, color: "#58665f", marginBottom: 4 },
  table: { width: "100%", borderCollapse: "collapse", fontSize: 14 },
  th: { textAlign: "start", padding: "8px 6px", borderBottom: "1px solid #e2e9e5", fontSize: 13, fontWeight: 600, color: "#58665f" },
  td: { padding: "8px 6px", borderBottom: "1px solid #eff5f1" },
  totalRow: { display: "flex", justifyContent: "space-between", alignItems: "baseline", marginTop: 18, paddingTop: 12, borderTop: `2px solid ${green}` },
  total: { fontSize: 22, fontWeight: 700, color: green },
  muted: { color: "#58665f", fontSize: 13 },
  h1: { fontSize: 22, margin: "0 0 8px" },
  box: { marginTop: 20, border: "1px solid #e2e9e5", borderRadius: 12, padding: 16, display: "grid", gap: 14 },
  field: { display: "grid", gap: 6, fontSize: 14, fontWeight: 600 },
  input: { border: "1px solid #b9c7c0", borderRadius: 8, padding: "10px 12px", fontSize: 16, fontFamily: "inherit", color: "inherit", background: "#fff", width: "100%", boxSizing: "border-box" },
  primary: { marginTop: 20, width: "100%", background: green, color: "#fff", border: "none", borderRadius: 10, padding: "13px 16px", fontSize: 16, fontWeight: 600, cursor: "pointer" },
  secondary: { background: "#fff", color: "#13211c", border: "1px solid #b9c7c0", borderRadius: 10, padding: "13px 16px", fontSize: 16, cursor: "pointer" },
  good: { marginTop: 20, background: "#dcece4", color: "#0a5c43", borderRadius: 10, padding: "12px 16px", fontSize: 14 },
  warn: { margin: "20px 0 0", background: "#fdf1dc", color: "#7a4b00", borderRadius: 10, padding: "12px 16px", fontSize: 14 },
};
