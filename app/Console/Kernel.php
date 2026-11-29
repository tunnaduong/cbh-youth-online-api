<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

/**
 * The console kernel of the application.
 *
 * This is where you can define your application's command schedule
 * and register the commands for the application.
 */
class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('newsletter:send-weekly')
            ->weeklyOn(1, '08:00')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping();

        $schedule->command('stories:cleanup-expired')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('confessions:publish-scheduled')
            ->everyMinute()
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
