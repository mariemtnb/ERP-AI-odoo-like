<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Lettrage: matching a partner's debits and credits (invoice ↔ payment) on
 * the third-party accounts, with a code per match (A, B, … Z, AA, AB…).
 */
class LetteringService
{
    private static function code(int $n): string
    {
        $s = '';
        $n++;
        while ($n > 0) {
            $n--;
            $s = chr(65 + $n % 26).$s;
            $n = intdiv($n, 26);
        }

        return $s;
    }

    private static function base(string $type, int $id)
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.partner_type', $type)->where('l.partner_id', $id);
    }

    /** Partners with lines still to match. */
    public static function partners(): array
    {
        $rows = DB::table('journal_entry_lines')->whereNotNull('partner_id')->whereNull('lettering')
            ->groupBy('partner_type', 'partner_id')
            ->get(['partner_type', 'partner_id', DB::raw('COUNT(*) as n'), DB::raw('SUM(debit) - SUM(credit) as balance')]);
        $names = [
            'customer' => DB::table('customers')->pluck('name', 'id'),
            'supplier' => DB::table('suppliers')->pluck('name', 'id'),
        ];

        return $rows->map(fn ($r) => ['partner_type' => $r->partner_type, 'partner_id' => (int) $r->partner_id,
            'name' => $names[$r->partner_type][$r->partner_id] ?? '?', 'open_lines' => (int) $r->n,
            'balance' => round((float) $r->balance, Money::SCALE)])->sortBy('name')->values()->all();
    }

    public static function lines(string $type, int $id, bool $openOnly = true): array
    {
        return self::base($type, $id)->when($openOnly, fn ($q) => $q->whereNull('l.lettering'))
            ->orderBy('e.entry_date')->orderBy('l.id')
            ->get(['l.id', 'e.entry_date as date', 'e.number', 'a.code as account', 'l.label', 'e.memo', 'l.debit', 'l.credit', 'l.lettering'])
            ->map(fn ($r) => ['id' => $r->id, 'date' => $r->date, 'number' => $r->number, 'account' => $r->account,
                'label' => $r->label ?: $r->memo, 'debit' => round((float) $r->debit, Money::SCALE),
                'credit' => round((float) $r->credit, Money::SCALE), 'lettering' => $r->lettering])->all();
    }

    /** Letter a set of lines: same partner, all open, debits = credits. */
    public static function letter(array $lineIds): string
    {
        $lines = DB::table('journal_entry_lines')->whereIn('id', $lineIds)->get();
        if ($lines->count() < 2 || $lines->count() !== count(array_unique($lineIds))) {
            throw new InvalidTransition('Select at least one debit and one credit.');
        }
        if ($lines->pluck('partner_type')->unique()->count() !== 1 || $lines->pluck('partner_id')->unique()->count() !== 1 || ! $lines->first()->partner_id) {
            throw new InvalidTransition('All lines must belong to the same customer or supplier.');
        }
        if ($lines->whereNotNull('lettering')->isNotEmpty()) {
            throw new InvalidTransition('Some lines are already lettered.');
        }
        $diff = round((float) $lines->sum('debit') - (float) $lines->sum('credit'), Money::SCALE);
        if (abs($diff) > 0.0005) {
            throw new InvalidTransition("Debits and credits differ by {$diff}: they cannot be lettered together.");
        }
        $first = $lines->first();
        $used = DB::table('journal_entry_lines')->where('partner_type', $first->partner_type)->where('partner_id', $first->partner_id)
            ->whereNotNull('lettering')->distinct()->count('lettering');
        $code = self::code($used);
        DB::table('journal_entry_lines')->whereIn('id', $lineIds)->update(['lettering' => $code, 'lettered_at' => now()->toDateString()]);

        return $code;
    }

    public static function unletter(string $type, int $id, string $code): int
    {
        return DB::table('journal_entry_lines')->where('partner_type', $type)->where('partner_id', $id)
            ->where('lettering', $code)->update(['lettering' => null, 'lettered_at' => null]);
    }

    /**
     * Automatic lettrage: everything when the open lines net to zero, else
     * each debit with a credit of exactly the same amount (oldest first).
     *
     * @return int number of matches made
     */
    public static function auto(string $type, int $id): int
    {
        $open = collect(self::lines($type, $id));
        if ($open->count() >= 2 && abs($open->sum('debit') - $open->sum('credit')) < 0.0005) {
            self::letter($open->pluck('id')->all());

            return 1;
        }
        $made = 0;
        $credits = $open->filter(fn ($l) => $l['credit'] > 0)->values()->all();
        foreach ($open->filter(fn ($l) => $l['debit'] > 0) as $d) {
            foreach ($credits as $k => $c) {
                if (abs($d['debit'] - $c['credit']) < 0.0005) {
                    self::letter([$d['id'], $c['id']]);
                    unset($credits[$k]);
                    $made++;
                    break;
                }
            }
        }

        return $made;
    }
}
