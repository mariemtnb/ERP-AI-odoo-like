<?php

namespace App\Services\Pos;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\PosClosure;
use App\Models\PosIncident;
use App\Models\PosOrder;
use App\Models\PosTicket;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The register journal (décret 2019-1126): every ticket is recorded before it
 * is printed, numbered without gaps and chained to the previous one by its
 * SHA-256, so a changed or missing ticket is detected by verify().
 */
class RegisterService
{
    public const SOFTWARE = 'Intelligent ERP POS 1.4';

    /** Arrêté du 14 octobre 2025: who must be equipped, and from when. */
    public const DEADLINES = [
        'first' => '2025-11-01',          // companies: classified tourist restaurants, tea rooms, cafés of 2nd/3rd category
        'company' => '2026-07-01',        // other companies
        'person_real' => '2027-07-01',    // individuals, régime réel with monthly declarations
        'person_other' => '2028-07-01',   // other individuals
    ];

    /** Tickets and business days follow Tunisian time, whatever the server's clock (columns stay in the application's). */
    public const TZ = 'Africa/Tunis';

    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    // ---------- tickets ----------

    /** Ticket of a recorded sale or refund. */
    public static function recordOrder(PosOrder $order, User $user): PosTicket
    {
        $order->loadMissing(['lines.product', 'payments', 'customer']);
        $original = $order->refund_of_id
            ? PosTicket::where('pos_order_id', $order->refund_of_id)->where('kind', PosTicket::NORMAL)->first() : null;

        return self::record(
            operation: $order->refund_of_id ? PosTicket::REFUND : PosTicket::SALE,
            kind: PosTicket::NORMAL,
            lines: $order->lines,
            payments: $order->payments->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount])->all(),
            user: $user,
            sessionId: $order->session_id,
            order: $order,
            original: $original,
        );
    }

    /**
     * @param  Collection<int,\App\Models\PosOrderLine>  $lines  saved or not (training and pro-forma tickets)
     * @param  array<int,array{method:string,amount:float}>  $payments
     */
    public static function record(
        string $operation, string $kind, Collection $lines, array $payments, User $user,
        ?int $sessionId, ?PosOrder $order = null, ?PosTicket $original = null,
    ): PosTicket {
        $company = CompanyProfile::current();
        $total = round((float) $lines->sum(fn ($l) => $l->subtotal()), Money::SCALE);
        $paid = round(array_sum(array_column($payments, 'amount')), Money::SCALE);

        $content = [
            'operation' => $operation,
            'kind' => $kind,
            'order' => $order?->number,
            'original' => $original?->number(),
            'company' => [
                'legal_name' => (string) $company->legal_name,
                'trade_name' => (string) $company->trade_name,
                'tax_id' => $company->fullTaxId(),
                'address' => trim("{$company->address} {$company->postal_code} {$company->city}"),
            ],
            'register' => (string) $company->pos_register_id,
            'software' => self::SOFTWARE,
            'onsite' => (bool) $company->pos_onsite,
            'agent' => $user->email,
            'customer' => $order?->customer ? ['name' => $order->customer->name, 'tax_id' => (string) $order->customer->tax_id] : null,
            'reason' => $order?->refund_reason,
            'lines' => $lines->map(fn ($l) => [
                'sku' => (string) $l->product?->sku,
                'name' => (string) $l->product?->name,
                'quantity' => self::num((float) $l->quantity),
                'unit_ht' => self::num((float) $l->quantity == 0.0 ? 0 : $l->htAmount() / (float) $l->quantity),
                'ht' => self::num($l->htAmount()),
                'vat_rate' => self::num((float) $l->tax_rate),
                'discount' => self::num((float) $l->quantity * (float) $l->unit_price - $l->subtotal()),
                'ttc' => self::num($l->subtotal()),
            ])->values()->all(),
            'taxes' => $lines->groupBy(fn ($l) => self::num((float) $l->tax_rate))->map(fn ($g, $rate) => [
                'rate' => (string) $rate,
                'base' => self::num($g->sum(fn ($l) => $l->subtotal() - $l->vatAmount())),
                'amount' => self::num($g->sum(fn ($l) => $l->vatAmount())),
            ])->sortBy(fn ($t) => (float) $t['rate'])->values()->all(),
            'fodec' => self::num($lines->sum(fn ($l) => $l->fodecAmount())),
            'duty' => self::num($lines->sum(fn ($l) => $l->dutyAmount())),
            'total_ht' => self::num($lines->sum(fn ($l) => $l->htAmount())),
            'total_vat' => self::num($lines->sum(fn ($l) => $l->vatAmount())),
            'discounts' => self::num($lines->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_price - $l->subtotal())),
            'total' => self::num($total),
            'payments' => array_map(fn ($p) => ['method' => $p['method'], 'amount' => self::num((float) $p['amount'])], $payments),
            'paid' => self::num($paid),
            'change' => self::num($payments === [] ? 0 : max(0, $paid - $total) * ($operation === PosTicket::REFUND ? 0 : 1)),
        ];

        return self::append($content, $user, $sessionId, $order?->id, $original?->id, $total);
    }

    /** A copy is a new ticket with its own number, showing the content of the original. */
    public static function copy(PosTicket $ticket, User $user): PosTicket
    {
        if ($ticket->kind !== PosTicket::NORMAL) {
            throw new InvalidTransition('Only a normal ticket can be copied.');
        }
        $content = ['kind' => PosTicket::COPY, 'original' => $ticket->number(), 'original_issued_at' => $ticket->content()['issued_at'],
            'agent' => $user->email] + $ticket->content();

        return self::append($content, $user, $ticket->session_id, $ticket->pos_order_id, $ticket->id, (float) $ticket->total);
    }

    private static function append(array $content, User $user, ?int $sessionId, ?int $orderId, ?int $originalId, float $total): PosTicket
    {
        return DB::transaction(function () use ($content, $user, $sessionId, $orderId, $originalId, $total) {
            self::lock();
            $last = PosTicket::orderByDesc('seq')->first(['seq', 'hash']);
            $seq = (int) ($last?->seq ?? 0) + 1;
            $now = now()->startOfSecond();
            unset($content['fiscal']);
            $content = ['seq' => $seq, 'issued_at' => $now->copy()->setTimezone(self::TZ)->format('Y-m-d H:i:s')] + $content;
            // Signed before it is recorded and printed; an unsigned ticket says so.
            $content['fiscal'] = app(FiscalDataModule::class)->sign($content);

            $payload = self::encode($content);
            $prev = $last?->hash ?? self::GENESIS;

            return PosTicket::create([
                'seq' => $seq, 'operation' => $content['operation'], 'kind' => $content['kind'],
                'pos_order_id' => $orderId, 'original_id' => $originalId, 'session_id' => $sessionId, 'user_id' => $user->id,
                'issued_at' => $now, 'total' => $total,
                'payload' => $payload, 'prev_hash' => $prev, 'hash' => self::hash($prev, $payload),
            ]);
        });
    }

    /**
     * The original is printed once; after that the client gets a copy.
     */
    public static function markPrinted(PosTicket $ticket, User $user): void
    {
        $new = DB::table('pos_ticket_prints')->insertOrIgnore(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'printed_at' => now()]);
        if (! $new) {
            throw new InvalidTransition("Ticket {$ticket->number()} has already been printed. Issue a copy instead.");
        }
    }

    // ---------- daily closing ----------

    /**
     * Close every ticket not closed yet, one report per calendar day.
     *
     * @return Collection<int,PosClosure>
     */
    public static function close(?User $user, bool $onlyPastDays = false): Collection
    {
        return DB::transaction(function () use ($user, $onlyPastDays) {
            self::lock();
            $last = PosClosure::orderByDesc('seq')->first();
            $tickets = PosTicket::where('seq', '>', (int) ($last?->last_ticket ?? 0))
                ->when($onlyPastDays, fn ($q) => $q->where('issued_at', '<', self::dayStart(now(self::TZ)->toDateString())))
                ->orderBy('seq')->get();

            $out = collect();
            foreach ($tickets->groupBy(fn ($t) => $t->issued_at->copy()->setTimezone(self::TZ)->toDateString()) as $date => $day) {
                $seq = (int) ($last?->seq ?? 0) + 1;
                $report = ['seq' => $seq, 'business_date' => $date, 'first_ticket' => $day->first()->seq, 'last_ticket' => $day->last()->seq,
                    'last_ticket_hash' => $day->last()->hash] + self::totals($day);
                $report['perpetual_total'] = self::num((float) ($last?->content()['perpetual_total'] ?? 0) + (float) $report['net']);
                $payload = self::encode($report);
                $prev = $last?->hash ?? self::GENESIS;
                $last = PosClosure::create([
                    'seq' => $seq, 'business_date' => $date,
                    'first_ticket' => $day->first()->seq, 'last_ticket' => $day->last()->seq,
                    'total' => (float) $report['net'], 'payload' => $payload,
                    'prev_hash' => $prev, 'hash' => self::hash($prev, $payload),
                    'user_id' => $user?->id, 'closed_at' => now(),
                ]);
                $out->push($last);
            }

            return $out;
        });
    }

    /** Sales and receipts of a set of tickets. Copies, training and pro-forma are counted, never added. */
    public static function totals(Collection $tickets): array
    {
        $real = $tickets->filter(fn ($t) => $t->kind === PosTicket::NORMAL && $t->operation !== PosTicket::TRAINING);
        $contents = $real->map(fn ($t) => $t->content());
        $sum = fn (Collection $c, string $k) => self::num($c->sum(fn ($x) => (float) $x[$k]));
        $methods = [];
        foreach ($contents as $c) {
            foreach ($c['payments'] as $p) {
                $methods[$p['method']] = ($methods[$p['method']] ?? 0) + (float) $p['amount'];
            }
            // The change is handed back in cash.
            if ((float) $c['change'] > 0) {
                $methods['cash'] = ($methods['cash'] ?? 0) - (float) $c['change'];
            }
        }
        ksort($methods);

        return [
            'counts' => [
                'sales' => $real->where('operation', PosTicket::SALE)->count(),
                'refunds' => $real->where('operation', PosTicket::REFUND)->count(),
                'copies' => $tickets->where('kind', PosTicket::COPY)->count(),
                'training' => $tickets->where('operation', PosTicket::TRAINING)->where('kind', '!=', PosTicket::COPY)->count(),
                'proforma' => $tickets->where('kind', PosTicket::PROFORMA)->count(),
            ],
            'sales' => $sum($contents->where('operation', PosTicket::SALE), 'total'),
            'refunds' => $sum($contents->where('operation', PosTicket::REFUND), 'total'),
            'net' => $sum($contents, 'total'),
            'net_ht' => $sum($contents, 'total_ht'),
            'net_vat' => $sum($contents, 'total_vat'),
            'fodec' => $sum($contents, 'fodec'),
            'duty' => $sum($contents, 'duty'),
            'discounts' => $sum($contents, 'discounts'),
            'taxes' => $contents->flatMap(fn ($c) => $c['taxes'])->groupBy('rate')->map(fn ($g, $rate) => [
                'rate' => (string) $rate, 'base' => $sum($g, 'base'), 'amount' => $sum($g, 'amount'),
            ])->sortBy(fn ($t) => (float) $t['rate'])->values()->all(),
            'payments' => collect($methods)->map(fn ($a, $m) => ['method' => $m, 'amount' => self::num($a)])->values()->all(),
            'agents' => $contents->groupBy('agent')->map(fn ($g, $a) => ['agent' => $a, 'tickets' => $g->count(), 'total' => $sum($g, 'total')])->values()->all(),
        ];
    }

    // ---------- control ----------

    /**
     * Recompute both chains.
     *
     * @return array{ok: bool, tickets: int, closures: int, problems: string[]}
     */
    public static function verify(): array
    {
        $problems = [];
        $count = ['tickets' => 0, 'closures' => 0];
        $orders = PosOrder::pluck('total_amount', 'id');
        foreach (['tickets' => PosTicket::class, 'closures' => PosClosure::class] as $name => $model) {
            $prev = self::GENESIS;
            $expected = 1;
            foreach ($model::orderBy('seq')->lazyById(500, 'seq') as $row) {
                $count[$name]++;
                $c = $row->content();
                $label = ($name === 'tickets' ? 'Ticket ' : 'Closing ').$row->seq;
                if ((int) $row->seq !== $expected) {
                    $problems[] = "{$label}: number {$expected} is missing";
                }
                if ($row->prev_hash !== $prev || $row->hash !== self::hash($row->prev_hash, $row->payload)) {
                    $problems[] = "{$label}: the content or the chain was changed";
                }
                // The columns used by the screens must say the same as the hashed text.
                $same = (int) ($c['seq'] ?? 0) === (int) $row->seq
                    && abs((float) ($c[$name === 'tickets' ? 'total' : 'net'] ?? 0) - (float) $row->total) < Money::EPSILON
                    && ($name === 'closures' || ($c['operation'] === $row->operation && $c['kind'] === $row->kind
                        && $c['issued_at'] === $row->issued_at->copy()->setTimezone(self::TZ)->format('Y-m-d H:i:s')));
                if (! $same) {
                    $problems[] = "{$label}: the columns do not match the recorded content";
                }
                if ($name === 'tickets' && $row->pos_order_id
                    && abs((float) ($orders[$row->pos_order_id] ?? 0) - (float) $row->total) >= Money::EPSILON) {
                    $problems[] = "{$label}: the sale it refers to was changed";
                }
                $prev = $row->hash;
                $expected = (int) $row->seq + 1;
            }
        }
        // The end of a chain can only be checked against what was closed.
        $closed = (int) PosClosure::max('last_ticket');
        if ($closed > (int) PosTicket::max('seq')) {
            $problems[] = "Tickets closed up to number {$closed} are missing";
        }

        return ['ok' => $problems === [], ...$count, 'problems' => array_slice($problems, 0, 50)];
    }

    /** What the register page shows: obligations, connection, breakdowns, tickets waiting for a closing. */
    public static function status(): array
    {
        $company = CompanyProfile::current();
        $deadline = self::DEADLINES[$company->pos_onsite_category] ?? null;
        $year = [now()->startOfYear(), now()->endOfYear()];
        $incidents = PosIncident::where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $year[0]))->get();
        $connected = app(FiscalDataModule::class)->connected();

        return [
            'onsite' => (bool) $company->pos_onsite,
            'category' => $company->pos_onsite_category,
            'deadline' => $deadline,
            'mandatory' => (bool) $company->pos_onsite && $deadline !== null && $deadline <= today()->toDateString(),
            'module_connected' => $connected,
            'register_id' => $company->pos_register_id,
            'imdf' => $company->pos_imdf,
            'missing' => array_values(array_filter([
                $company->legal_name ? null : 'legal_name',
                $company->trade_name ? null : 'trade_name',
                $company->tax_id ? null : 'tax_id',
                $company->pos_register_id ? null : 'register_id',
            ])),
            'unclosed_tickets' => PosTicket::where('seq', '>', (int) PosClosure::max('last_ticket'))->count(),
            'incident_days' => $incidents->sum(fn ($i) => $i->days(...$year)),
            'incident_days_limit' => PosIncident::MAX_DAYS_PER_YEAR,
            'open_incident' => $incidents->firstWhere('ended_at', null)?->toApi(),
        ];
    }

    // ---------- helpers ----------

    /** Midnight in Tunisia on that date, in the application's time. */
    public static function dayStart(string $date, int $plusDays = 0): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse($date, self::TZ)->startOfDay()->addDays($plusDays)->setTimezone(config('app.timezone'));
    }

    /** One writer at a time, so numbers never clash or skip. Released at the end of the transaction. */
    private static function lock(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(20191126)');
        }
    }

    private static function num(float $n): string
    {
        $s = number_format(round($n, Money::SCALE), Money::SCALE, '.', '');

        return $s === '-0.000' ? '0.000' : $s;
    }

    private static function encode(array $c): string
    {
        return json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function hash(string $prev, string $payload): string
    {
        return hash('sha256', $prev."\n".$payload);
    }
}
