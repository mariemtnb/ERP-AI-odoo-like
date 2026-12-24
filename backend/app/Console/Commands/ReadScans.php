<?php

namespace App\Console\Commands;

use App\Services\Scan\DocumentScanService;
use Illuminate\Console\Command;

/** Reads the papers that were scanned, and books the clear ones. */
class ReadScans extends Command
{
    protected $signature = 'scans:read';

    protected $description = 'Read the scanned papers that are waiting';

    public function handle(): int
    {
        $this->info(DocumentScanService::processWaiting().' paper(s) read.');

        return self::SUCCESS;
    }
}
