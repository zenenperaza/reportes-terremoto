<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TemporaryMaintenanceListNumberExcelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-list-number-token';
            public ?string $missing = null;
            public ?string $staleFile = null;
            public ?string $staleMarker = null;
            public bool $runtimeAvailable = true;
            public bool $paginationAvailable = true;
            public function files(): array { return $this->listNumberExcelFiles(); }
            public function markers(): array { return $this->listNumberExcelMarkers(); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return $file !== $this->staleFile && $marker !== $this->staleMarker && parent::deploymentFileContains($file, $marker); }
            protected function listNumberExcelRuntimeAvailable(): bool { return $this->runtimeAvailable && parent::listNumberExcelRuntimeAvailable(); }
            protected function periodPaginationRuntimeAvailable(): bool { return $this->paginationAvailable && parent::periodPaginationRuntimeAvailable(); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace(['only' => 'excel-beneficiarios-listado', 'token' => 'test-list-number-token'], $options));
    }

    private static function commands(): array
    {
        return ['optimize:clear', 'cache:clear', 'config:cache', 'route:cache', 'view:cache'];
    }

    public function test_only_caches_run_and_repeating_preserves_settings_records_and_permissions(): void
    {
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_MODE, 'value' => '1']);
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_SCHEDULE, 'value' => '{"starts_at":"2026-12-02T16:00:00Z","message":"Aviso de prueba"}']);
        $settings = SystemSetting::orderBy('key')->get()->toArray();
        $tables = ['reports', 'beneficiaries', 'buzon_entries', 'buzon_lists', 'reporting_periods', 'permissions', 'role_has_permissions', 'model_has_permissions'];
        $counts = array_map(fn ($table) => DB::table($table)->count(), $tables);
        for ($run = 0; $run < 2; $run++) foreach (self::commands() as $command) {
            Artisan::shouldReceive('call')->once()->with($command, [])->ordered()->andReturn(0);
        }
        Artisan::shouldReceive('output')->times(10)->andReturn('OK');
        for ($run = 0; $run < 2; $run++) {
            $this->get($this->endpoint())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertSee('EXCEL DE BENEFICIARIOS CON NÚMERO DE LISTADO Y PAGINACIÓN:')
                ->assertSee('antes de los tres códigos geográficos')->assertSee('Los datos personales siguen limitados a administradores.')
                ->assertSee('No se ejecutan migraciones')->assertSee('No se activa ni se cancela el mantenimiento')
                ->assertSee('PERMISSION CACHE:')->assertDontSee('MIGRATE (')->assertDontSee('DB:SEED')
                ->assertDontSee('BACKUP:AUTOMATIC')->assertDontSee('test-list-number-token');
        }
        $this->assertSame($settings, SystemSetting::orderBy('key')->get()->toArray());
        $this->assertSame($counts, array_map(fn ($table) => DB::table($table)->count(), $tables));
    }

    public function test_bad_credentials_typo_and_mixed_options_execute_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'excel-beneficiarios-listado-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'excel-beneficiarios-listado']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
    }

    public function test_incomplete_old_or_incompatible_deployments_execute_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $controller = $this->app->make(TemporaryMaintenanceController::class);
        foreach ($controller->files() as $file) {
            $controller->missing = $file;
            $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Suba el archivo '.$file.' antes de continuar.');
        }
        $controller->missing = null;
        $controller->staleFile = 'app/Http/Controllers/ReportController.php';
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->staleFile = null;
        foreach ($controller->markers() as $file => $markers) foreach ($markers as $marker) {
            $controller->staleMarker = $marker;
            $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Suba '.$file.' actualizado: falta la columna Número de listado y su vínculo con el listado original.');
        }
        $controller->staleMarker = null;
        $controller->paginationAvailable = false;
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->paginationAvailable = true;
        $controller->runtimeAvailable = false;
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->runtimeAvailable = true;
        Schema::table('beneficiaries', fn ($table) => $table->dropColumn('birth_date'));
        $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Este modo requiere PhpSpreadsheet y la estructura de beneficiarios con report_id y birth_date ya instalada. No se ejecutaron comandos.');
    }

    public static function failures(): array
    {
        return array_map(fn ($stage) => [$stage], array_keys(self::commands()));
    }

    #[DataProvider('failures')]
    public function test_command_failure_stops_following_commands(int $failure): void
    {
        foreach (self::commands() as $stage => $command) {
            if ($stage > $failure) break;
            Artisan::shouldReceive('call')->once()->with($command, [])->ordered()->andReturn($stage === $failure ? 1 : 0);
        }
        Artisan::shouldReceive('output')->times($failure + 1)->andReturn('Controlled failure');
        $this->get($this->endpoint())->assertStatus(500)->assertSee('Proceso detenido')->assertDontSee('PERMISSION CACHE:');
    }
}
