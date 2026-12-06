<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existencias físicas: cada lote pertenece a una sucursal y guarda
        // el precio de compra al laboratorio.
        Schema::create('lotes_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos');
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->foreignId('laboratorio_id')->nullable()->constrained('laboratorios')->nullOnDelete();
            $table->string('lote', 50);
            $table->date('vencimiento');
            $table->decimal('precio_compra', 10, 2);
            $table->integer('cantidad_inicial');
            $table->integer('cantidad')->default(0);
            $table->decimal('descuento_porcentaje', 5, 2)->default(0);
            $table->enum('origen', ['compra', 'transferencia'])->default('compra');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->unique(['producto_id', 'sucursal_id', 'lote']);
            $table->index(['producto_id', 'sucursal_id', 'vencimiento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lotes_stock');
    }
};
