import { useId } from "react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { Button } from "./button";
import { Input } from "./input";
import { Label } from "./label";
import { Select } from "./select";
import { localeOf, monthLabel } from "@/lib/dates";
import { useI18n } from "@/lib/i18n";
import {
  allTime, isValid, monthOf, partsOf, quarterOf, step, thisMonth, yearOf, type Period, type PeriodMode,
} from "@/lib/period";

const thisYearNumber = () => new Date().getFullYear();

/** Ten years back and one ahead, always with the chosen one. */
function years(chosen: number) {
  const list = Array.from({ length: 12 }, (_, i) => thisYearNumber() + 1 - i);
  return list.includes(chosen) ? list : [...list, chosen].sort((a, b) => b - a);
}

function YearSelect({ id, value, onChange }: { id: string; value: number; onChange: (y: number) => void }) {
  const { t } = useI18n();
  return (
    <div className="space-y-1.5">
      <Label htmlFor={id}>{t("per.year")}</Label>
      <Select id={id} className="w-28" value={value} onChange={(e) => onChange(Number(e.target.value))}>
        {years(value).map((y) => <option key={y} value={y}>{y}</option>)}
      </Select>
    </div>
  );
}

function MonthSelect({ id, value, onChange }: { id: string; value: number; onChange: (m: number) => void }) {
  const { t, lang } = useI18n();
  return (
    <div className="space-y-1.5">
      <Label htmlFor={id}>{t("per.month")}</Label>
      <Select id={id} className="w-36" value={value} onChange={(e) => onChange(Number(e.target.value))}>
        {Array.from({ length: 12 }, (_, i) => (
          <option key={i} value={i + 1}>{new Date(2026, i, 1).toLocaleDateString(localeOf(lang), { month: "long" })}</option>
        ))}
      </Select>
    </div>
  );
}

/** Choose a month, a quarter, a year or two dates, and move back and forth. */
export function PeriodPicker({ value, onChange, modes = ["month", "quarter", "year", "dates"] }: {
  value: Period; onChange: (p: Period) => void; modes?: PeriodMode[];
}) {
  const { t } = useI18n();
  const id = useId();
  const { year, month, quarter } = partsOf(value);

  const setMode = (mode: PeriodMode) => {
    if (mode === "all") return onChange(allTime);
    // From "all" there is no date to keep: start from the current month.
    const base = value.mode === "all" ? thisMonth() : value;
    // Going from a year to a month: the current month when the year is this one.
    const now = new Date();
    const m = value.mode === "year" && year === now.getFullYear() ? now.getMonth() + 1 : month;
    if (mode === "month") return onChange(monthOf(year, m));
    if (mode === "quarter") return onChange(quarterOf(year, Math.ceil(m / 3)));
    if (mode === "year") return onChange(yearOf(year));
    onChange({ mode, from: base.from, to: base.to });
  };

  return (
    <div className="flex flex-wrap items-end gap-3" role="group" aria-label={t("per.period")}>
      <div className="space-y-1.5">
        <Label htmlFor={`${id}-mode`}>{t("per.period")}</Label>
        <Select id={`${id}-mode`} className="w-40" value={value.mode} onChange={(e) => setMode(e.target.value as PeriodMode)}>
          {modes.map((m) => <option key={m} value={m}>{t(`per.mode.${m}`)}</option>)}
        </Select>
      </div>
      {value.mode === "month" && <MonthSelect id={`${id}-m`} value={month} onChange={(m) => onChange(monthOf(year, m))} />}
      {value.mode === "quarter" && (
        <div className="space-y-1.5">
          <Label htmlFor={`${id}-q`}>{t("per.quarter")}</Label>
          <Select id={`${id}-q`} className="w-40" value={quarter} onChange={(e) => onChange(quarterOf(year, Number(e.target.value)))}>
            {[1, 2, 3, 4].map((q) => <option key={q} value={q}>{t(`per.q${q}`)}</option>)}
          </Select>
        </div>
      )}
      {(value.mode === "month" || value.mode === "quarter") && (
        <YearSelect id={`${id}-y`} value={year} onChange={(y) => onChange(value.mode === "month" ? monthOf(y, month) : quarterOf(y, quarter))} />
      )}
      {value.mode === "year" && <YearSelect id={`${id}-y`} value={year} onChange={(y) => onChange(yearOf(y))} />}
      {value.mode === "dates" && (
        <>
          <div className="space-y-1.5">
            <Label htmlFor={`${id}-from`}>{t("common.from")}</Label>
            <Input id={`${id}-from`} type="date" className="w-40" value={value.from} onChange={(e) => onChange({ ...value, from: e.target.value })} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor={`${id}-to`}>{t("common.to")}</Label>
            <Input id={`${id}-to`} type="date" className="w-40" value={value.to} onChange={(e) => onChange({ ...value, to: e.target.value })} />
          </div>
        </>
      )}
      {value.mode !== "all" && isValid(value) && (
        <div className="flex gap-1">
          <Button type="button" variant="outline" className="px-2.5" aria-label={t("per.previous")} onClick={() => onChange(step(value, -1))}><ChevronLeft className="h-4 w-4 rtl:rotate-180" /></Button>
          <Button type="button" variant="outline" className="px-2.5" aria-label={t("per.next")} onClick={() => onChange(step(value, 1))}><ChevronRight className="h-4 w-4 rtl:rotate-180" /></Button>
        </div>
      )}
      {!isValid(value) && <p role="alert" className="pb-2.5 text-sm text-danger">{t("per.wrong")}</p>}
    </div>
  );
}

/** One month, "YYYY-MM": a month and a year to choose, the same in every browser. */
export function MonthPicker({ value, onChange }: { value: string; onChange: (month: string) => void }) {
  const { t, lang } = useI18n();
  const id = useId();
  const [y, m] = value.split("-").map(Number);
  const set = (year: number, month: number) => onChange(monthOf(year, month).from.slice(0, 7));
  const move = (n: number) => onChange(step(monthOf(y, m), n).from.slice(0, 7));
  return (
    <div className="flex flex-wrap items-end gap-3" role="group" aria-label={monthLabel(`${value}-01`, lang)}>
      <MonthSelect id={`${id}-m`} value={m} onChange={(v) => set(y, v)} />
      <YearSelect id={`${id}-y`} value={y} onChange={(v) => set(v, m)} />
      <div className="flex gap-1">
        <Button type="button" variant="outline" className="px-2.5" aria-label={t("per.previous")} onClick={() => move(-1)}><ChevronLeft className="h-4 w-4 rtl:rotate-180" /></Button>
        <Button type="button" variant="outline" className="px-2.5" aria-label={t("per.next")} onClick={() => move(1)}><ChevronRight className="h-4 w-4 rtl:rotate-180" /></Button>
      </div>
    </div>
  );
}
