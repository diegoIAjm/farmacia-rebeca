<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $campos = [
            'productos' => ['precio_venta'],
            'lotes_stock' => ['precio_compra', 'costo'],
            'precios_sucursal' => ['precio_venta'],
            'ventas' => ['subtotal', 'descuento_total', 'total'],
            'detalle_venta' => ['precio_unitario', 'descuento', 'subtotal'],
            'cortes_caja' => ['caja_inicial', 'ventas_efectivo', 'ventas_tarjeta', 'ventas_qr', 'total_ventas', 'efectivo_esperado', 'efectivo_contado', 'sobrante_faltante'],
        ];
        $ceros = ['ventas.descuento_total', 'detalle_venta.descuento', 'cortes_caja.caja_inicial', 'cortes_caja.ventas_efectivo', 'cortes_caja.ventas_tarjeta', 'cortes_caja.ventas_qr', 'cortes_caja.total_ventas', 'cortes_caja.efectivo_esperado', 'cortes_caja.sobrante_faltante'];
        foreach ($campos as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (! Schema::hasColumn($tabla, $columna)) {
                    continue;
                }
                if (DB::getDriverName() === 'pgsql') {
                    // ALTER TYPE mantiene nulabilidad y valores por defecto existentes.
                    DB::statement("ALTER TABLE {$tabla} ALTER COLUMN {$columna} TYPE NUMERIC(14,4)");
                } else {
                    Schema::table($tabla, function (Blueprint $table) use ($columna, $tabla, $ceros): void {
                        $campo = $table->decimal($columna, 14, 4);
                        if (in_array("{$tabla}.{$columna}", $ceros, true)) {
                            $campo->default(0);
                        }
                        if (in_array("{$tabla}.{$columna}", ['productos.precio_venta', 'lotes_stock.costo'], true)) {
                            $campo->nullable();
                        }
                        $campo->change();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Reducir la precisión podría perder datos; restaurar el respaldo verificado.');
    }
};
