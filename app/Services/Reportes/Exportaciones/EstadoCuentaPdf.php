<?php

namespace App\Services\Reportes\Exportaciones;

use App\Services\Reportes\FiltroPersonas;
use App\Services\Reportes\LoteEstadosCuenta;
use App\Support\Pdf\DocumentoPdf;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Estados de cuenta en PDF (HU-R5):
 *  - lote(): un solo PDF con un indice (nombre y pagina) y la hoja de cada persona, cada una en su
 *    propia pagina para poder imprimirla y entregarla;
 *  - zip(): un PDF por persona dentro de un ZIP.
 *
 * La hoja es la misma del estado de cuenta individual (HojaPersonaPdf). Se dibuja sobre el canvas,
 * asi que todas las personas de una iglesia salen en un par de segundos.
 */
class EstadoCuentaPdf
{
    /**
     * Tope del ZIP: cada PDF se arma por separado (~0,15 s cada uno con las fuentes reducidas), asi que
     * 40 quedan bajo los 10 s por peticion de Hostinger. Para todo el grupo esta el PDF en un archivo.
     */
    public const MAX_ZIP = 40;

    public function __construct(private readonly HojaPersonaPdf $hoja) {}

    public function lote(LoteEstadosCuenta $lote): string
    {
        $doc = $this->documento($lote);
        if ($lote->estados === []) {
            $doc->encabezado()->parrafo('No hay personas que cumplan el filtro.', 11, DocumentoPdf::GRIS);

            return $doc->salida();
        }

        // Primero se mide cuantas paginas ocupa cada hoja para poner el numero en el indice.
        $indicePrueba = array_map(fn ($datos) => [$datos['persona']->nombre, 9999], $lote->estados);
        $pagina = $doc->medirPaginas(fn () => $this->indice($doc, $indicePrueba, $lote), desdeArriba: true) + 1;
        $indice = [];
        foreach ($lote->estados as $datos) {
            $indice[] = [$datos['persona']->nombre, $pagina];
            $pagina += $doc->medirPaginas(fn () => $this->hoja->dibujar($doc, $datos), desdeArriba: true);
        }

        $this->indice($doc, $indice, $lote);
        foreach ($lote->estados as $datos) {
            $doc->saltoDePagina(conEncabezadoCorrido: false);
            $this->hoja->dibujar($doc, $datos);
        }

        return $doc->salida();
    }

    /**
     * Un PDF por persona en un ZIP. Devuelve la ruta de un archivo temporal (quien lo usa lo borra).
     */
    public function zip(LoteEstadosCuenta $lote): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('El servidor no tiene la extensión zip de PHP.');
        }

        $ruta = tempnam(sys_get_temp_dir(), 'estados');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el ZIP.');
        }

        // Los datos de la iglesia (y su logo) se leen una sola vez para todos los PDF.
        $iglesia = tenant_pdf_data();
        $usados = [];
        foreach ($lote->estados as $datos) {
            $base = 'estado-cuenta_'.(Str::slug($datos['persona']->nombre) ?: 'persona');
            $nombre = isset($usados[$base]) ? $base.'-'.$datos['persona']->id : $base;
            $usados[$base] = true;
            $zip->addFromString($nombre.'_'.$lote->periodo->sufijoArchivo().'.pdf', $this->hoja->generar($datos, $iglesia));
        }
        $zip->close();

        return $ruta;
    }

    public static function nombreArchivo(LoteEstadosCuenta $lote, string $extension = 'pdf'): string
    {
        return 'estados-de-cuenta_'.$lote->periodo->sufijoArchivo().'.'.$extension;
    }

    // ------------------------------------------------------------------

    private function documento(LoteEstadosCuenta $lote): DocumentoPdf
    {
        $filtros = $lote->filtro->grupo === FiltroPersonas::TODAS ? [] : [$lote->filtro->descripcion()];

        return new DocumentoPdf('Estados de cuenta', $lote->periodo->textoFechas(), $filtros, generadoEn: $lote->generadoEn);
    }

    /** @param  list<array{0: string, 1: int}>  $entradas */
    private function indice(DocumentoPdf $doc, array $entradas, LoteEstadosCuenta $lote): void
    {
        $doc->encabezado();
        $personas = $lote->cantidad().' '.($lote->cantidad() === 1 ? 'persona' : 'personas').', una hoja para cada una.';
        if ($lote->recortado()) {
            $personas .= ' Se incluyen las primeras '.$lote->cantidad().' de '.$lote->totalPersonas.' (tope por documento).';
        }
        $doc->parrafo($personas, 9);
        $doc->indice($entradas);
    }
}
