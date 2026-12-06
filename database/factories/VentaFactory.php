<?php

namespace Database\Factories;

use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Venta>
 */
class VentaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $subtotal = fake()->randomFloat(2, 5, 500);

        return [
            'codigo' => 'V-'.fake()->unique()->numerify('########'),
            'sucursal_id' => Sucursal::factory(),
            'user_id' => User::factory(),
            'metodo_pago' => fake()->randomElement(['efectivo', 'tarjeta', 'qr']),
            'subtotal' => $subtotal,
            'descuento_total' => 0,
            'total' => $subtotal,
            'estado' => 'completada',
        ];
    }

    public function anulada(): static
    {
        return $this->state(fn () => [
            'estado' => 'anulada',
            'motivo_anulacion' => fake()->sentence(),
            'anulada_at' => now(),
        ]);
    }
}
