<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Models\Persona;
use App\Services\Reportes\AuditoriaReportes;
use App\Services\Reportes\EstadoCuentaLoteService;
use App\Services\Reportes\Exportaciones\EstadoCuentaPdf;
use App\Services\Reportes\Exportaciones\HojaPersonaPdf;
use App\Services\Reportes\Exportaciones\ReporteGeneralExcel;
use App\Services\Reportes\Exportaciones\ReporteGeneralPdf;
use App\Services\Reportes\FiltroPersonas;
use App\Services\Reportes\LoteEstadosCuenta;
use App\Services\Reportes\PeriodoCorte;
use App\Services\Reportes\PeriodoReporte;
use App\Services\Reportes\PeriodosPorCorte;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reporte general y por persona: se elige el corte y se descarga. La pantalla sencilla para la
 * tesorería (el informe de transparencia de cada corte sale de aquí); los filtros finos por fechas,
 * ministerios o una lista de personas siguen en Estados de cuenta en lote.
 *
 *   GET /reportes/general?corte=2025-12&inactivas=1
 *   GET /reportes/general/excel                      hoja General + una hoja por persona
 *   GET /reportes/general/pdf                        una linea por persona
 *   GET /reportes/general/pdf-personas               una hoja (pagina) por persona
 *   GET /reportes/general/persona/{persona}/pdf|excel
 *
 * El corte es el mes en que empieza. Cada iglesia tiene los suyos segun sus cortes de promesas (ver
 * PeriodosPorCorte): enero a diciembre, diciembre a noviembre... El actual va hasta hoy; los anteriores, completos.
 */
class ReporteGeneralController extends Controller
{
    public function __construct(
        private readonly EstadoCuentaLoteService $servicio,
        private readonly AuditoriaReportes $auditoria,
        private readonly PeriodosPorCorte $periodosPorCorte,
    ) {}

    public function index(Request $request)
    {
        $lote = $this->lote($request);
        $cortes = $this->periodosPorCorte->lista();
        $elegido = $this->corte($request);
        $inactivas = $request->boolean('inactivas');

        return view('reportes.general', [
            'lote' => $lote,
            'resumen' => $lote->resumen(),
            'cortes' => $cortes,
            'elegido' => $elegido,
            'anterior' => $elegido->clave() === $cortes[0]->clave() && $lote->periodo->mesesCobrables() === [] ? ($cortes[1] ?? null) : null,
            'siguienteMes' => mb_strtolower(PeriodoReporte::NOMBRES_MESES[$elegido->hasta->addDay()->month]),
            'inactivas' => $inactivas,
            'inactivasFuera' => $inactivas ? 0 : FiltroPersonas::desde(['grupo' => FiltroPersonas::FILTROS, 'estado' => 'inactivos', 'aporto' => 'si'])->consulta($lote->periodo)->count(),
            'parametros' => array_filter(['corte' => $elegido->clave(), 'inactivas' => $inactivas ? 1 : null]),
        ]);
    }

    public function excel(Request $request): Response
    {
        $lote = $this->lote($request);
        $libro = app(ReporteGeneralExcel::class)->generar($lote);
        $this->auditar($lote, 'excel');

        return $libro->descargar('reporte-general-'.$this->corte($request)->sufijoArchivo().'.xlsx');
    }

    public function pdf(Request $request): Response
    {
        $lote = $this->lote($request);
        $contenido = app(ReporteGeneralPdf::class)->generar($lote);
        $this->auditar($lote, 'pdf');

        return $this->respuestaPdf($request, $contenido, 'reporte-general-'.$this->corte($request)->sufijoArchivo().'.pdf');
    }

    public function pdfPersonas(Request $request): Response
    {
        $lote = $this->lote($request);
        $contenido = app(EstadoCuentaPdf::class)->lote($lote);
        $this->auditar($lote, 'pdf-por-persona');

        return $this->respuestaPdf($request, $contenido, 'reporte-por-persona-'.$this->corte($request)->sufijoArchivo().'.pdf');
    }

    public function persona(Request $request, Persona $persona, string $formato): Response
    {
        $lote = $this->servicio->generar($this->corte($request)->periodo(), FiltroPersonas::desde(['personas' => (string) $persona->id]));
        $datos = $lote->estados[0];
        $archivo = (Str::slug($persona->nombre) ?: 'persona').'-'.$this->corte($request)->sufijoArchivo();
        $this->auditar($lote, $formato);

        return $formato === 'excel'
            ? app(ReporteGeneralExcel::class)->individual($datos)->descargar($archivo.'.xlsx')
            : $this->respuestaPdf($request, app(HojaPersonaPdf::class)->generar($datos), $archivo.'.pdf');
    }

    // ------------------------------------------------------------------

    /** Todas las personas que dieron o prometieron algo en el corte, por nombre. */
    private function lote(Request $request): LoteEstadosCuenta
    {
        $filtro = $request->boolean('inactivas')
            ? FiltroPersonas::desde(['grupo' => FiltroPersonas::FILTROS, 'estado' => 'todos'])
            : FiltroPersonas::todas();

        return $this->servicio->generar($this->corte($request)->periodo(), $filtro, soloConDatos: true);
    }

    /** El corte pedido, o el actual si falta o no se ofrece. */
    private function corte(Request $request): PeriodoCorte
    {
        $cortes = $this->periodosPorCorte->lista();

        return collect($cortes)->first(fn (PeriodoCorte $c) => $c->clave() === $request->query('corte'), $cortes[0]);
    }

    private function respuestaPdf(Request $request, string $contenido, string $nombre): Response
    {
        return response($contenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($request->query('accion') === 'ver' ? 'inline' : 'attachment', $nombre),
            'Content-Length' => strlen($contenido),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function auditar(LoteEstadosCuenta $lote, string $formato): void
    {
        $this->auditoria->registrar('reporte-general', $formato, $lote->periodo, $lote->filtro, $lote->cantidad());
    }
}
