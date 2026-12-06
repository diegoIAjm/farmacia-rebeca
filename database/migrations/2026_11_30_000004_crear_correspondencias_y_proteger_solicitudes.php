<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migracion_correspondencias', function (Blueprint $table): void {
            $table->id();
            $table->string('origen', 100);
            $table->string('entidad', 100);
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->string('clave_origen', 255);
            $table->string('tipo_destino', 100);
            $table->unsignedBigInteger('id_destino');
            $table->foreignId('migracion_registro_id')->constrained('migracion_registros');
            $table->timestamps();
            $table->unique(['origen', 'entidad', 'sucursal_id', 'clave_origen'], 'migracion_correspondencias_origen_unique');
            $table->index(['tipo_destino', 'id_destino']);
        });
        Schema::table('solicitudes', function (Blueprint $table): void {
            $table->boolean('es_historica')->default(false);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('No se elimina automáticamente la trazabilidad histórica.');
    }
};
