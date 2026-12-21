import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PageHead } from "@/components/ui/page-head";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useAuth } from "@/features/auth/AuthContext";
import { useI18n } from "@/lib/i18n";
import * as authApi from "@/api/auth";

function firstError(e: any, fallback: string): string {
  const d = e?.response?.data;
  if (typeof d?.detail === "string") return d.detail;
  const firstKey = d && Object.keys(d).find((k) => Array.isArray(d[k]));
  if (firstKey) return d[firstKey][0];
  return fallback;
}

export default function ProfilePage() {
  const { user, setUser } = useAuth();
  const { t } = useI18n();

  return (
    <div style={{ maxWidth: 640 }}>
      <PageHead title={t("account.title")} sub={t("account.sub")} />
      <NameCard user={user} onSaved={setUser} />
      <EmailCard user={user} onSaved={setUser} />
      <PasswordCard />
      <TwoFactorCard />
    </div>
  );
}

function Card({ title, desc, children }: { title: string; desc?: string; children: React.ReactNode }) {
  return (
    <div style={{ background: "var(--surface)", border: "1px solid var(--border)", borderRadius: 14, padding: 20, marginBottom: 16 }}>
      <div style={{ fontWeight: 600, color: "var(--text-strong)", fontSize: 15 }}>{title}</div>
      {desc && <div style={{ fontSize: 13, color: "var(--text-muted)", marginTop: 2, marginBottom: 12 }}>{desc}</div>}
      <div style={{ marginTop: desc ? 0 : 12 }}>{children}</div>
    </div>
  );
}
function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return <label style={{ display: "block", marginBottom: 12 }}><span style={{ display: "block", fontSize: 12, color: "var(--text-muted)", marginBottom: 4 }}>{label}</span>{children}</label>;
}
function Msg({ ok, text }: { ok?: boolean; text: string }) {
  return <p style={{ fontSize: 13, marginTop: 8, color: ok ? "var(--emerald-400)" : "var(--rose-400)" }}>{text}</p>;
}

function NameCard({ user, onSaved }: { user: any; onSaved: (u: any) => void }) {
  const { t } = useI18n();
  const [first, setFirst] = useState(user?.first_name ?? "");
  const [last, setLast] = useState(user?.last_name ?? "");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const save = useMutation({
    mutationFn: () => authApi.updateProfile({ first_name: first, last_name: last }),
    onSuccess: (u) => { onSaved(u); setMsg({ ok: true, text: t("account.nameUpdated") }); },
    onError: (e) => setMsg({ ok: false, text: firstError(e, t("account.nameError")) }),
  });
  return (
    <Card title={t("account.name")}>
      <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 12 }}>
        <Field label={t("field.firstName")}><Input value={first} onChange={(e) => setFirst(e.target.value)} /></Field>
        <Field label={t("field.lastName")}><Input value={last} onChange={(e) => setLast(e.target.value)} /></Field>
      </div>
      <Button loading={save.isPending} disabled={!first.trim()} onClick={() => save.mutate()}>{t("account.saveName")}</Button>
      {msg && <Msg ok={msg.ok} text={msg.text} />}
    </Card>
  );
}

function EmailCard({ user, onSaved }: { user: any; onSaved: (u: any) => void }) {
  const { t } = useI18n();
  const [email, setEmail] = useState(user?.email ?? "");
  const [password, setPassword] = useState("");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const save = useMutation({
    mutationFn: () => authApi.updateProfile({ email, current_password: password }),
    onSuccess: (u) => { onSaved(u); setPassword(""); setMsg({ ok: true, text: t("account.emailUpdated") }); },
    onError: (e) => setMsg({ ok: false, text: firstError(e, t("account.emailError")) }),
  });
  const changed = email.trim() && email !== user?.email;
  return (
    <Card title={t("account.email")} desc={t("account.emailDesc")}>
      <Field label={t("field.email")}><Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} /></Field>
      {changed && <Field label={t("account.currentPassword")}><Input type="password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>}
      <Button loading={save.isPending} disabled={!changed || !password} onClick={() => save.mutate()}>{t("account.updateEmail")}</Button>
      {msg && <Msg ok={msg.ok} text={msg.text} />}
    </Card>
  );
}

function PasswordCard() {
  const { t } = useI18n();
  const [current, setCurrent] = useState("");
  const [next, setNext] = useState("");
  const [confirm, setConfirm] = useState("");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const save = useMutation({
    mutationFn: () => authApi.changePassword(current, next),
    onSuccess: () => { setCurrent(""); setNext(""); setConfirm(""); setMsg({ ok: true, text: t("account.passwordChanged") }); },
    onError: (e) => setMsg({ ok: false, text: firstError(e, t("account.passwordError")) }),
  });
  const mismatch = next !== "" && confirm !== "" && next !== confirm;
  const ok = current && next.length >= 8 && next === confirm;
  return (
    <Card title={t("account.password")} desc={t("account.passwordDesc")}>
      <Field label={t("account.currentPassword")}><Input type="password" value={current} onChange={(e) => setCurrent(e.target.value)} /></Field>
      <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 12 }}>
        <Field label={t("auth.newPassword")}><Input type="password" value={next} onChange={(e) => setNext(e.target.value)} /></Field>
        <Field label={t("auth.confirmPassword")}><Input type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} /></Field>
      </div>
      {mismatch && <Msg text={t("auth.mismatch")} />}
      <Button loading={save.isPending} disabled={!ok} onClick={() => save.mutate()}>{t("account.changePassword")}</Button>
      {msg && <Msg ok={msg.ok} text={msg.text} />}
    </Card>
  );
}

function TwoFactorCard() {
  const { t } = useI18n();
  const qc = useQueryClient();
  const status = useQuery({ queryKey: ["two-factor"], queryFn: authApi.twoFactorStatus });
  const [password, setPassword] = useState("");
  const [setup, setSetup] = useState<{ secret: string; qr_svg: string } | null>(null);
  const [code, setCode] = useState("");
  const [codes, setCodes] = useState<string[] | null>(null);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const done = () => { setPassword(""); setCode(""); qc.invalidateQueries({ queryKey: ["two-factor"] }); };
  const fail = (e: unknown) => setMsg({ ok: false, text: firstError(e, t("account.2faError")) });
  const start = useMutation({ mutationFn: () => authApi.twoFactorSetup(password), onSuccess: (r) => { setSetup(r); setMsg(null); done(); }, onError: fail });
  const confirm = useMutation({ mutationFn: () => authApi.twoFactorConfirm(code), onSuccess: (r) => { setSetup(null); setCodes(r.recovery_codes); setMsg({ ok: true, text: t("account.2faOn") }); done(); }, onError: fail });
  const newCodes = useMutation({ mutationFn: () => authApi.twoFactorRecoveryCodes(password), onSuccess: (r) => { setCodes(r.recovery_codes); setMsg(null); done(); }, onError: fail });
  const disable = useMutation({ mutationFn: () => authApi.twoFactorDisable(password), onSuccess: () => { setCodes(null); setMsg({ ok: true, text: t("account.2faOff") }); done(); }, onError: fail });
  const enabled = status.data?.enabled;

  return (
    <Card title={t("account.2fa")} desc={enabled ? t("account.2faEnabledDesc").replace("{n}", String(status.data?.recovery_codes_left ?? 0)) : t("account.2faDesc")}>
      {codes && (
        <div style={{ marginBottom: 12 }}>
          <Msg ok text={t("account.2faCodesNote")} />
          <pre style={{ fontFamily: "var(--font-mono)", fontSize: 13, background: "var(--surface-2)", padding: 12, borderRadius: 8, columns: 2 }}>{codes.join("\n")}</pre>
        </div>
      )}
      {setup ? (
        <>
          <p style={{ fontSize: 13, color: "var(--text-muted)", marginBottom: 8 }}>{t("account.2faScan")}</p>
          <div style={{ background: "#fff", padding: 8, borderRadius: 8, width: 216 }} dangerouslySetInnerHTML={{ __html: setup.qr_svg }} />
          <p style={{ fontSize: 12, color: "var(--text-muted)", margin: "8px 0" }}>{t("account.2faManual")} <code style={{ fontFamily: "var(--font-mono)" }}>{setup.secret}</code></p>
          <Field label={t("auth.appCode")}><Input inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value)} /></Field>
          <Button loading={confirm.isPending} disabled={code.length < 6} onClick={() => confirm.mutate()}>{t("account.2faConfirm")}</Button>
        </>
      ) : (
        <>
          <Field label={t("account.currentPassword")}><Input type="password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
          {enabled ? (
            <div style={{ display: "flex", gap: 8 }}>
              <Button variant="outline" loading={newCodes.isPending} disabled={!password} onClick={() => newCodes.mutate()}>{t("account.2faNewCodes")}</Button>
              <Button variant="danger" loading={disable.isPending} disabled={!password} onClick={() => disable.mutate()}>{t("account.2faDisable")}</Button>
            </div>
          ) : (
            <Button loading={start.isPending} disabled={!password} onClick={() => start.mutate()}>{t("account.2faEnable")}</Button>
          )}
        </>
      )}
      {msg && <Msg ok={msg.ok} text={msg.text} />}
    </Card>
  );
}
