<?php

namespace App\Console\Commands;

use App\Exceptions\InvalidTransition;
use App\Models\EInvoice;
use App\Services\EInvoice\EInvoiceService;
use App\Services\EInvoice\ElFatooraClient;
use Illuminate\Console\Command;

/** `php artisan einvoices:refresh` — ask TTN about the invoices still awaiting its answer. */
class RefreshEInvoices extends Command
{
    protected $signature = 'einvoices:refresh';

    protected $description = 'Check the El Fatoora status of sent e-invoices';

    public function handle(): int
    {
        if (! ElFatooraClient::configured()) {
            return self::SUCCESS;
        }
        foreach (EInvoice::where('status', EInvoice::SENT)->orderBy('updated_at')->limit(50)->get() as $e) {
            try {
                $this->line("{$e->number}: ".EInvoiceService::refreshStatus($e)->status);
            } catch (InvalidTransition $ex) {
                // TTN is unreachable or refuses us: no point trying the others now.
                $this->warn("{$e->number}: {$ex->getMessage()}");
                break;
            }
        }

        return self::SUCCESS;
    }
}
