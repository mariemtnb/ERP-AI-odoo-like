<?php

namespace App\Console\Commands;

use App\Services\DeferralService;
use Illuminate\Console\Command;

/** Monthly shares of prepaid expenses and deferred income that are due. */
class PostDeferrals extends Command
{
    protected $signature = 'deferrals:post';

    protected $description = 'Post the shares of prepaid expenses and deferred income that are due';

    public function handle(): int
    {
        $r = DeferralService::postDue();
        $this->info("{$r['posted']} share(s) posted.");
        foreach ($r['errors'] as $e) {
            $this->warn($e);
        }

        return self::SUCCESS;
    }
}
