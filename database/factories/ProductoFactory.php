<?php

namespace Database\Factories;

use App\Models\Laboratorio;
use App\Models\Producto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Producto>
 */
class ProductoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'codigo_barras' => fake()->unique()->ean13(),
            'nombre' => strtoupper(fake()->unique()->words(2, true)),
            'principio_activo' => fake()->word(),
            'laboratorio_id' => Laboratorio::factory(),
            'forma_farmaceutica' => fake()->randomElement(['Tableta', 'Jarabe', 'Cápsula']),
            'presentacion' => 'Caja x 10',
            'activo' => true,
        ];
    }
}
