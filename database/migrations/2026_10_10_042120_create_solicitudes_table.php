<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Una sucursal (solicitante) pide producto a otra (proveedora).
        Schema::create('solicitudes', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->foreignId('sucursal_solicitante_id')->constrained('sucursales');
            $table->foreignId('sucursal_proveedora_id')->constrained('sucursales');
            $table->foreignId('producto_id')->constrained('productos');
            $table->integer('cantidad_solicitada');
            $table->integer('cantidad_aprobada')->nullable();
            $table->enum('estado', ['pendiente', 'aprobada', 'rechazada', 'cancelada', 'atendida'])->default('pendiente');
            $table->text('observacion')->nullable();
            $table->foreignId('user_solicita_id')->constrained('users');
            $table->foreignId('user_responde_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('respondida_at')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->timestamps();

            $table->index(['sucursal_proveedora_id', 'estado']);
            $table->index(['sucursal_solicitante_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes');
    }
};
