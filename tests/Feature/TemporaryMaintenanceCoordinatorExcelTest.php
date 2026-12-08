<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TemporaryMaintenanceCoordinatorExcelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-coordinator-excel-token';
            public ?string $missing = null;
            public ?string $stale = null;
            public function files(): array { return $this->coordinatorExcelFiles(); }
            public function markers(): array { return $this->coordinatorExcelMarkers(); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return $marker !== $this->stale && parent::deploymentFileContains($file, $marker); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace(['only' => 'excel-completo-coordinadores', 'token' => 'test-coordinator-excel-token'], $options));
    }

    private static function commands(): array
    {
        return [['optimize:clear', []], ['cache:clear', []], ['migrate', ['--path' => 'database/migrations/2026_12_03_120000_enable_coordinator_excel_exports.php', '--force' => true]],
            ['config:cache', []], ['route:cache', []], ['view:cache', []]];
    }

    public function test_only_targeted_migration_and_caches_run_and_repetition_keeps_locks_and_later_revocations(): void
    {
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_MODE, 'value' => '1']);
        $settings = SystemSetting::orderBy('key')->get()->toArray();
        $role = Role::findByName('coordinator', 'web');
        $role->revokePermissionTo('exportar registros excel');
        for ($run = 0; $run < 2; $run++) foreach (self::commands() as [$command, $parameters]) {
            Artisan::shouldReceive('call')->once()->with($command, $parameters)->ordered()->andReturn(0);
        }
        Artisan::shouldReceive('output')->times(12)->andReturn('OK');
        for ($run = 0; $run < 2; $run++) {
            $this->get($this->endpoint())->assertOk()->assertSee('EXCEL COMPLETO PARA COORDINADORES:')
                ->assertSee('No se concede administrar sistema')->assertSee('No se ejecutan seeders')
                ->assertSee('PERMISSION CACHE:')->assertDontSee('DB:SEED')->assertDontSee('test-coordinator-excel-token');
        }
        $this->assertFalse($role->fresh()->hasPermissionTo('exportar registros excel'));
        $this->assertSame($settings, SystemSetting::orderBy('key')->get()->toArray());
        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_incomplete_deployment_or_missing_birth_date_blocks_commands(): void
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
        Schema::table('beneficiaries', fn ($table) => $table->dropColumn('birth_date'));
        $this->getJson($this->endpoint())->assertStatus(422);
    }

    public function test_invalid_credentials_modes_and_mixed_options_execute_nothing(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'excel-completo-coordinadores-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'excel-completo-coordinadores']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
    }

    public static function failures(): array { return array_map(fn ($stage) => [$stage], array_keys(self::commands())); }

    #[DataProvider('failures')]
    public function test_failure_stops_later_commands(int $failure): void
    {
        foreach (self::commands() as $stage => [$command, $parameters]) {
            if ($stage > $failure) break;
            Artisan::shouldReceive('call')->once()->with($command, $parameters)->ordered()->andReturn($stage === $failure ? 1 : 0);
        }
        Artisan::shouldReceive('output')->times($failure + 1)->andReturn('Controlled failure');
        $this->get($this->endpoint())->assertStatus(500)->assertSee('Proceso detenido')->assertDontSee('PERMISSION CACHE:');
    }
}
