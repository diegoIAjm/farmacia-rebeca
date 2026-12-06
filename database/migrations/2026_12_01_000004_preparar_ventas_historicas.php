<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permite registrar ventas del sistema antiguo sin inventar datos que no se exportaron:
 *  - subtotal y descuento quedan vacíos cuando no se conocen;
 *  - se guardan el ID y el usuario tal como venían;
 *  - detalles_pendientes indica que los productos vendidos se incorporarán después;
 *  - un detalle histórico puede no tener lote identificado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table): void {
            $table->decimal('subtotal', 14, 4)->nullable()->change();
            $table->decimal('descuento_total', 14, 4)->nullable()->default(0)->change();
            $table->string('codigo_original', 50)->nullable()->index();
            $table->string('usuario_original', 100)->nullable();
            $table->boolean('detalles_pendientes')->default(false);
        });

        Schema::table('detalle_venta', function (Blueprint $table): void {
            $table->unsignedBigInteger('lote_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restaurar un respaldo verificado para revertir la preparación de ventas históricas.');
    }
};
