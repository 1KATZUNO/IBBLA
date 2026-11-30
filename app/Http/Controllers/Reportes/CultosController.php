<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Services\Reportes\AuditoriaReportes;
use App\Services\Reportes\Cultos\FiltroCultos;
use App\Services\Reportes\Cultos\GeneradorReporteCultos;
use App\Services\Reportes\Cultos\ReporteCultos;
use App\Services\Reportes\Exportaciones\CultosExcel;
use App\Services\Reportes\Exportaciones\CultosPdf;
use App\Services\Reportes\Exportaciones\ResumenIngresosPdf;
use App\Services\Reportes\PeriodoReporte;
use App\Support\RangoFechas;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reporte de cultos (HU-R10): por rango de fechas o por cultos elegidos, y por tipo de culto.
 * Pantalla con vista previa, PDF y Excel; los tres salen del mismo ReporteCultos.
 *
 *   GET /reportes/cultos?fecha_inicio=2026-01-01&fecha_fin=2026-03-31&tipos[]=domingo&cultos[]=12
 *   GET /reportes/cultos/pdf?...&accion=ver|descargar
 *   GET /reportes/cultos/excel?...
 *
 * Con ibbla.reportes.cultos_pdf_clasico encendido (preferencia de una instalacion), el PDF es el «Resumen de
 * ingresos» de una hoja con las firmas en vez del de la plantilla comun; la pantalla y el Excel no cambian.
 */
class CultosController extends Controller
{
    public function __construct(
        private readonly GeneradorReporteCultos $generador,
        private readonly AuditoriaReportes $auditoria,
    ) {}

    public function index(Request $request)
    {
        $tipos = FiltroCultos::tiposDisponibles();
        $filtro = FiltroCultos::desde($request, $tipos);

        return view('reportes.cultos', [
            'reporte' => $this->generador->generar($filtro),
            'filtro' => $filtro,
            'tipos' => $tipos,
            'cultosDelRango' => $this->generador->cultosDelRango($filtro),
            'entrada' => RangoFechas::entrada($request),
            'atajos' => RangoFechas::atajos(),
        ]);
    }

    public function pdf(Request $request): Response
    {
        $request->validate(['accion' => 'nullable|in:ver,descargar']);
        $filtro = FiltroCultos::desde($request, FiltroCultos::tiposDisponibles());

        // La instalacion que lo pide (IBBSC) recibe su hoja de siempre en vez del PDF de la plantilla comun
        if (config('ibbla.reportes.cultos_pdf_clasico')) {
            return $this->pdfClasico($request, $filtro);
        }

        $reporte = $this->generador->generar($filtro);
        $contenido = app(CultosPdf::class)->generar($reporte);
        $this->auditar($reporte, 'pdf');

        return $this->respuestaPdf($request, $contenido, CultosPdf::nombreArchivo($reporte));
    }

    /**
     * El «Resumen de ingresos» de una hoja con las firmas, con los mismos cultos que la pantalla: el rango que
     * resolvio el filtro (venga de fechas escritas, de un periodo predefinido o del mes actual por defecto), sus
     * tipos y los cultos elegidos. La hoja es la de ResumenIngresosPdf, la misma del boton «Resumen con firmas».
     */
    private function pdfClasico(Request $request, FiltroCultos $filtro): Response
    {
        $rango = $filtro->rango;
        $hoja = app(ResumenIngresosPdf::class);
        $datos = $hoja->datos(
            $hoja->cultos($this->generador->idsDeCultos($filtro)),
            $rango->inicio->format('d/m/Y').' al '.$rango->fin->format('d/m/Y'),
        );
        $contenido = $hoja->dibujar($datos)->output();
        $this->registrarExportacion($filtro, 'pdf', $datos['cantidadCultos'], $datos['totalGeneral'], ['hoja' => 'resumen-ingresos']);

        return $this->respuestaPdf($request, $contenido, ResumenIngresosPdf::nombreArchivo($rango->inicio));
    }

    /** ?accion=descargar lo baja; con «ver» (o sin nada) se abre en el navegador. Nunca queda en cache. */
    private function respuestaPdf(Request $request, string $contenido, string $nombre): Response
    {
        return response($contenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($request->query('accion') === 'descargar' ? 'attachment' : 'inline', $nombre),
            'Content-Length' => strlen($contenido),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function excel(Request $request): Response
    {
        $reporte = $this->generador->generar(FiltroCultos::desde($request, FiltroCultos::tiposDisponibles()));
        $libro = app(CultosExcel::class)->generar($reporte);
        $this->auditar($reporte, 'excel');

        return $libro->descargar(CultosPdf::nombreArchivo($reporte, 'xlsx'));
    }

    private function auditar(ReporteCultos $reporte, string $formato): void
    {
        $t = $reporte->totales();
        $this->registrarExportacion($reporte->filtro, $formato, $t['cultos'], $t['total']);
    }

    /** @param  array<string, mixed>  $extra */
    private function registrarExportacion(FiltroCultos $filtro, string $formato, int $cultos, float|int $total, array $extra = []): void
    {
        $this->auditoria->registrar('cultos', $formato, PeriodoReporte::deFechas($filtro->rango->inicio, $filtro->rango->fin), null, 0, [
            'cultos' => $cultos,
            'tipos' => $filtro->tipos,
            'cultos_elegidos' => $filtro->cultos,
            'total' => $total,
        ] + $extra);
    }
}
