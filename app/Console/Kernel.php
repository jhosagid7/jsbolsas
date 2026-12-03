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
        // Sincronización automática periódica bidireccional con el VPS en nodos satélites locales
        if (\App\Services\CloudSyncService::isEnabled()) {
            $event = $schedule->command('cloud:sync --direction=both')
                ->everyMinute()
                ->withoutOverlapping();

            // En Windows, runInBackground() lanza `start /b cmd` abriendo consolas visibles cada minuto
            if (PHP_OS_FAMILY !== 'Windows') {
                $event->runInBackground();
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
