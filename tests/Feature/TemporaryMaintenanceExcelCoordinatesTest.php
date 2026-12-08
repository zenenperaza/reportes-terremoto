<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, Http, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TemporaryMaintenanceExcelCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-excel-coordinates-token';
            public ?string $missing = null;
            public ?string $stale = null;
            public bool $geographyAvailable = true;
            public function files(): array { return array_merge($this->coordinatorExcelFiles(), array_keys($this->laGuairaCoordinatesMarkers())); }
            public function markers(): array { return array_merge($this->coordinatorExcelMarkers(), $this->laGuairaCoordinatesMarkers()); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return $marker !== $this->stale && parent::deploymentFileContains($file, $marker); }
            protected function laGuairaCoordinatesRuntimeAvailable(): bool { return $this->geographyAvailable && parent::laGuairaCoordinatesRuntimeAvailable(); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace([
            'only' => 'excel-coordinadores-coordenadas', 'token' => 'test-excel-coordinates-token',
        ], $options));
    }

    private static function commands(): array
    {
        return [['optimize:clear', []], ['cache:clear', []],
            ['migrate', ['--path' => 'database/migrations/2026_12_03_120000_enable_coordinator_excel_exports.php', '--force' => true]],
            ['config:cache', []], ['route:cache', []], ['view:cache', []]];
    }

    public function test_only_excel_migration_and_caches_run_without_changing_locks_data_or_later_revocations(): void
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
            $this->get($this->endpoint())->assertOk()->assertSee('EXCEL PARA COORDINADORES Y COORDENADAS LA GUAIRA/VARGAS:')
                ->assertSee('No se concede administrar sistema')->assertSee('No se ejecutan seeders')
                ->assertSee('Se sigue validando el municipio')->assertSee('PERMISSION CACHE:')
                ->assertDontSee('DB:SEED')->assertDontSee('test-excel-coordinates-token');
        }
        Http::assertNothingSent();
        $this->assertFalse($role->fresh()->hasPermissionTo('exportar registros excel'));
        $this->assertSame($settings, SystemSetting::orderBy('key')->get()->toArray());
        foreach (['beneficiaries', 'reports', 'buzon_entries', 'buzon_lists', 'place_names'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_missing_or_stale_files_runtime_and_schema_block_all_commands(): void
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
        $controller->geographyAvailable = false;
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->geographyAvailable = true;
        Schema::table('beneficiaries', fn ($table) => $table->dropColumn('birth_date'));
        $this->getJson($this->endpoint())->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_invalid_credentials_modes_and_mixed_options_execute_nothing(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'excel-coordinadores-coordenadas-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'excel-coordinadores-coordenadas']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
        Http::assertNothingSent();
    }

    public static function failures(): array
    {
        return array_map(fn ($stage) => [$stage], array_keys(self::commands()));
    }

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
