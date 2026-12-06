<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Solo el superadmin inicial: el resto de usuarios se crean desde Administración → Usuarios.
        DB::table('users')->insert([
            'nombre' => 'Superadmin',
            'username' => 'superadmin',
            'email' => null,
            'password' => Hash::make('admin123'),
            'role_id' => DB::table('roles')->where('nombre', 'superadmin')->value('id'),
            'sucursal_id' => null,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
