<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migracion_lotes', function (Blueprint $table): void {
            $table->id();
            $table->string('origen', 100);
            $table->string('modulo', 100);
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->string('archivo', 255);
            $table->char('sha256', 64);
            $table->string('estado', 30)->default('pendiente');
            $table->timestamps();
            $table->unique(['origen', 'modulo', 'sucursal_id', 'sha256']);
        });
        Schema::create('migracion_registros', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('migracion_lote_id')->constrained('migracion_lotes');
            $table->unsignedBigInteger('fila_origen');
            $table->string('id_antiguo', 255)->nullable();
            $table->string('tipo_destino', 100)->nullable();
            $table->unsignedBigInteger('id_destino')->nullable();
            $table->json('valores_originales');
            $table->string('estado', 30)->default('pendiente');
            $table->text('observaciones')->nullable();
            $table->timestamps();
            $table->unique(['migracion_lote_id', 'fila_origen']);
            $table->index(['id_antiguo', 'tipo_destino']);
            $table->index(['tipo_destino', 'id_destino']);
        });
        foreach (['ventas', 'transferencias'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->boolean('es_historica')->default(false);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('La trazabilidad histórica no se elimina automáticamente; restaurar un respaldo verificado.');
    }
};
