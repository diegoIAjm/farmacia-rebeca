<?php

namespace Tests\Feature\Reportes;

use App\Models\Auditoria;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditoriaTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->sucursal = Sucursal::factory()->create();
    }

    public function test_los_registros_no_se_pueden_modificar_ni_borrar(): void
    {
        $registro = Auditoria::registrar('PRUEBA', 'Registro de prueba');

        try {
            $registro->update(['descripcion' => 'alterado']);
            $this->fail('Se pudo modificar un registro de auditoría.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $registro->delete();
    }

    public function test_inicio_de_sesion_e_intento_fallido_quedan_registrados(): void
    {
        $user = $this->usuario('cajero', ['username' => 'maria']);

        $this->post('/login', ['username' => 'maria', 'password' => 'incorrecta']);
        $this->post('/login', ['username' => 'maria', 'password' => 'password']);

        $this->assertDatabaseHas('auditoria', ['accion' => 'INTENTO_SESION_FALLIDO', 'user_id' => null, 'user_nombre' => 'maria']);
        $this->assertDatabaseHas('auditoria', ['accion' => 'INICIAR_SESION', 'user_id' => $user->id, 'sucursal_id' => $this->sucursal->id]);
    }

    public function test_cambios_de_usuario_se_registran_sin_exponer_la_contrasena(): void
    {
        $superadmin = $this->usuario('superadmin');
        $cajero = $this->usuario('cajero');

        $this->actingAs($superadmin);
        $cajero->update(['nombre' => 'Nuevo Nombre', 'password' => 'otra-clave-123']);

        $registro = Auditoria::where('accion', 'ACTUALIZAR_USUARIO')->latest('id')->firstOrFail();
        $this->assertSame($superadmin->id, $registro->user_id);
        $this->assertSame('Nuevo Nombre', $registro->datos_nuevos['nombre']);
        $this->assertSame('[oculto]', $registro->datos_nuevos['password']);
        $this->assertSame('[oculto]', $registro->datos_anteriores['password']);
    }

    public function test_solo_quien_tiene_ver_auditoria_puede_consultarla(): void
    {
        Auditoria::registrar('PRUEBA', 'Registro de prueba');

        $this->actingAs($this->usuario('admin_sucursal'))->get(route('reportes.auditoria'))->assertForbidden();

        $this->actingAs($this->usuario('superadmin'))
            ->get(route('reportes.auditoria', ['accion' => 'PRUEBA']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reportes/Auditoria')
                ->has('registros.data', 1)
                ->where('registros.data.0.descripcion', 'Registro de prueba')
            );
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function usuario(string $rol, array $atributos = []): User
    {
        return User::factory()->create([
            'role_id' => Role::where('nombre', $rol)->value('id'),
            'sucursal_id' => $rol === 'superadmin' ? null : $this->sucursal->id,
            ...$atributos,
        ]);
    }
}
