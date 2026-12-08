<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CoordinatorExcelAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['exportar registros excel', 'exportar informes por servicios excel', 'exportar buzon',
        'solo ver registros', 'ver detalle de registros', 'ver informes por servicios', 'ver buzon'];

    public function test_coordinators_can_download_every_excel_without_becoming_administrators(): void
    {
        $user = User::factory()->create(['role' => 'coordinator']);
        $this->actingAs($user);
        foreach (self::PERMISSIONS as $name) $this->assertTrue($user->can($name), $name);
        $this->assertFalse($user->isAdministrator());
        $this->assertTrue($user->canExportBeneficiaryPersonalData());
        foreach (['beneficiaries.export', 'general-reports.export', 'indicator-reports.export'] as $route) {
            $this->get(route($route))->assertOk()->assertDownload();
        }
        foreach (['resumen', 'agrupado', 'beneficiario', 'servicio'] as $view) {
            $this->get(route('servicios-programados.export', ['vista' => $view]))->assertOk()->assertDownload();
        }
        $response = $this->getJson(route('reports.index', ['draw' => 0, 'export_type' => 'excel']))->assertOk();
        $payload = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains('full_name', array_column($payload['export_columns'], 'key'));
        $this->assertContains('national_id', array_column($payload['export_columns'], 'key'));
        $this->getJson(route('buzon.index', ['draw' => 0, 'export_type' => 'excel']))->assertOk()->assertJsonCount(21, 'export_columns');
        $this->get(route('system-maintenance.index'))->assertForbidden();
        $this->get(route('reports.export'))->assertForbidden(); // Legacy CSV is not part of this Excel change.
    }

    public function test_export_permission_revocations_are_enforced_on_each_endpoint(): void
    {
        $role = Role::findByName('coordinator', 'web');
        $role->revokePermissionTo(['exportar registros excel', 'exportar informes por servicios excel', 'exportar buzon']);
        $user = User::factory()->create(['role' => 'coordinator']);
        $this->actingAs($user);
        foreach (['beneficiaries.export', 'general-reports.export', 'indicator-reports.export', 'servicios-programados.export'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        $this->getJson(route('reports.index', ['draw' => 0, 'export_type' => 'excel']))->assertForbidden();
        $this->getJson(route('buzon.index', ['draw' => 0, 'export_type' => 'excel']))->assertForbidden();
        $this->assertFalse($user->canExportBeneficiaryPersonalData());
    }

    public function test_targeted_migration_adds_only_read_and_excel_permissions_and_never_restores_later_revocations(): void
    {
        $role = Role::findByName('coordinator', 'web');
        $role->revokePermissionTo(self::PERMISSIONS);
        $before = $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
        $reporter = Role::findByName('reporter', 'web')->permissions()->pluck('name')->sort()->values()->all();
        $admin = Role::findByName('admin', 'web')->permissions()->pluck('name')->sort()->values()->all();
        $path = 'database/migrations/2026_12_03_120000_enable_coordinator_excel_exports.php';
        DB::table('migrations')->where('migration', basename($path, '.php'))->delete();
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]));
        $after = $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
        $this->assertEqualsCanonicalizing(self::PERMISSIONS, array_values(array_diff($after, $before)));
        $this->assertSame($before, array_values(array_diff($after, self::PERMISSIONS)));
        $this->assertSame($reporter, Role::findByName('reporter', 'web')->permissions()->pluck('name')->sort()->values()->all());
        $this->assertSame($admin, Role::findByName('admin', 'web')->permissions()->pluck('name')->sort()->values()->all());
        $role->revokePermissionTo(self::PERMISSIONS);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]));
        foreach (self::PERMISSIONS as $name) $this->assertFalse($role->fresh()->hasPermissionTo($name));
    }
}
