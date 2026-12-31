<?php

namespace App\Console;

use App\Console\Commands\Backend\ExpireBookingHolds;
use App\Console\Commands\Backend\PaymentReminder;
use App\Console\Commands\Backend\GenerateRecurringInvoices;
use App\Console\Commands\Backend\RecalculateStorageUnitStatus;
use App\Console\Commands\Backend\ReconcileNgeniusPayments;
use App\Console\Commands\DB\FlushTransactionalDataCommand;
use App\Jobs\Tenant\AssignLeaveByStatusJob;
use App\Jobs\Tenant\AssignLeaveJob;
use App\Jobs\Tenant\AssignUpcomingWorkingShiftJob;
use App\Jobs\Tenant\RenewHolidayJob;
use App\Jobs\Tenant\UpdateWorkingShiftJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

/**
 * Class Kernel.
 */
class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        PaymentReminder::class,
        GenerateRecurringInvoices::class,
        RecalculateStorageUnitStatus::class,
        ReconcileNgeniusPayments::class,
        FlushTransactionalDataCommand::class,
        ExpireBookingHolds::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('payment:reminder')
            ->daily();

        $schedule->command('invoice:recurring')
            ->daily();

        // Confirm N-Genius payments even if the customer never clicks "Return to basket".
        $schedule->command('ngenius:reconcile-payments')
            ->everyMinute()
            ->withoutOverlapping();

        // Release units held by app bookings that were not paid in time.
        $schedule->command('booking:expire-holds')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->command('queue:work --queue=high,default --tries=2 --stop-when-empty')->everyMinute()->withoutOverlapping();

        // Employee app: punch out employees who left their work location (Settings → Work locations).
        $schedule->command('attendance:auto-punch-out')->everyMinute()->withoutOverlapping();

        // Blog posts scheduled through the MCP schedule_blog tool.
        $schedule->command('mcp:publish-scheduled')->everyMinute()->withoutOverlapping();

        $schedule->job(new UpdateWorkingShiftJob)->dailyAt('00:01');
        $schedule->job(new AssignUpcomingWorkingShiftJob())->dailyAt('00:01');
        $schedule->job(new AssignLeaveByStatusJob)->dailyAt('00:01');
        $schedule->job(new AssignLeaveJob)->monthly();
        $schedule->job(new RenewHolidayJob())->monthly();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
