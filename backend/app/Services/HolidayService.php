<?php

namespace App\Services;

use App\Models\PublicHoliday;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Public holidays: fixed national holidays repeat every year, Islamic ones are
 * typed for each year. Used to count leave days, to move tax deadlines and to
 * warn when a year's Islamic holidays are still missing.
 */
class HolidayService
{
    /**
     * The holidays of a year, as date => [name, kind, paid, id], sorted.
     *
     * @return array<string, array{name: string, kind: string, paid: bool, id: int, recurring: bool}>
     */
    public static function forYear(int $year): array
    {
        $out = [];
        foreach (PublicHoliday::all() as $h) {
            if ($h->recurring) {
                $md = $h->date->format('m-d');
                if ($md === '02-29' && ! Carbon::create($year)->isLeapYear()) {
                    continue;
                }
                $date = "{$year}-{$md}";
            } elseif ((int) $h->date->year === $year) {
                $date = $h->date->format('Y-m-d');
            } else {
                continue;
            }
            // A dated holiday falling on a fixed one keeps the dated name too.
            $out[$date] = isset($out[$date]) && $out[$date]['name'] !== $h->name
                ? ['name' => $out[$date]['name'].' / '.$h->name] + $out[$date]
                : ['name' => $h->name, 'kind' => $h->kind, 'paid' => $h->paid, 'id' => $h->id, 'recurring' => $h->recurring];
        }
        ksort($out);

        return $out;
    }

    public static function isHoliday(Carbon|string $date): bool
    {
        $d = $date instanceof Carbon ? $date : Carbon::parse($date);

        return isset(self::forYear((int) $d->year)[$d->format('Y-m-d')]);
    }

    public static function nameOf(Carbon|string $date): ?string
    {
        $d = $date instanceof Carbon ? $date : Carbon::parse($date);

        return self::forYear((int) $d->year)[$d->format('Y-m-d')]['name'] ?? null;
    }

    /** Holidays between two dates inclusive, as date => name. */
    public static function between(string $from, string $to): array
    {
        $out = [];
        $f = Carbon::parse($from)->toDateString();
        $t = Carbon::parse($to)->toDateString();
        for ($y = (int) substr($f, 0, 4); $y <= (int) substr($t, 0, 4); $y++) {
            foreach (self::forYear($y) as $date => $h) {
                if ($date >= $f && $date <= $t) {
                    $out[$date] = $h['name'];
                }
            }
        }

        return $out;
    }

    /**
     * Leave days between two dates inclusive: Sundays and public holidays are
     * not counted; Saturdays are when the company counts in jours ouvrables.
     */
    public static function leaveDays(string $start, string $end, bool $countSaturday = true): float
    {
        $holidays = self::between($start, $end);
        $days = 0;
        foreach (CarbonPeriod::create($start, $end) as $d) {
            if ($d->isSunday() || (! $countSaturday && $d->isSaturday()) || isset($holidays[$d->format('Y-m-d')])) {
                continue;
            }
            $days++;
        }

        return (float) $days;
    }

    /** A business day: not a weekend, not a public holiday. */
    public static function isBusinessDay(Carbon $d): bool
    {
        return ! $d->isWeekend() && ! self::isHoliday($d);
    }

    /** Whether a year has no Islamic holiday typed in yet. */
    public static function islamicMissing(int $year): bool
    {
        return ! PublicHoliday::where('kind', 'islamic')->where('recurring', false)
            ->whereYear('date', $year)->exists();
    }
}
