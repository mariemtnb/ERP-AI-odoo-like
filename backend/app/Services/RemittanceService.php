<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\BankRemittance;
use App\Models\PaymentInstrument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Bordereaux de remise. Creating one deposits every instrument still in hand. */
class RemittanceService
{
    /** Incoming instruments in hand, or already deposited on this account without a bordereau. */
    public static function candidates(string $kind, ?int $bankAccountId): Builder
    {
        return PaymentInstrument::query()
            ->where('kind', $kind)
            ->where('direction', PaymentInstrument::DIRECTION_IN)
            ->whereNull('remittance_id')
            ->where(fn ($q) => $q
                ->where('status', PaymentInstrument::STATUS_RECEIVED)
                ->orWhere(fn ($d) => $d
                    ->whereIn('status', [PaymentInstrument::STATUS_DEPOSITED, PaymentInstrument::STATUS_PENDING])
                    ->where('bank_account_id', $bankAccountId)));
    }

    /** @param  int[]  $ids */
    public static function create(string $kind, BankAccount $account, array $ids, string $date, User $user): BankRemittance
    {
        $ids = array_values(array_unique($ids));

        return DB::transaction(function () use ($kind, $account, $ids, $date, $user) {
            $items = self::candidates($kind, $account->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if (! $ids || $items->count() !== count($ids)) {
                throw new InvalidTransition('Some of the selected instruments can no longer be handed to the bank. Refresh the list.');
            }

            $remittance = BankRemittance::create([
                'number' => DocumentService::nextNumber('REM', BankRemittance::class),
                'kind' => $kind,
                'bank_account_id' => $account->id,
                'remittance_date' => $date,
                'total' => round((float) $items->sum(fn ($i) => (float) $i->amount), 3),
                'items_count' => $items->count(),
                'created_by' => $user->id,
            ]);

            foreach ($items as $item) {
                if ($item->status === PaymentInstrument::STATUS_RECEIVED) {
                    $item = InstrumentService::deposit($item, $user, $account->id, $date);
                }
                $item->update(['remittance_id' => $remittance->id]);
            }

            return $remittance;
        });
    }
}
