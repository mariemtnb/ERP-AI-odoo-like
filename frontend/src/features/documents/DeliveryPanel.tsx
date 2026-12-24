import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { closeSaleRemainder } from "@/api/documents";
import * as sh from "@/api/shipping";
import { useAuth } from "@/features/auth/AuthContext";
import { ShipForm } from "@/features/shipping/ShipForm";
import { useI18n } from "@/lib/i18n";
import type { BusinessDoc } from "@/types";

const TONE: Record<string, string> = { pending: "manager", shipped: "amber", delivered: "green", cancelled: "red" };

/** Deliveries of a sale confirmed "in several parts": what left, what is planned, what is still owed. */
export function DeliveryPanel({ sale, onChange }: { sale: BusinessDoc; onChange: (doc?: BusinessDoc) => void }) {
  const { t } = useI18n();
  const { user } = useAuth();
  const manager = user!.role !== "employee";
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["deliveries", sale.id], queryFn: () => sh.saleDeliveries(sale.id) });
  const [plan, setPlan] = useState<Record<number, string> | null>(null);
  const [carrier, setCarrier] = useState("");
  const [address, setAddress] = useState("");
  const [shipping, setShipping] = useState<sh.Shipment | null>(null);
  const [closing, setClosing] = useState(false);
  const [error, setError] = useState("");

  const done = (doc?: BusinessDoc) => {
    setPlan(null); setShipping(null); setClosing(false); setError("");
    qc.invalidateQueries({ queryKey: ["deliveries", sale.id] });
    qc.invalidateQueries({ queryKey: ["shipments"] });
    onChange(doc);
  };
  const onError = (e: any) => setError(e?.response?.data?.detail ?? t("docs.actionFailed"));

  const create = useMutation({
    mutationFn: () => sh.createShipment({
      sale: sale.id, carrier, address,
      lines: Object.entries(plan ?? {}).map(([line, v]) => ({ line: Number(line), quantity: Number(v || 0) })).filter((l) => l.quantity > 0),
    }),
    onSuccess: () => done(), onError,
  });
  const move = useMutation({
    mutationFn: ({ id, to }: { id: number; to: "deliver" | "cancel" }) => (to === "deliver" ? sh.deliverShipment(id) : sh.cancelShipment(id)),
    onSuccess: () => done(), onError,
  });
  const close = useMutation({ mutationFn: () => closeSaleRemainder(sale.id), onSuccess: done, onError });
  const print = useMutation({ mutationFn: ({ s, doc }: { s: sh.Shipment; doc: "note" | "picking" }) => sh.printShipment(s, doc), onError });

  if (q.isError) return <p className="text-sm text-danger">{t("docs.actionFailed")}</p>;
  if (!q.data) return null;
  const { delivery_status: status, unplanned, shipments } = q.data;
  const free = sale.lines.filter((l) => (unplanned[l.id!] ?? 0) > 0);

  return (
    <section className="space-y-3 rounded-lg border border-[color:var(--border)] p-3">
      <div className="flex items-center justify-between gap-2">
        <h3 className="text-sm font-semibold">{t("dlv.title")}</h3>
        {status && <Badge tone={{ pending: "manager", partial: "amber", complete: "green" }[status]}>{t(`dlv.status.${status}`)}</Badge>}
      </div>

      <ul className="space-y-1 text-sm">
        {sale.lines.map((l) => (
          <li key={l.id} className="flex flex-wrap justify-between gap-2">
            <span>{l.product_name}</span>
            <span className="text-text-2">
              {t("dlv.delivered")} {Number(l.delivered_qty ?? 0)} / {Number(l.quantity)}
              {Number(l.closed_qty ?? 0) > 0 && <> · {t("dlv.closed")} {Number(l.closed_qty)}</>}
            </span>
          </li>
        ))}
      </ul>

      {shipments.map((s) => (
        <div key={s.id} className="space-y-2 border-t border-[color:var(--border)] pt-2 text-sm">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-mono text-xs">{s.number}</span>
            <Badge tone={TONE[s.status]}>{t(`status.${s.status}`)}</Badge>
            {s.ready && <Badge tone="amber">{t(s.lines.some((l) => Number(s.ready![l.id] ?? 0) < Number(l.quantity)) ? "wt.toPrepare" : "wt.prepared")}</Badge>}
            <span className="flex-1 text-text-2">{s.lines.map((l) => `${l.product_name} × ${Number(l.quantity)}`).join(", ")}</span>
          </div>
          {shipping?.id === s.id ? (
            <ShipForm shipment={s} onDone={() => done()} onClose={() => setShipping(null)} />
          ) : (
            <div className="flex flex-wrap justify-end gap-2">
              {s.status === "pending" && <Button size="sm" variant="ghost" onClick={() => print.mutate({ s, doc: "picking" })}>{t("dlv.picking")}</Button>}
              {s.status !== "cancelled" && <Button size="sm" variant="ghost" onClick={() => print.mutate({ s, doc: "note" })}>{t("dlv.note")}</Button>}
              {manager && (s.status === "pending" || s.status === "shipped") && (
                <Button size="sm" variant="outline" disabled={move.isPending} onClick={() => move.mutate({ id: s.id, to: "cancel" })}>{t("dlv.cancelShipment")}</Button>
              )}
              {manager && s.status === "pending" && <Button size="sm" onClick={() => { setError(""); setShipping(s); }}>{t("ship.ship")}</Button>}
              {manager && s.status === "shipped" && <Button size="sm" disabled={move.isPending} onClick={() => move.mutate({ id: s.id, to: "deliver" })}>{t("ship.markDelivered")}</Button>}
            </div>
          )}
        </div>
      ))}

      {plan ? (
        <div className="space-y-2 border-t border-[color:var(--border)] pt-3">
          {free.map((l) => (
            <label key={l.id} className="flex items-center gap-3 text-sm">
              <span className="flex-1">{l.product_name} <span className="text-xs text-text-3">{t("docs.remaining")}: {unplanned[l.id!]}</span></span>
              <Input type="number" min="0" max={unplanned[l.id!]} step="0.001" className="w-28" value={plan[l.id!] ?? ""}
                onChange={(e) => setPlan((m) => ({ ...m!, [l.id!]: e.target.value }))} />
            </label>
          ))}
          <div className="flex flex-wrap gap-2">
            <Input className="min-w-[10rem] flex-1" value={carrier} onChange={(e) => setCarrier(e.target.value)} placeholder={t("ship.carrier")} aria-label={t("ship.carrier")} />
            <Input className="min-w-[10rem] flex-1" value={address} onChange={(e) => setAddress(e.target.value)} placeholder={t("field.address")} aria-label={t("field.address")} />
          </div>
          <div className="flex justify-end gap-2">
            <Button size="sm" variant="ghost" onClick={() => setPlan(null)}>{t("common.cancel")}</Button>
            <Button size="sm" disabled={!carrier.trim()} loading={create.isPending} onClick={() => create.mutate()}>{t("dlv.create")}</Button>
          </div>
        </div>
      ) : closing ? (
        <div className="space-y-2 border-t border-[color:var(--border)] pt-3 text-sm">
          <p>{t("dlv.closeHint")}</p>
          <div className="flex justify-end gap-2">
            <Button size="sm" variant="ghost" onClick={() => setClosing(false)}>{t("common.cancel")}</Button>
            <Button size="sm" variant="destructive" loading={close.isPending} onClick={() => close.mutate()}>{t("dlv.closeConfirm")}</Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap justify-end gap-2">
          {manager && status === "partial" && <Button size="sm" variant="ghost" onClick={() => { setError(""); setClosing(true); }}>{t("dlv.close")}</Button>}
          {free.length > 0 && (
            <Button size="sm" variant="outline" onClick={() => { setError(""); setPlan(Object.fromEntries(free.map((l) => [l.id!, String(unplanned[l.id!])]))); }}>
              {t("dlv.new")}
            </Button>
          )}
        </div>
      )}
      {error && <p className="text-sm text-danger">{error}</p>}
    </section>
  );
}
