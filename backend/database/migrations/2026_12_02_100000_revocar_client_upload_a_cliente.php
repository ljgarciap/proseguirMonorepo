<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Pedido de Luis 2026-12-02: ocultar "Mis Cargas" (/client-upload) del
 * perfil cliente y dejar solo "Mis Créditos". Se revoca el permiso en vez
 * de borrar la pantalla, así un superadmin puede volver a habilitarlo
 * desde Roles y Permisos sin deploy. RolesPermissionsSeeder no re-sincroniza
 * grants de roles ya existentes (ver su docblock), por eso la revocación
 * en test/prod la hace esta migración — mismo patrón que
 * 2026_09_04_150000_grant_document_config_a_coordinador_comercial.
 */
return new class extends Migration
{
    private const CLAVE = 'client-upload';

    public function up(): void
    {
        $rol = Role::where('slug', 'cliente')->first();
        $permiso = Permission::where('clave', self::CLAVE)->first();
        if (!$rol || !$permiso) {
            return;
        }

        $rol->permissions()->detach($permiso->id);
    }

    public function down(): void
    {
        $rol = Role::where('slug', 'cliente')->first();
        $permiso = Permission::where('clave', self::CLAVE)->first();
        if (!$rol || !$permiso) {
            return;
        }

        $rol->permissions()->syncWithoutDetaching([$permiso->id]);
    }
};
