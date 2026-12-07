<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un rubro puede dejar de usarse desde una fecha sin desaparecer de lo anterior (IBBSC retira «Micro» desde
 * los cultos de diciembre 2026): los cultos y reportes desde esa fecha no lo muestran; los de antes, si.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_categories', function (Blueprint $table) {
            $table->date('retirada_desde')->nullable()->after('activa');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_categories', function (Blueprint $table) {
            $table->dropColumn('retirada_desde');
        });
    }
};
