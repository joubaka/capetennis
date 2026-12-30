<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('assistant:prune --apply --limit=1000')->hourly()->withoutOverlapping();
        // Hostking invokes schedule:run at :02, :07, :12, and every five minutes thereafter.
        $schedule->command('player-plus:refresh-derived --scheduled')->dailyAt('03:02')->timezone('Africa/Johannesburg')->withoutOverlapping(480)->runInBackground();
        $schedule->command('player-plus:refresh-derived --resume --scheduled')->everyMinute()->between('03:07', '06:57')->timezone('Africa/Johannesburg')->withoutOverlapping(480)->runInBackground();
        $schedule->command('player-plus:notifications --apply')->dailyAt('08:32')->timezone('Africa/Johannesburg')->withoutOverlapping();
        $schedule->command('player-plus:publication-notifications')->everyMinute()->withoutOverlapping();
        $schedule->command('player-plus:event-updates')->everyMinute()->withoutOverlapping();
        $schedule->command('marketing:instagram-growth')->dailyAt('18:02')
            ->timezone('Africa/Johannesburg')->withoutOverlapping(10)
            ->when(fn () => filled(config('instagram.token')));
        $schedule->command('marketing:instagram-wrap')->everyMinute()->mondays()
            ->between('08:00', '09:00')->timezone('Africa/Johannesburg')->withoutOverlapping();
        $schedule->command('marketing:instagram:publish')->everyMinute()->mondays()
            ->between('08:00', '12:00')->timezone('Africa/Johannesburg')->withoutOverlapping()
            ->when(fn () => filled(config('instagram.weekly_auto_publish_from')));
        $schedule->command('marketing:instagram:publish --monthly')->cron('* * 1 * *')
            ->between('08:00', '12:00')->timezone('Africa/Johannesburg')->withoutOverlapping()
            ->when(fn () => filled(config('instagram.monthly_auto_publish_from')));
        $schedule->command('marketing:instagram:publish --friday')->everyMinute()->fridays()
            ->between('08:00', '12:00')->timezone('Africa/Johannesburg')->withoutOverlapping()
            ->when(fn () => filled(config('instagram.friday_auto_publish_from')));
        $schedule->command('marketing:instagram:event-reviews')->everyMinute()->between('08:00', '08:15')
            ->timezone('Africa/Johannesburg')->withoutOverlapping();
        // Separate from the 03:02 ratings start; host ticks are :02/:07/:12 etc.
        // Capture in bounded pages overnight, then prepare on/after the first 06:00 tick.
        $schedule->command('player-plus:morning-digest')->everyMinute()->between('03:12', '08:57')
            ->timezone('Africa/Johannesburg')->withoutOverlapping();
        $schedule->command('teamsheet:sync-tennis')->hourly()->withoutOverlapping(30)->runInBackground()
            ->when(fn () => app(\App\Services\Performance\TeamSheetTennisImportService::class)->origin() !== null
                && app(\App\Services\Performance\TeamSheetTennisImportService::class)->ready());

        $schedule->command('mail:record-event-issues')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('registrations:expire-checkouts --apply')->everyMinute()->withoutOverlapping();
        $schedule->command('player-plus:expire-checkouts --apply')->everyMinute()->withoutOverlapping();
        // Process queued jobs safely on a shared server.
        // --stop-when-empty: exits as soon as the queue is empty (not a daemon).
        // --max-time=270: hard stop after 4.5 min so the process is gone before
        //                 the next 5-minute cron fires another instance.
        // withoutOverlapping(): prevents a second instance starting while one runs.
        $schedule->command('queue:work --stop-when-empty --max-time=270 --memory=128')
            ->everyMinute()
            ->withoutOverlapping();

        // Remind super-users and players of bank refunds pending > 30 days.
        $schedule->command('refunds:send-bank-reminders')
            ->dailyAt('08:00')
            ->withoutOverlapping();

        // Send event-scoped withdrawal summaries only when the previous day had withdrawals.
        $schedule->command('withdrawals:send-daily-summary')
            ->dailyAt('06:00')
            ->withoutOverlapping();

        $schedule->command('audit:seal')
            ->dailyAt('00:15')
            ->withoutOverlapping();

        $schedule->command('audit:prune --apply')
            ->dailyAt('02:30')
            ->withoutOverlapping();

        // A Masters player is only registered after verified payment. Release
        // abandoned PayFast checkouts so the invitation returns to Register.
        $schedule->command('masters:reconcile-payments --apply')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        $schedule->command('team-selection:process-deadlines --apply')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        $schedule->command('trials:send-due-reminders')->everyFiveMinutes()->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');
        $this->load(__DIR__ . '/Commands/Cleanup');
        $this->load(__DIR__ . '/Commands/Platform');
        $this->load(__DIR__ . '/Commands/Pilot');

        require base_path('routes/console.php');
    }
}
