<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Models\Culto;
use App\Models\Persona;
use App\Services\Reportes\AuditoriaReportes;
use App\Services\Reportes\EstadoCuentaLoteService;
use App\Services\Reportes\Exportaciones\EstadoCuentaPdf;
use App\Services\Reportes\Exportaciones\HojaPersonaPdf;
use App\Services\Reportes\Exportaciones\ReporteGeneralExcel;
use App\Services\Reportes\Exportaciones\ReporteGeneralPdf;
use App\Services\Reportes\FiltroPersonas;
use App\Services\Reportes\LoteEstadosCuenta;
use App\Services\Reportes\PeriodoReporte;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reporte general y por persona: se elige el año y se descarga. La pantalla sencilla para la
 * tesorería (el informe de transparencia de cada año sale de aquí); los filtros finos por fechas,
 * ministerios o una lista de personas siguen en Estados de cuenta en lote.
 *
 *   GET /reportes/general?anio=2026&inactivas=1
 *   GET /reportes/general/excel                      hoja General + una hoja por persona
 *   GET /reportes/general/pdf                        una linea por persona
 *   GET /reportes/general/pdf-personas               una hoja (pagina) por persona
 *   GET /reportes/general/persona/{persona}/pdf|excel
 *
 * El año en curso va de enero a hoy; un año pasado, completo.
 */
class ReporteGeneralController extends Controller
{
    /** Cuantos años hacia atras se ofrecen. */
    private const ANIOS = 5;

    public function __construct(
        private readonly EstadoCuentaLoteService $servicio,
        private readonly AuditoriaReportes $auditoria,
    ) {}

    public function index(Request $request)
    {
        $lote = $this->lote($request);
        $anio = $lote->periodo->hasta->year;
        $inactivas = $request->boolean('inactivas');

        return view('reportes.general', [
            'lote' => $lote,
            'resumen' => $lote->resumen(),
            'anio' => $anio,
            'anios' => $this->anios(),
            'inactivas' => $inactivas,
            'inactivasFuera' => $inactivas ? 0 : FiltroPersonas::desde(['grupo' => FiltroPersonas::FILTROS, 'estado' => 'inactivos', 'aporto' => 'si'])->consulta($lote->periodo)->count(),
            'parametros' => array_filter(['anio' => $anio, 'inactivas' => $inactivas ? 1 : null]),
        ]);
    }

    public function excel(Request $request): Response
    {
        $lote = $this->lote($request);
        $libro = app(ReporteGeneralExcel::class)->generar($lote);
        $this->auditar($lote, 'excel');

        return $libro->descargar('reporte-general-'.$lote->periodo->hasta->year.'.xlsx');
    }

    public function pdf(Request $request): Response
    {
        $lote = $this->lote($request);
        $contenido = app(ReporteGeneralPdf::class)->generar($lote);
        $this->auditar($lote, 'pdf');

        return $this->respuestaPdf($request, $contenido, 'reporte-general-'.$lote->periodo->hasta->year.'.pdf');
    }

    public function pdfPersonas(Request $request): Response
    {
        $lote = $this->lote($request);
        $contenido = app(EstadoCuentaPdf::class)->lote($lote);
        $this->auditar($lote, 'pdf-por-persona');

        return $this->respuestaPdf($request, $contenido, 'reporte-por-persona-'.$lote->periodo->hasta->year.'.pdf');
    }

    public function persona(Request $request, Persona $persona, string $formato): Response
    {
        $lote = $this->servicio->generar($this->periodo($request), FiltroPersonas::desde(['personas' => (string) $persona->id]));
        $datos = $lote->estados[0];
        $archivo = (Str::slug($persona->nombre) ?: 'persona').'-'.$lote->periodo->hasta->year;
        $this->auditar($lote, $formato);

        return $formato === 'excel'
            ? app(ReporteGeneralExcel::class)->individual($datos)->descargar($archivo.'.xlsx')
            : $this->respuestaPdf($request, app(HojaPersonaPdf::class)->generar($datos), $archivo.'.pdf');
    }

    // ------------------------------------------------------------------

    /** Todas las personas que dieron o prometieron algo en el año, por nombre. */
    private function lote(Request $request): LoteEstadosCuenta
    {
        $filtro = $request->boolean('inactivas')
            ? FiltroPersonas::desde(['grupo' => FiltroPersonas::FILTROS, 'estado' => 'todos'])
            : FiltroPersonas::todas();

        return $this->servicio->generar($this->periodo($request), $filtro, soloConDatos: true);
    }

    /** El año pedido (el actual si falta o no se ofrece): completo, o de enero al mes actual si es el que corre. */
    private function periodo(Request $request): PeriodoReporte
    {
        $anio = (int) $request->query('anio');
        if (! in_array($anio, $this->anios(), true)) {
            $anio = now()->year;
        }

        return PeriodoReporte::deMeses($anio, 1, $anio === now()->year ? now()->month : 12);
    }

    /** @return list<int> del año actual hacia atras, sin pasar del primer culto registrado */
    private function anios(): array
    {
        $primero = Culto::min('fecha');
        $desde = max(now()->year - self::ANIOS + 1, $primero ? Carbon::parse($primero)->year : now()->year);

        return range(now()->year, min($desde, now()->year));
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
