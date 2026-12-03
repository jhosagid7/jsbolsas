<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use Illuminate\Support\Facades\Process;

class SystemUpdateWebTest extends TestCase
{
    public function test_guest_cannot_trigger_system_update()
    {
        $response = $this->postJson('/sistema/actualizar');
        $response->assertStatus(401);
    }

    public function test_regular_operator_or_admin_cannot_trigger_system_update()
    {
        $operator = User::factory()->create(['role' => 'operator']);
        $this->actingAs($operator);

        $response = $this->postJson('/sistema/actualizar');
        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_superadmin_can_trigger_system_update()
    {
        $superadmin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($superadmin);

        // Fake all shell process calls to avoid executing actual git/artisan during testing
        Process::fake([
            '*fetch origin main*' => Process::result(output: 'Fetching main', exitCode: 0),
            '*reset --hard origin/main*' => Process::result(output: 'HEAD is now at c24d775f', exitCode: 0),
            '*migrate --force*' => Process::result(output: 'Nothing to migrate', exitCode: 0),
            '*optimize:clear*' => Process::result(output: 'Caches cleared', exitCode: 0),
            '*view:cache*' => Process::result(output: 'Views cached', exitCode: 0),
        ]);

        $response = $this->postJson('/sistema/actualizar');
        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'message', 'logs']);
    }

    public function test_resolve_php_binary_rejects_apache_httpd_and_finds_real_php_cli(): void
    {
        $controller = new \App\Http\Controllers\BagFactoryWebController();

        $this->assertFalse($controller->isValidPhpCliBinary(null));
        $this->assertFalse($controller->isValidPhpCliBinary(''));
        $this->assertFalse($controller->isValidPhpCliBinary('C:\laragon\bin\apache\httpd-2.4.54-win64-VS16\bin\httpd.exe'));
        $this->assertFalse($controller->isValidPhpCliBinary('/usr/sbin/apache2'));
        $this->assertFalse($controller->isValidPhpCliBinary('/usr/sbin/nginx'));
        $this->assertFalse($controller->isValidPhpCliBinary('/usr/sbin/php-fpm'));
        $this->assertFalse($controller->isValidPhpCliBinary('C:\laragon\bin\php\php-8.2\php-cgi.exe'));

        $this->assertTrue($controller->isValidPhpCliBinary('C:\laragon\bin\php\php-8.2.9-Win32-vs16-x64\php.exe'));
        $this->assertTrue($controller->isValidPhpCliBinary('/usr/bin/php'));
        $this->assertTrue($controller->isValidPhpCliBinary('/usr/bin/php8.2'));

        $resolved = $controller->resolvePhpBinaryPath(
            'C:\laragon\bin\apache\httpd-2.4.54-win64-VS16\bin\httpd.exe',
            ''
        );

        $this->assertFalse(str_contains(strtolower($resolved), 'httpd'));
        $this->assertFalse(str_contains(strtolower($resolved), 'apache'));
        $this->assertTrue($controller->isValidPhpCliBinary($resolved));

        $defaultResolved = $controller->resolvePhpBinaryPath();
        $this->assertTrue($controller->isValidPhpCliBinary($defaultResolved));
    }

    public function test_write_hidden_scheduler_vbs_generates_invisible_wscript_launcher(): void
    {
        $controller = new \App\Http\Controllers\BagFactoryWebController();
        $tempVbs = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jsbolsas_test_scheduler_' . uniqid('', true) . '.vbs';

        try {
            $writtenPath = $controller->writeHiddenSchedulerVbs(
                $tempVbs,
                'C:\laragon\bin\php\php-8.2.9-Win32-vs16-x64\php.exe',
                'C:\laragon\www\jsbolsas'
            );

            $this->assertSame($tempVbs, $writtenPath);
            $this->assertFileExists($tempVbs);

            $raw = file_get_contents($tempVbs);
            $this->assertIsString($raw);
            $this->assertFalse(str_starts_with($raw, "\xEF\xBB\xBF"), 'El archivo VBS no debe tener BOM UTF-8.');
            $this->assertStringContainsString("\r\n", $raw);
            $this->assertStringContainsString('Set WshShell = CreateObject("WScript.Shell")', $raw);
            $this->assertStringContainsString('WshShell.CurrentDirectory = "C:\laragon\www\jsbolsas"', $raw);
            $this->assertStringContainsString(
                'WshShell.Run """C:\laragon\bin\php\php-8.2.9-Win32-vs16-x64\php.exe"" artisan schedule:run", 0, False',
                $raw
            );
        } finally {
            @unlink($tempVbs);
        }
    }

    public function test_console_schedule_disables_run_in_background_on_windows(): void
    {
        config([
            'services.cloud_sync.url' => 'https://bolsas.example.test',
            'services.cloud_sync.token' => 'test-sync-token',
            'services.cloud_sync.node_role' => 'local',
        ]);

        $schedule = new \Illuminate\Console\Scheduling\Schedule();
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $method = new \ReflectionMethod($kernel, 'schedule');
        $method->setAccessible(true);
        $method->invoke($kernel, $schedule);

        $syncEvents = array_values(array_filter(
            $schedule->events(),
            fn ($event) => str_contains((string) $event->command, 'cloud:sync --direction=both')
        ));

        $this->assertCount(1, $syncEvents);
        $this->assertTrue($syncEvents[0]->withoutOverlapping);
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertFalse($syncEvents[0]->runInBackground);
        } else {
            $this->assertTrue($syncEvents[0]->runInBackground);
        }
    }
}
