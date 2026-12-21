<?php

namespace App\Console\Commands;

use App\Services\NotificationScanner;
use Illuminate\Console\Command;

/**
 * `php artisan notifications:scan`
 *
 * Generates the time-based notifications (tax deadlines and attestations,
 * cheques due, instalments overdue, low stock, pending approvals). Runs every
 * hour from the `scheduler` container (see routes/console.php); can also be
 * run by hand or through POST /notifications/scan.
 */
class ScanNotifications extends Command
{
    protected $signature = 'notifications:scan';

    protected $description = 'Generate notifications from the current state of the business';

    public function handle(): int
    {
        $result = NotificationScanner::scan();

        foreach ($result as $detector => $count) {
            $this->line(sprintf('  %-24s %d', $detector, $count));
        }
        $this->info('Created ' . array_sum($result) . ' notification(s).');

        return self::SUCCESS;
    }
}
