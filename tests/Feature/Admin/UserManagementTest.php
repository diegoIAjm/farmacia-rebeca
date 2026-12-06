<?php

namespace Tests\Feature\Admin;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Role $superadminRole;

    private Role $adminRole;

    private Role $cajeroRole;

    private Role $farmaceuticoRole;

    private Sucursal $sucursalA;

    private Sucursal $sucursalB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superadminRole = Role::factory()->superadmin()->create();
        $this->adminRole = Role::factory()->adminSucursal()->create();
        $this->cajeroRole = Role::factory()->cajero()->create();
        $this->farmaceuticoRole = Role::factory()->farmaceutico()->create();

        $this->sucursalA = Sucursal::factory()->create(['nombre' => 'Sucursal Central', 'activa' => true]);
        $this->sucursalB = Sucursal::factory()->create(['nombre' => 'Sucursal Norte', 'activa' => true]);

        // Crear permisos
        $permisos = [
            'ver_usuarios',
            'crear_usuarios',
            'editar_usuarios',
            'eliminar_usuarios',
        ];

        foreach ($permisos as $nombre) {
            $permiso = Permission::create([
                'nombre' => $nombre,
                'etiqueta' => ucfirst(str_replace('_', ' ', $nombre)),
                'modulo' => 'usuarios',
            ]);

            // Asignar al rol admin_sucursal
            $this->adminRole->permissions()->attach($permiso->id);
        }
    }

    public function test_guest_cannot_access_usuarios_index(): void
    {
        $response = $this->get('/admin/usuarios');

        $response->assertRedirect('/login');
    }

    public function test_user_without_ver_usuarios_permission_is_forbidden(): void
    {
        $cajero = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $response = $this->actingAs($cajero)->get('/admin/usuarios');

        $response->assertForbidden();
    }

    public function test_superadmin_can_access_index_and_sees_all_users(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        User::factory()->create(['sucursal_id' => $this->sucursalA->id, 'role_id' => $this->cajeroRole->id]);
        User::factory()->create(['sucursal_id' => $this->sucursalB->id, 'role_id' => $this->cajeroRole->id]);

        $response = $this->actingAs($superadmin)->get('/admin/usuarios');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Admin/Usuarios')
            ->has('usuarios.data', 3)
            ->has('roles')
            ->has('sucursales')
        );
    }

    public function test_admin_sucursal_only_sees_users_of_own_sucursal(): void
    {
        $admin = User::factory()->create([
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        User::factory()->create(['sucursal_id' => $this->sucursalA->id, 'role_id' => $this->cajeroRole->id]);
        User::factory()->create(['sucursal_id' => $this->sucursalB->id, 'role_id' => $this->cajeroRole->id]);

        $response = $this->actingAs($admin)->get('/admin/usuarios');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Admin/Usuarios')
            ->has('usuarios.data', 2)
        );
    }

    public function test_search_filters_users_by_nombre_and_username(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
            'nombre' => 'Super Admin',
            'username' => 'superadmin',
        ]);

        User::factory()->create([
            'nombre' => 'Carlos Perez',
            'username' => 'cperez',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        User::factory()->create([
            'nombre' => 'Maria Rodriguez',
            'username' => 'mrodriguez',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $response = $this->actingAs($superadmin)->get('/admin/usuarios?search=Carlos');
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('usuarios.data', 1)
            ->where('usuarios.data.0.username', 'cperez')
        );

        $response2 = $this->actingAs($superadmin)->get('/admin/usuarios?search=mrodriguez');
        $response2->assertOk();
        $response2->assertInertia(fn ($page) => $page
            ->has('usuarios.data', 1)
            ->where('usuarios.data.0.username', 'mrodriguez')
        );
    }

    public function test_non_superadmin_cannot_assign_superadmin_or_admin_sucursal_role(): void
    {
        $admin = User::factory()->create([
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $payload = [
            'nombre' => 'Nuevo Intento',
            'username' => 'nuevo.intento',
            'email' => 'nuevo@example.com',
            'password' => 'password123',
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ];

        $response = $this->actingAs($admin)->post('/admin/usuarios', $payload);

        $response->assertSessionHasErrors('role_id');
        $this->assertDatabaseMissing('users', ['username' => 'nuevo.intento']);

        // Intento con admin_sucursal
        $payload['role_id'] = $this->adminRole->id;
        $response2 = $this->actingAs($admin)->post('/admin/usuarios', $payload);

        $response2->assertSessionHasErrors('role_id');
        $this->assertDatabaseMissing('users', ['username' => 'nuevo.intento']);
    }

    public function test_non_superadmin_can_assign_cajero_role_and_forces_own_sucursal(): void
    {
        $admin = User::factory()->create([
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $payload = [
            'nombre' => 'Juan Cajero',
            'username' => 'juan.cajero',
            'email' => 'juan@example.com',
            'password' => 'password123',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalB->id, // Intenta asignar otra sucursal
        ];

        $response = $this->actingAs($admin)->post('/admin/usuarios', $payload);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Usuario creado');

        $created = User::where('username', 'juan.cajero')->first();
        $this->assertNotNull($created);
        $this->assertSame($this->sucursalA->id, $created->sucursal_id); // Forzado a sucursalA
        $this->assertTrue(Hash::check('password123', $created->password));
        $this->assertTrue($created->activo);
    }

    public function test_superadmin_can_create_user_with_any_role_and_sucursal(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $payload = [
            'nombre' => 'Nuevo Admin Sucursal',
            'username' => 'admin.norte',
            'email' => 'norte@example.com',
            'password' => 'secreto123',
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalB->id,
        ];

        $response = $this->actingAs($superadmin)->post('/admin/usuarios', $payload);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Usuario creado');

        $this->assertDatabaseHas('users', [
            'username' => 'admin.norte',
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalB->id,
        ]);
    }

    public function test_update_user_validates_and_updates_data(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $user = User::factory()->create([
            'nombre' => 'Viejo Nombre',
            'username' => 'viejo.user',
            'email' => 'viejo@example.com',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $response = $this->actingAs($superadmin)->put("/admin/usuarios/{$user->id}", [
            'nombre' => 'Nuevo Nombre',
            'username' => 'viejo.user', // Ignora su propio id
            'email' => 'nuevo@example.com',
            'password' => '', // Nullable en update
            'role_id' => $this->farmaceuticoRole->id,
            'sucursal_id' => $this->sucursalB->id,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Usuario actualizado');

        $user->refresh();
        $this->assertSame('Nuevo Nombre', $user->nombre);
        $this->assertSame('nuevo@example.com', $user->email);
        $this->assertSame($this->farmaceuticoRole->id, $user->role_id);
    }

    public function test_non_superadmin_cannot_update_user_from_different_sucursal(): void
    {
        $admin = User::factory()->create([
            'role_id' => $this->adminRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $otherUser = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalB->id,
        ]);

        $response = $this->actingAs($admin)->put("/admin/usuarios/{$otherUser->id}", [
            'nombre' => 'Hackeado',
            'username' => 'hackeado',
            'email' => 'hack@example.com',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $response->assertForbidden();
    }

    public function test_superadmin_must_assign_a_sucursal_to_non_superadmin_users(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $response = $this->actingAs($superadmin)->post('/admin/usuarios', [
            'nombre' => 'Cajera sin sucursal',
            'username' => 'cajera.sin',
            'password' => 'secreto123',
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => null,
        ]);

        $response->assertSessionHasErrors('sucursal_id');
        $this->assertDatabaseMissing('users', ['username' => 'cajera.sin']);
    }

    public function test_deactivated_user_can_be_activated_again_but_not_self(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);
        $target = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
            'activo' => false,
        ]);

        $this->actingAs($superadmin)->post("/admin/usuarios/{$target->id}/activar")->assertSessionHas('success', 'Usuario activado');
        $this->assertTrue($target->refresh()->activo);

        $this->actingAs($superadmin)->delete("/admin/usuarios/{$superadmin->id}")->assertSessionHas('error');
        $this->assertTrue($superadmin->refresh()->activo);
    }

    public function test_destroy_deactivates_user(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $target = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
            'activo' => true,
        ]);

        $response = $this->actingAs($superadmin)->delete("/admin/usuarios/{$target->id}");

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Usuario desactivado');

        $target->refresh();
        $this->assertFalse($target->activo);
    }

    public function test_reset_password_generates_temporary_password(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $target = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
            'password' => Hash::make('antigua123'),
        ]);

        $response = $this->actingAs($superadmin)->post("/admin/usuarios/{$target->id}/reset-password");

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $message = session('success');
        $this->assertStringStartsWith('Nueva contraseña: ', $message);

        $tempPassword = str_replace('Nueva contraseña: ', '', $message);
        $this->assertSame(8, strlen($tempPassword));

        $target->refresh();
        $this->assertTrue(Hash::check($tempPassword, $target->password));
    }

    public function test_superadmin_middleware_allows_superadmin_and_blocks_others(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => $this->superadminRole->id,
            'sucursal_id' => null,
        ]);

        $cajero = User::factory()->create([
            'role_id' => $this->cajeroRole->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        Route::get('/test-superadmin-route', fn () => 'ok')
            ->middleware(['auth', 'superadmin']);

        $responseAllowed = $this->actingAs($superadmin)->get('/test-superadmin-route');
        $responseAllowed->assertOk();

        $responseForbidden = $this->actingAs($cajero)->get('/test-superadmin-route');
        $responseForbidden->assertForbidden();
    }
}
