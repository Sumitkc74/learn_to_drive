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
        $schedule->command('schools:send-reminders')->hourly()->withoutOverlapping();
        // One-click demo accounts are throwaway: prune after a week.
        $schedule->call(fn () => \App\Models\User::where('is_demo', true)->where('created_at', '<', now()->subDays(7))->delete())
            ->dailyAt('02:40')->timezone('Asia/Kathmandu')->name('prune-demo-users')->withoutOverlapping();
        $schedule->command('content:check-revisions')->dailyAt('03:00')->timezone('Asia/Kathmandu')->withoutOverlapping();
        $schedule->command('links:check')->weeklyOn(0, '03:30')->timezone('Asia/Kathmandu')->withoutOverlapping();
        // 15-minute jobs, staggered so they never poll the 1 GB DB together.
        $schedule->command('content:recover-screening')->cron('0,15,30,45 * * * *')->withoutOverlapping();
        $schedule->command('notices:archive-old')->dailyAt('02:20')->timezone('Asia/Kathmandu')->withoutOverlapping();
        $schedule->command('lessons:mark-completed')->dailyAt('02:30')->timezone('Asia/Kathmandu')->withoutOverlapping();
        $schedule->command('packages:mark-completed')->dailyAt('02:35')->timezone('Asia/Kathmandu')->withoutOverlapping();
        $schedule->command('lessons:generate-recurring')->dailyAt('02:10')->timezone('Asia/Kathmandu')->withoutOverlapping();
        $schedule->command('waitlist:advance-expired-holds')->hourly()->withoutOverlapping();
        $schedule->command('practice:finalize-expired-mocks')->cron('5,20,35,50 * * * *')->withoutOverlapping();
        $schedule->command('notices:dispatch-due-notifications')->cron('10,25,40,55 * * * *')->withoutOverlapping();
        $schedule->command('schools:expire-enrollments')->dailyAt('02:45')->timezone('Asia/Kathmandu')->name('expire-school-enrollments')->withoutOverlapping();
        $schedule->command('payments:expire-pending')->hourly()->withoutOverlapping();
        // Privacy retention: expired tokens/sessions and old operational
        // logs only (see config/retention.php); never money or audit rows.
        $schedule->command('privacy:prune-retention')->dailyAt('02:50')->timezone('Asia/Kathmandu')->name('prune-retention')->withoutOverlapping();
        // Sunday 22:45 Nepal = Sunday 09:00 Pacific: before the 10:00-24:00
        // Pacific keep-alive window, late-evening Nepal, so the dump does
        // not compete with keep-alive traffic on the 1 GB database.
        // Day/time/timezone constants are shared with the admin
        // Backups page (BackupSchedule) so its last/next/overdue
        // status always describes this exact schedule.
        $schedule->command('backup:r2')
            ->weeklyOn(\App\Services\BackupSchedule::DAY, \App\Services\BackupSchedule::TIME)
            ->timezone(\App\Services\BackupSchedule::TIMEZONE)->withoutOverlapping();
        // Daily overdue check + catch-up: weeklyOn has no catch-up,
        // so a missed or failed Sunday run would otherwise wait a
        // week. This runs the missed backup immediately (at most
        // once per BACKUP_CATCH_UP_MIN_INTERVAL_HOURS) and emails
        // the seed admin either way.
        $schedule->command('backup:check-overdue')->dailyAt('03:10')->timezone('Asia/Kathmandu')->withoutOverlapping();
        if (\Illuminate\Support\Facades\Schema::hasTable('scraping_sources')) {
            foreach(app(\App\Services\ScrapingSourceSettings::class)->all() as $key=>$source) {
                if (!$source['enabled']) continue;
                $command=$key==='government-notices' ? 'notices:fetch-government' : 'content:fetch-official --source='.$key;
                $schedule->command($command)->dailyAt($source['daily_time'])->timezone('Asia/Kathmandu')->withoutOverlapping();
            }
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
