<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['exportar registros excel', 'exportar informes por servicios excel', 'exportar buzon',
            'solo ver registros', 'ver detalle de registros', 'ver informes por servicios', 'ver buzon'];
        $permissions = collect($names)->map(fn ($name) => Permission::findOrCreate($name, 'web'));
        Role::findOrCreate('coordinator', 'web')->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep grants that may have existed before this release or been managed since.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
