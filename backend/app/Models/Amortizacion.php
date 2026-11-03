<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Amortizacion extends Model
{
    protected $table = 'amortizaciones';

    protected $fillable = [
        'nombre',
        'codigo'
    ];

    public const CODIGO_OTROS = 'OTROS';

    /** ¿El id corresponde a la opción "Otros" (exige especificar cuál)? */
    public static function esOtros($id): bool
    {
        if (empty($id)) {
            return false;
        }
        return static::where('id', $id)->where('codigo', self::CODIGO_OTROS)->exists();
    }
}
