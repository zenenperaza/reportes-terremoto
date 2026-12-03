<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TemporaryMaintenanceBuzonFullExportTest extends TestCase
{
    use RefreshDatabase;
    private const MIGRATION = 'database/migrations/2026_12_02_120000_grant_buzon_export_to_coordinators.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-buzon-export-token';
            public ?string $missing = null;
            public ?string $stale = null;
            public function files(): array { return $this->buzonFullExportFiles(); }
            public function markers(): array { return $this->buzonFullExportMarkers(); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return $marker !== $this->stale && parent::deploymentFileContains($file, $marker); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace(['only' => 'buzon-exportacion-completa', 'token' => 'test-buzon-export-token'], $options));
    }

    private static function commands(): array
    {
        return [['optimize:clear', []], ['cache:clear', []], ['migrate', ['--path' => self::MIGRATION, '--force' => true]],
            ['config:cache', []], ['route:cache', []], ['view:cache', []]];
    }

    public function test_only_targeted_permission_migration_and_caches_run_without_resetting_revoked_permissions(): void
    {
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_MODE, 'value' => '1']);
        $settings = SystemSetting::orderBy('key')->get()->toArray();
        $role = Role::findByName('coordinator', 'web');
        $role->revokePermissionTo('exportar buzon');
        for ($run = 0; $run < 2; $run++) foreach (self::commands() as [$command, $parameters]) {
            Artisan::shouldReceive('call')->once()->with($command, $parameters)->ordered()->andReturn(0);
        }
        Artisan::shouldReceive('output')->times(12)->andReturn('OK');
        for ($run = 0; $run < 2; $run++) {
            $this->get($this->endpoint())->assertOk()->assertSee('EXPORTACIÓN COMPLETA DEL BUZÓN Y COORDINADORES:')
                ->assertSee('ver buzon y exportar buzon')->assertSee('PDF conserva su formato resumido')
                ->assertSee('No se ejecutan seeders')->assertDontSee('test-buzon-export-token')->assertDontSee('DB:SEED');
        }
        $this->assertFalse($role->fresh()->hasPermissionTo('exportar buzon'));
        $this->assertSame($settings, SystemSetting::orderBy('key')->get()->toArray());
        $this->assertDatabaseCount('buzon_entries', 0);
    }

    public function test_missing_or_old_files_and_missing_previous_structure_run_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $controller = $this->app->make(TemporaryMaintenanceController::class);
        foreach ($controller->files() as $file) {
            $controller->missing = $file;
            $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Suba el archivo '.$file.' antes de continuar.');
        }
        $controller->missing = null;
        foreach ($controller->markers() as $file => $markers) foreach ($markers as $marker) {
            $controller->stale = $marker;
            $this->getJson($this->endpoint())->assertStatus(422);
        }
        $controller->stale = null;
        Schema::table('buzon_entries', fn ($table) => $table->dropColumn('phone'));
        $this->getJson($this->endpoint())->assertStatus(422);
    }

    public function test_invalid_credentials_modes_and_combined_options_run_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'buzon-exportacion-completa-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'buzon-exportacion-completa']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
    }

    public static function failures(): array { return array_map(fn ($stage) => [$stage], array_keys(self::commands())); }

    #[DataProvider('failures')]
    public function test_command_failure_stops_remaining_steps(int $failure): void
    {
        foreach (self::commands() as $stage => [$command, $parameters]) {
            if ($stage > $failure) break;
            Artisan::shouldReceive('call')->once()->with($command, $parameters)->ordered()->andReturn($stage === $failure ? 1 : 0);
        }
        Artisan::shouldReceive('output')->times($failure + 1)->andReturn('Controlled failure');
        $this->get($this->endpoint())->assertStatus(500)->assertSee('Proceso detenido')->assertDontSee('PERMISSION CACHE:');
    }
}
