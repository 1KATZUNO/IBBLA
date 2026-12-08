<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pareja de retirada_desde: un rubro nuevo puede empezar en una fecha (IBBSC: «Alcance Local» desde los cultos de
 * diciembre 2026) y no aparecer en los cultos ni reportes anteriores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_categories', function (Blueprint $table) {
            $table->date('vigente_desde')->nullable()->after('activa');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_categories', function (Blueprint $table) {
            $table->dropColumn('vigente_desde');
        });
    }
};
