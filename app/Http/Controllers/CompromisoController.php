<?php

namespace App\Http\Controllers;

use App\Models\Persona;
use App\Services\InformePersonaService;
use App\Services\Reportes\PeriodosPorCorte;
use App\Services\Reportes\SincronizadorCompromisos;
use Carbon\Carbon;

class CompromisoController extends Controller
{
    /** Cuántos cortes se pueden consultar: el actual y los anteriores. */
    private const CORTES = 3;

    /**
     * Estado de compromisos de una persona en un corte, SOLO LECTURA (QA-025): las mismas cifras del
     * estado de cuenta en PDF, de Mi perfil y del reporte de cumplimiento, porque salen del mismo
     * cálculo (InformePersonaService sobre el motor único). El corte en curso va hasta hoy;
     * los anteriores, completos (ver PeriodosPorCorte). Ya no guarda nada en la tabla compromisos (eso lo hace
     * compromisos:sincronizar).
     */
    public function show(Persona $persona, InformePersonaService $informe, PeriodosPorCorte $periodosPorCorte)
    {
        $cortes = $periodosPorCorte->lista(self::CORTES);
        $elegido = collect($cortes)->first(fn ($c) => $c->clave() === request('corte'), $cortes[0]);
        $datos = $informe->datos($persona, $elegido->terminado() ? $elegido->hasta : Carbon::today());

        return view('compromisos.show', compact('persona', 'cortes', 'elegido', 'datos'));
    }

    /**
     * Botón del admin "Recalcular compromisos": rehace la tabla compromisos del año en curso de la
     * iglesia con el motor (idempotente, solo meses con cultos). La usan el Dashboard de promesas y
     * el Excel de promesas.
     */
    public function recalcular(SincronizadorCompromisos $sincronizador)
    {
        $tenant = tenant();
        if (! $tenant) {
            return redirect()->back()->with('error', 'No hay iglesia activa.');
        }

        $r = $sincronizador->sincronizar($tenant, Carbon::now()->year);

        return redirect()->back()->with('success', sprintf(
            'Compromisos recalculados (%d meses con cultos): %d nuevos, %d actualizados, %d borrados, %d sin cambios.',
            count($r['meses']), $r['creados'], $r['actualizados'], $r['borrados'], $r['sin_cambios'],
        ));
    }
}
