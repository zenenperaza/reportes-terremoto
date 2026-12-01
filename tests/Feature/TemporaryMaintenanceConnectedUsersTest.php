<?php

namespace Tests\Feature;

use App\Http\Controllers\TemporaryMaintenanceController;
use App\Models\{SystemSetting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TemporaryMaintenanceConnectedUsersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(TemporaryMaintenanceController::class, new class extends TemporaryMaintenanceController {
            public string $token = 'test-connected-users-token';
            public ?string $missing = null;
            public ?string $stale = null;
            public bool $runtimeAvailable = true;
            public function files(): array { return $this->connectedUsersFiles(); }
            public function markers(): array { return $this->connectedUsersMarkers(); }
            protected function maintenanceToken(): string { return $this->token; }
            protected function deploymentFileExists(string $file): bool { return $file !== $this->missing && parent::deploymentFileExists($file); }
            protected function deploymentFileContains(string $file, string $marker): bool { return $marker !== $this->stale && parent::deploymentFileContains($file, $marker); }
            protected function connectedUsersRuntimeAvailable(): bool { return $this->runtimeAvailable && parent::connectedUsersRuntimeAvailable(); }
        });
    }

    private function endpoint(array $options = []): string
    {
        return '/ejecutar-migraciones-temp?'.http_build_query(array_replace(['only' => 'usuarios-conectados', 'token' => 'test-connected-users-token'], $options));
    }

    private static function commands(): array
    {
        return ['optimize:clear', 'cache:clear', 'config:cache', 'route:cache', 'view:cache'];
    }

    public function test_only_caches_run_and_repetition_preserves_locks_presences_and_permissions(): void
    {
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_MODE, 'value' => '1']);
        SystemSetting::create(['key' => SystemSetting::MAINTENANCE_SCHEDULE, 'value' => '{"starts_at":"2026-12-02T16:00:00Z","message":"Aviso de prueba"}']);
        $user = User::factory()->create(['role' => 'admin']);
        DB::table('user_presences')->insert(['session_hash' => hash('sha256', 'old-test-session'), 'user_id' => $user->id, 'last_seen_at' => now()->subDays(2)]);
        $settings = SystemSetting::orderBy('key')->get()->toArray();
        $presences = DB::table('user_presences')->get()->toJson();
        $tables = ['reports', 'beneficiaries', 'buzon_entries', 'users', 'permissions', 'model_has_permissions', 'role_has_permissions'];
        $counts = array_map(fn ($table) => DB::table($table)->count(), $tables);
        for ($run = 0; $run < 2; $run++) foreach (self::commands() as $command) {
            Artisan::shouldReceive('call')->once()->with($command, [])->ordered()->andReturn(0);
        }
        Artisan::shouldReceive('output')->times(10)->andReturn('OK');
        for ($run = 0; $run < 2; $run++) {
            $this->get($this->endpoint())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertSee('USUARIOS CONECTADOS EN MANTENIMIENTO:')->assertSee('Undefined variable $connectedUserList')
                ->assertSee('Solo los administradores')->assertSee('No se ejecutan migraciones')
                ->assertSee('No se activa ni se cancela el mantenimiento')->assertSee('PERMISSION CACHE:')
                ->assertDontSee('MIGRATE (')->assertDontSee('DB:SEED')->assertDontSee('BACKUP:AUTOMATIC')
                ->assertDontSee('test-connected-users-token')->assertDontSee($user->email);
        }
        $this->assertSame($settings, SystemSetting::orderBy('key')->get()->toArray());
        $this->assertSame($presences, DB::table('user_presences')->get()->toJson());
        $this->assertSame($counts, array_map(fn ($table) => DB::table($table)->count(), $tables));
    }

    public function test_bad_credentials_invalid_modes_and_mixed_options_run_no_commands(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->get($this->endpoint(['token' => 'wrong']))->assertForbidden();
        $this->get($this->endpoint(['token' => null]))->assertForbidden();
        $this->get($this->endpoint(['only' => 'usuarios-conectados-typo']))->assertStatus(422);
        $this->get($this->endpoint(['only' => null, 'nly' => 'usuarios-conectados']))->assertStatus(422);
        foreach (['only_cache', 'import_excel', 'apply', 'decisions'] as $key) foreach (['', '0', '1'] as $value) {
            $this->get($this->endpoint([$key => $value]))->assertStatus(422);
        }
        $this->app->make(TemporaryMaintenanceController::class)->token = '';
        $this->get($this->endpoint())->assertStatus(503);
    }

    public function test_missing_or_outdated_files_and_missing_presence_structure_block_all_commands(): void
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
            $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Suba '.$file.' actualizado: falta sincronizar la lista de usuarios conectados. No se ejecutaron comandos.');
        }
        $controller->stale = null;
        $controller->runtimeAvailable = false;
        $this->getJson($this->endpoint())->assertStatus(422);
        $controller->runtimeAvailable = true;
        Schema::rename('user_presences', 'unavailable_user_presences');
        $this->getJson($this->endpoint())->assertStatus(422)->assertJsonPath('message', 'Este modo requiere UserPresence actualizado y la estructura de presencia ya instalada. No se ejecutaron comandos ni migraciones.');
    }

    public static function failures(): array
    {
        return array_map(fn ($stage) => [$stage], array_keys(self::commands()));
    }

    #[DataProvider('failures')]
    public function test_command_failures_stop_the_rest_of_the_process(int $failure): void
    {
        foreach (self::commands() as $stage => $command) {
            if ($stage > $failure) break;
            Artisan::shouldReceive('call')->once()->with($command, [])->ordered()->andReturn($stage === $failure ? 1 : 0);
        }
        Artisan::shouldReceive('output')->times($failure + 1)->andReturn('Controlled failure');
        $this->get($this->endpoint())->assertStatus(500)->assertSee('Proceso detenido')->assertDontSee('PERMISSION CACHE:');
    }
}
