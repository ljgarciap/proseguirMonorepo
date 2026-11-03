<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajuste solicitado por el cliente (2026-11-03): al elegir "Otros" en
 * Amortización se debe especificar cuál — texto libre en visitas y
 * solicitudes_credito (solo se llena cuando amortizacion = OTROS).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['visitas', 'solicitudes_credito'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->string('amortizacion_otro', 255)->nullable()->after('amortizacion_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['visitas', 'solicitudes_credito'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn('amortizacion_otro');
            });
        }
    }
};
