<?php

namespace Database\Factories;

use App\Models\Producto;
use App\Models\Solicitud;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Solicitud>
 */
class SolicitudFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sucursal_solicitante_id' => Sucursal::factory(),
            'sucursal_proveedora_id' => Sucursal::factory(),
            'producto_id' => Producto::factory(),
            'cantidad_solicitada' => 10,
            'estado' => 'pendiente',
            'user_solicita_id' => User::factory(),
        ];
    }

    public function aprobada(int $cantidad = 10): static
    {
        return $this->state(fn () => [
            'estado' => 'aprobada',
            'cantidad_aprobada' => $cantidad,
        ]);
    }
}
