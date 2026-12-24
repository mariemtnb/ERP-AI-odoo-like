import { useState } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { listWarehouses } from "@/api/crm";
import { useI18n } from "@/lib/i18n";
import * as sh from "@/api/shipping";

/** Ship a pending shipment: tracking number and, when it carries goods, what really leaves. */
export function ShipForm({ shipment, onDone, onClose }: { shipment: sh.Shipment; onDone: () => void; onClose: () => void }) {
  const { t } = useI18n();
  const goods = shipment.lines.length > 0;
  const [tracking, setTracking] = useState("");
  const [carrier, setCarrier] = useState("");
  const ready = shipment.ready;
  const notReady = ready !== null && Object.values(ready).every((q) => Number(q) <= 0);
  const [warehouse, setWarehouse] = useState(shipment.warehouse ? String(shipment.warehouse) : "");
  const [qty, setQty] = useState<Record<number, string>>(() =>
    Object.fromEntries(shipment.lines.map((l) => [l.id, String(Number(ready ? ready[l.id] ?? 0 : l.quantity))])));
  const [backorder, setBackorder] = useState(true);
  const warehousesQ = useQuery({ queryKey: ["warehouses"], queryFn: listWarehouses, enabled: goods && !ready });
  const short = shipment.lines.some((l) => Number(qty[l.id] || 0) < Number(l.quantity));

  const ship = useMutation({
    mutationFn: () => sh.shipShipment(shipment.id, {
      tracking_number: tracking || undefined,
      carrier: carrier.trim() || undefined,
      ...(goods && {
        warehouse: warehouse && !ready ? Number(warehouse) : undefined,
        backorder: short && backorder,
        lines: shipment.lines.map((l) => ({ line: l.id, quantity: Number(qty[l.id] || 0) })),
      }),
    }),
    onSuccess: onDone,
  });
  const error = (ship.error as any)?.response?.data?.detail;

  return (
    <div className="space-y-3">
      {shipment.carrier
        ? <p className="text-sm text-text-3">{t("ship.via")} {shipment.carrier}. {t("ship.viaHint")}</p>
        : <Input value={carrier} onChange={(e) => setCarrier(e.target.value)} placeholder={t("ship.carrier")} aria-label={t("ship.carrier")} />}
      {notReady && <p className="text-sm text-danger">{t("wt.notReady")}</p>}
      <Input value={tracking} onChange={(e) => setTracking(e.target.value)} placeholder={t("ship.trackingPlaceholder")} aria-label={t("ship.tracking")} />
      {goods && (
        <>
          {!ready && <Select value={warehouse} onChange={(e) => setWarehouse(e.target.value)} aria-label={t("dlv.warehouse")}>
            <option value="">{t("dlv.defaultWarehouse")}</option>
            {(warehousesQ.data ?? []).map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
          </Select>}
          {shipment.lines.map((l) => (
            <label key={l.id} className="flex items-center gap-3 text-sm">
              <span className="flex-1">{l.product_name} <span className="text-xs text-text-3">{t("dlv.planned")}: {Number(l.quantity)}{ready && <> · {t("wt.prepared")}: {Number(ready[l.id] ?? 0)}</>}</span></span>
              <Input type="number" min="0" max={Number(ready ? ready[l.id] ?? 0 : l.quantity)} step="0.001" className="w-28" value={qty[l.id]}
                onChange={(e) => setQty((m) => ({ ...m, [l.id]: e.target.value }))} />
            </label>
          ))}
          {short && (
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={backorder} onChange={(e) => setBackorder(e.target.checked)} />
              {t("dlv.backorder")}
            </label>
          )}
        </>
      )}
      {ship.isError && <p className="text-sm text-danger">{error ?? t("docs.actionFailed")}</p>}
      <div className="flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
        <Button disabled={notReady} loading={ship.isPending} onClick={() => ship.mutate()}>{t("ship.markShipped")}</Button>
      </div>
    </div>
  );
}
