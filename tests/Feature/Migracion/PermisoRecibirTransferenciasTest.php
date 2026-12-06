<?php

namespace Tests\Feature\Migracion;

use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PermisoRecibirTransferenciasTest extends TestCase
{
    use RefreshDatabase;

    public function test_agrega_el_permiso_faltante_solo_a_los_roles_autorizados_sin_duplicar(): void
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $permisoId = DB::table('permissions')->where('nombre', 'recibir_transferencias')->value('id');
        DB::table('role_permission')->where('permission_id', $permisoId)->delete();
        DB::table('permissions')->where('id', $permisoId)->delete();
        $migracion = require database_path('migrations/2026_12_01_000002_agregar_permiso_recibir_transferencias.php');

        $migracion->up();
        $migracion->up();

        $roles = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->join('roles', 'roles.id', '=', 'role_permission.role_id')
            ->where('permissions.nombre', 'recibir_transferencias')
            ->orderBy('roles.nombre')->pluck('roles.nombre')->all();
        $this->assertSame(['admin_sucursal', 'cajero', 'superadmin'], $roles);
        $this->assertSame(1, DB::table('permissions')->where('nombre', 'recibir_transferencias')->count());
    }
}
