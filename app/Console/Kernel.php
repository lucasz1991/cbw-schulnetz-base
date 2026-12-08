<?php

namespace App\Console;

use App\Jobs\ApiUpdates\UserApiUpdate;
use App\Models\User;
use App\Services\ApiUvs\VerifiedTutorLinks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;


class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('course-ratings:dispatch-mail')->weeklyOn(1, '06:00')->timezone('Europe/Berlin')->withoutOverlapping();

        $schedule->command('coaching:notify')->everyFiveMinutes()->withoutOverlapping()->when(fn () => \App\Services\Coaching\Access::available());
        $schedule->command('coaching:sync')->everyTenMinutes()->withoutOverlapping()->when(fn () => \App\Services\Coaching\Access::available());

        $schedule->command('activity:clean-old')
            ->dailyAt('02:00');

        $schedule->command('reportbooks:dispatch-missing-reminders')
            ->weeklyOn(1, '10:30')->withoutOverlapping();

        $schedule->command('reportbooks:process-location-approvals')
            ->everyMinute()->withoutOverlapping();

        $schedule->command('courses:dispatch-lecturer-reminders')
            ->dailyAt('09:30')->withoutOverlapping();

        $schedule->call(function (): void {
            $anchors = array_values(VerifiedTutorLinks::configured());
            User::query()->where('role', 'tutor')->where('status', true)
                ->whereHas('persons', fn ($query) => $query->where('role', 'tutor')->whereIn('person_id', $anchors))
                ->eachById(fn (User $user) => UserApiUpdate::dispatch($user->id));
        })->name('uvs-verified-tutor-links')->hourly()->withoutOverlapping()
            ->when(fn () => VerifiedTutorLinks::configured() !== []);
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
