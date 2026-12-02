<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Red de seguridad para que borrar un requisito del catálogo (Config
 * Requisitos) nunca más se lleve los documentos de los créditos que lo
 * usan. Antes era ON DELETE CASCADE: en prod (diagnóstico 2026-12-02) se
 * perdieron 72 documentos de Etapa 1 en 7 créditos por borrados de
 * requisitos. DocumentRequirementController::destroy() ya desactiva en vez
 * de borrar cuando está en uso; esto cubre cualquier otro camino (tinker,
 * un controlador futuro, etc.) haciendo fallar el borrado en la BD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_request_items', function (Blueprint $table) {
            $table->dropForeign(['document_requirement_id']);
        });

        Schema::table('document_request_items', function (Blueprint $table) {
            $table->foreign('document_requirement_id')->references('id')->on('document_requirements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('document_request_items', function (Blueprint $table) {
            $table->dropForeign(['document_requirement_id']);
        });

        Schema::table('document_request_items', function (Blueprint $table) {
            $table->foreign('document_requirement_id')->references('id')->on('document_requirements')->onDelete('cascade');
        });
    }
};
