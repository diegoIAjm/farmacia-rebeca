<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las instalaciones sembradas antes de existir «recibir_transferencias» no lo tienen, y la ruta de
 * Transferencias lo exige. Se agrega solo a los roles que lo reciben en RolePermissionSeeder.
 * En una base vacía no hace nada: los seeders lo crean.
 */
return new class extends Migration
{
    private const PERMISO = 'recibir_transferencias';

    private const ROLES = ['superadmin', 'admin_sucursal', 'cajero'];

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }
        $ahora = now();
        $permisoId = DB::table('permissions')->where('nombre', self::PERMISO)->value('id')
            ?? DB::table('permissions')->insertGetId(['nombre' => self::PERMISO, 'etiqueta' => 'Confirmar recepción de transferencias', 'modulo' => 'solicitudes', 'descripcion' => null, 'created_at' => $ahora, 'updated_at' => $ahora]);

        foreach (DB::table('roles')->whereIn('nombre', self::ROLES)->pluck('id') as $rolId) {
            if (! DB::table('role_permission')->where(['role_id' => $rolId, 'permission_id' => $permisoId])->exists()) {
                DB::table('role_permission')->insert(['role_id' => $rolId, 'permission_id' => $permisoId, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
    }

    public function down(): void
    {
        // Se conserva: quitarlo volvería a bloquear el módulo de Transferencias.
    }
};
