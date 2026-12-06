<?php

namespace Tests\Feature\Inventario;

use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductoImagenTest extends TestCase
{
    use RefreshDatabase;

    /**
     * PNG real de 1x1 px: no requiere la extensión GD para generar la imagen de prueba.
     */
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->admin = User::factory()->create([
            'role_id' => Role::where('nombre', 'admin_sucursal')->value('id'),
            'sucursal_id' => Sucursal::factory()->create()->id,
        ]);
    }

    public function test_el_ingreso_de_un_producto_nuevo_guarda_su_imagen(): void
    {
        $this->actingAs($this->admin)->post(route('inventario.store'), [
            'nombre' => 'Ibuprofeno 400mg',
            'forma_farmaceutica' => 'Comprimidos',
            'imagen' => $this->imagen('ibuprofeno.png'),
            'lote' => 'IB-1',
            'vencimiento' => now()->addYear()->toDateString(),
            'precio_compra' => 1,
            'precio_venta' => 2,
            'cantidad' => 10,
        ])->assertSessionHasNoErrors();

        $producto = Producto::sole();
        $this->assertSame('Comprimidos', $producto->forma_farmaceutica);
        Storage::disk('public')->assertExists($producto->imagen);
    }

    public function test_editar_el_producto_reemplaza_o_quita_la_imagen(): void
    {
        $anterior = $this->imagen('vieja.png')->store('productos', 'public');
        $producto = Producto::factory()->create(['imagen' => $anterior]);

        $this->actingAs($this->admin)->put(route('inventario.productos.update', $producto), [
            'nombre' => 'nuevo nombre',
            'imagen' => $this->imagen('nueva.png'),
        ])->assertSessionHasNoErrors();

        $producto->refresh();
        $this->assertSame('NUEVO NOMBRE', $producto->nombre);
        Storage::disk('public')->assertMissing($anterior);
        Storage::disk('public')->assertExists($producto->imagen);

        $actual = $producto->imagen;
        $this->actingAs($this->admin)->put(route('inventario.productos.update', $producto), ['nombre' => 'NUEVO NOMBRE', 'quitar_imagen' => true]);

        $this->assertNull($producto->fresh()->imagen);
        Storage::disk('public')->assertMissing($actual);
    }

    public function test_rechaza_archivos_que_no_son_imagen(): void
    {
        $producto = Producto::factory()->create();

        $this->actingAs($this->admin)->put(route('inventario.productos.update', $producto), [
            'nombre' => 'X',
            'imagen' => UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('imagen');
    }

    private function imagen(string $nombre): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, base64_decode(self::PNG_1X1));
    }
}
