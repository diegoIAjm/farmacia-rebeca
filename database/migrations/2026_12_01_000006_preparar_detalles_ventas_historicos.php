<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Líneas de venta del sistema antiguo: conservan los valores originales (producto, código, lote, vencimiento,
 * costo, utilidad, usuario y fecha) y pueden no tener producto o lote del catálogo actual, sin crear existencias.
 * La venta registra el estado de sus detalles y la diferencia exacta frente a su total, si la hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detalle_venta', function (Blueprint $table): void {
            $table->unsignedBigInteger('producto_id')->nullable()->change();
            $table->boolean('es_historico')->default(false);
            $table->string('id_detalle_original', 50)->nullable()->unique();
            $table->string('id_producto_original', 50)->nullable();
            $table->string('producto_original', 200)->nullable();
            $table->string('codigo_barras_original', 50)->nullable();
            $table->string('lote_original', 50)->nullable();
            $table->string('vencimiento_original', 20)->nullable();
            $table->decimal('costo', 14, 4)->nullable();
            $table->decimal('utilidad', 14, 4)->nullable();
            $table->string('usuario_original', 100)->nullable();
            $table->string('fecha_original', 20)->nullable();
        });

        Schema::table('ventas', function (Blueprint $table): void {
            $table->string('detalles_estado', 40)->nullable();
            $table->decimal('diferencia_detalles', 14, 4)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restaurar un respaldo verificado para revertir la preparación de detalles históricos.');
    }
};
