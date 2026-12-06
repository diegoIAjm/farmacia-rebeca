<?php

namespace Database\Factories;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoteStock>
 */
class LoteStockFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'producto_id' => Producto::factory(),
            'sucursal_id' => Sucursal::factory(),
            'laboratorio_id' => null,
            'lote' => strtoupper(fake()->unique()->bothify('L-####??')),
            'vencimiento' => now()->addYear()->toDateString(),
            'precio_compra' => fake()->randomFloat(2, 1, 50),
            'cantidad_inicial' => 50,
            'cantidad' => 50,
            'descuento_porcentaje' => 0,
            'origen' => 'compra',
            'user_id' => User::factory(),
        ];
    }
}
