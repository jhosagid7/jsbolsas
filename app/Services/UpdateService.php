<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class UpdateService
{
    public function runMigrations(): bool
    {
        @set_time_limit(0);
        @ini_set('max_execution_time', 0);

        Artisan::call('migrate', ['--force' => true]);

        // Verificar/recrear enlace simbólico public/storage -> storage/app/public
        try {
            $publicStorage = public_path('storage');
            $targetStorage = storage_path('app/public');

            if (!File::exists($targetStorage)) {
                File::makeDirectory($targetStorage, 0755, true, true);
            }

            $needRecreate = false;
            if (!file_exists($publicStorage)) {
                $needRecreate = true;
            } elseif (is_link($publicStorage)) {
                $linkTarget = @readlink($publicStorage);
                if (!$linkTarget || !file_exists($linkTarget)) {
                    $needRecreate = true;
                }
            }

            if ($needRecreate) {
                if (str_starts_with(PHP_OS, 'WIN')) {
                    @exec('cmd /c "rmdir /S /Q "' . $publicStorage . '""');
                    @exec('cmd /c "del /F /Q "' . $publicStorage . '""');
                    @exec('cmd /c "mklink /J "' . $publicStorage . '" "' . $targetStorage . '""');
                } else {
                    @unlink($publicStorage);
                    @symlink($targetStorage, $publicStorage);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('UpdateService storage link check warning: ' . $e->getMessage());
        }

        $versionFile = base_path('version.txt');
        if (File::exists($versionFile)) {
            $currentVersion = trim(File::get($versionFile));
            $flagFile = storage_path('framework/migrated_' . str_replace('.', '_', $currentVersion) . '.log');
            File::put($flagFile, 'Migrated on: ' . now()->toDateTimeString());
        }

        self::safeClearBootstrapCache();

        return true;
    }

    public static function safeClearBootstrapCache(): void
    {
        try {
            $cacheFiles = [
                base_path('bootstrap/cache/packages.php'),
                base_path('bootstrap/cache/services.php'),
                base_path('bootstrap/cache/config.php'),
                base_path('bootstrap/cache/routes-v7.php'),
                base_path('bootstrap/cache/events.php'),
            ];
            foreach ($cacheFiles as $f) {
                if (File::exists($f)) {
                    @unlink($f);
                }
            }

            $tmpFiles = glob(base_path('bootstrap/cache/*.tmp'));
            if ($tmpFiles) {
                foreach ($tmpFiles as $tmp) {
                    @unlink($tmp);
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            Artisan::call('route:clear');
            Artisan::call('view:clear');
            Artisan::call('optimize:clear');
        } catch (\Throwable $e) {
            Log::warning('UpdateService safeClearBootstrapCache warning: ' . $e->getMessage());
        }
    }
}
