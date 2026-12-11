<?php

namespace App\Console\Commands\Backend;

use App\Services\Booking\BookingService;
use Illuminate\Console\Command;

class ExpireBookingHolds extends Command
{
    protected $signature = 'booking:expire-holds';

    protected $description = 'Release units held by customer app bookings whose hold has run out';

    public function handle(BookingService $bookings): int
    {
        $count = $bookings->expireOverdue();
        $this->info(sprintf('Expired %d booking(s).', $count));

        return self::SUCCESS;
    }
}
