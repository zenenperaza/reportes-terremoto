<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\{Report, SystemSetting};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TemporaryMaintenancePeriodPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-pagination-token';
            public ?string $missing = null;
            public bool $staleController = false;
            public bool $staleRuntime = false;
            public function files(): array { return $this->periodPaginationFiles(); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return !$this->staleController && parent::deploymentFileContains($file, $marker); }
            protected function periodPaginationRuntimeAvailable(): bool { return !$this->staleRuntime && parent::periodPaginationRuntimeAvailable(); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace(['only' => 'correccion-paginacion-listados', 'token' => 'test-pagination-token'], $options));
    }

    private static function commands(): array
    {
        return ['optimize:clear', 'cache:clear', 'config:cache', 'route:cache', 'view:cache'];
    }

    public function test_only_caches_run_and_repeating_preserves_maintenance_and_all_data(): void
    {
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_MODE, 'value' => '1']);
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_SCHEDULE, 'value' => '{"starts_at":"2026-12-02T16:00:00Z","message":"Aviso de prueba"}']);
        $before = SystemSetting::orderBy('key')->get()->toArray();
        for ($run = 0; $run < 2; $run++) foreach (self::commands() as $command) {
            Artisan::shouldReceive('call')->once()->with($command, [])->ordered()->andReturn(0);
        }
        Artisan::shouldReceive('output')->times(10)->andReturn('OK');
        for ($run = 0; $run < 2; $run++) {
            $this->get($this->endpoint())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertSee('CORRECCIÓN DE PAGINACIÓN DE LISTADOS:')->assertSee('No se ejecutan migraciones')
                ->assertSee('No se activa ni se cancela el mantenimiento')->assertSee('PERMISSION CACHE:')
                ->assertDontSee('MIGRATE (')->assertDontSee('DB:SEED')->assertDontSee('test-pagination-token');
        }
        $this->assertSame($before, SystemSetting::orderBy('key')->get()->toArray());
        $this->assertSame(0, Report::count());
    }

    public function test_invalid_tokens_modes_and_mixed_options_execute_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'correccion-paginacion-listados-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'correccion-paginacion-listados']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
    }

    public function test_incomplete_or_old_deployments_execute_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $controller = $this->app->make(TemporaryMaintenanceController::class);
        foreach ($controller->files() as $file) {
            $controller->missing = $file;
            $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Suba el archivo '.$file.' antes de continuar.');
        }
        $controller->missing = null;
        $controller->staleController = true;
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->staleController = false;
        $controller->staleRuntime = true;
        $this->getJson($this->endpoint())->assertStatus(422);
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
