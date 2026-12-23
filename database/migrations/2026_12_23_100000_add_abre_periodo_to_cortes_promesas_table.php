<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Los reportes por persona van por corte: cada corte de promesas abre un periodo de 12 meses. Con
     * `abre_periodo` en false el corte cambia las promesas pero no parte el periodo (por ejemplo, el
     * ajuste de marzo de 2026 que IBBSC trae del sistema anterior, a mitad de su periodo
     * diciembre-noviembre).
     */
    public function up(): void
    {
        Schema::table('cortes_promesas', function (Blueprint $table) {
            $table->boolean('abre_periodo')->default(true)->after('inicia_el');
        });
    }

    public function down(): void
    {
        Schema::table('cortes_promesas', function (Blueprint $table) {
            $table->dropColumn('abre_periodo');
        });
    }
};
