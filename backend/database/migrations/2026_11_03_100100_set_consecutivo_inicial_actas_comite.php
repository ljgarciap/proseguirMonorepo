<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ajuste solicitado por el cliente (2026-11-03): los consecutivos de las
 * actas de comité arrancan en 113 (ya existe 1 acta en el sistema que debe
 * ser la N.° 113; la siguiente, la 114). El valor vive en `configuraciones`
 * (regla del proyecto: nada de negocio hardcodeado), ajustable desde
 * /configuraciones sin deploy.
 *
 * Las actas ya existentes con numero menor al inicial se desplazan
 * preservando su orden relativo (la más antigua queda en el inicial).
 */
return new class extends Migration
{
    private const CLAVE = 'ACTA_COMITE_CONSECUTIVO_INICIAL';
    private const INICIAL = 113;

    public function up(): void
    {
        DB::table('configuraciones')->insertOrIgnore([
            'clave' => self::CLAVE,
            'valor' => (string) self::INICIAL,
            'descripcion' => 'Número del primer acta de comité (los consecutivos nuevos parten de aquí)',
            'grupo' => 'general',
            'es_secreto' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $min = DB::table('actas_comite')->min('numero');
        if ($min !== null && $min < self::INICIAL) {
            $offset = self::INICIAL - $min;
            // Descendente para no chocar con el índice único durante el UPDATE.
            DB::table('actas_comite')->orderByDesc('numero')->get(['id', 'numero'])
                ->each(fn ($a) => DB::table('actas_comite')->where('id', $a->id)->update(['numero' => $a->numero + $offset]));
        }
    }

    public function down(): void
    {
        // Sin reversa de datos: renumerar hacia atrás podría perder la
        // referencia con la que ya se firmaron/imprimieron actas.
        DB::table('configuraciones')->where('clave', self::CLAVE)->delete();
    }
};
