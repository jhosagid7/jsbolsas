<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class UpdateService
{
    public const RESILIENT_MIGRATION_MIN_PREFIX = '2026_10_21_000001';

    public function runMigrations(): bool
    {
        @set_time_limit(0);
        @ini_set('max_execution_time', 0);

        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (\Throwable $e) {
            Log::warning('UpdateService full migrate stopped (falling back to pending factory migrations): ' . $e->getMessage());
            $this->runPendingFactoryMigrations();
        }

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

        $this->markVersionMigrated();

        self::safeClearBootstrapCache();

        return true;
    }

    /**
     * Run pending factory migrations (>= 2026_10_21_000001) individually so legacy
     * pre-existing tables from earlier JSPOS imports cannot block newer migrations.
     *
     * @return array<int, string>
     */
    public function runPendingFactoryMigrations(): array
    {
        $migrationsDir = database_path('migrations');
        if (!File::isDirectory($migrationsDir)) {
            return [];
        }

        $ran = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        $filenames = [];
        foreach (File::files($migrationsDir) as $file) {
            if ($file->getExtension() === 'php') {
                $filenames[] = $file->getFilename();
            }
        }
        sort($filenames);

        $applied = [];
        foreach ($filenames as $filename) {
            $migrationName = pathinfo($filename, PATHINFO_FILENAME);
            if ($migrationName < self::RESILIENT_MIGRATION_MIN_PREFIX) {
                continue;
            }
            if (in_array($migrationName, $ran, true)) {
                continue;
            }

            Artisan::call('migrate', [
                '--path'  => 'database/migrations/' . $filename,
                '--force' => true,
            ]);
            $applied[] = $migrationName;
        }

        return $applied;
    }

    public function markVersionMigrated(): void
    {
        $versionFile = base_path('version.txt');
        if (File::exists($versionFile)) {
            $currentVersion = trim(File::get($versionFile));
            $flagFile = storage_path('framework/migrated_' . str_replace('.', '_', $currentVersion) . '.log');
            File::put($flagFile, 'Migrated on: ' . now()->toDateTimeString());
        }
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
