<?php

namespace App\Console\Commands;

use App\Services\Pos\RegisterService;
use Illuminate\Console\Command;

/** Daily closing of the days that are over and were not closed by hand. */
class ClosePosDays extends Command
{
    protected $signature = 'pos:close-days';

    protected $description = 'Write the closing report of every finished day that has unclosed tickets';

    public function handle(): int
    {
        $made = RegisterService::close(null, onlyPastDays: true);
        $this->info($made->count().' closing(s) written.');

        return self::SUCCESS;
    }
}
