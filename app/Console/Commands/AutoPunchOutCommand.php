<?php

namespace App\Console\Commands;

use App\Support\AutoPunchOut;
use Illuminate\Console\Command;

/**
 * Closes punches automatically: employees who left their work site and did
 * not come back within the grace time, and, when the admin has turned it on,
 * punches open longer than the maximum hours. Runs every minute.
 */
class AutoPunchOutCommand extends Command
{
    protected $signature = 'attendance:auto-punch-out';

    protected $description = 'Close punches of employees who left their work location, or that are open too long';

    public function handle(): int
    {
        $done = AutoPunchOut::run();
        if (array_sum($done)) {
            $this->info("Left work location: {$done['left_work_location']}, open too long: {$done['max_open_hours']}");
        }

        return self::SUCCESS;
    }
}
