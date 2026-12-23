<?php

namespace App\Services\Reportes\Exportaciones;

use App\Services\Reportes\Dinero;
use App\Services\Reportes\LoteEstadosCuenta;
use App\Support\Pdf\DocumentoPdf;

/**
 * Reporte general en PDF: el total de la iglesia, lo dado por categoria y UNA linea por persona.
 *
 * Sustituye al reporte que traia una pagina por persona con dos filas por mes (167 paginas en una
 * iglesia de 250 personas). El detalle de cada quien esta en su hoja (HojaPersonaPdf) y el de cada
 * mes, en el Excel.
 */
class ReporteGeneralPdf
{
    public function generar(LoteEstadosCuenta $lote): string
    {
        $doc = new DocumentoPdf('Reporte general', $lote->periodo->textoFechas(), ['Montos en colones'], generadoEn: $lote->generadoEn);
        $doc->encabezado();

        if ($lote->estados === []) {
            $doc->parrafo('No hay aportes ni promesas en estas fechas.', 11, DocumentoPdf::GRIS);

            return $doc->salida();
        }

        $resumen = $lote->resumen();
        $doc->tarjetas([
            ['etiqueta' => 'Personas', 'valor' => (string) $lote->cantidad()],
            ['etiqueta' => 'Total que dieron', 'valor' => Dinero::numero($resumen['total_dado'])],
            ['etiqueta' => 'Prometieron a la fecha', 'valor' => Dinero::numero($resumen['prometido'])],
            ['etiqueta' => 'Dieron para sus promesas', 'valor' => Dinero::numero($resumen['dado_promesas'])],
            ['etiqueta' => 'Al día', 'valor' => (string) $resumen['al_dia'], 'color' => DocumentoPdf::VERDE],
            ['etiqueta' => 'Pendientes', 'valor' => (string) $resumen['pendientes'], 'color' => DocumentoPdf::ROJO],
        ], [1.5, 2.4, 2.4, 2.4, 1.3, 1.6]);

        $doc->tituloSeccion('Cuánto se dio en cada categoría', DocumentoPdf::AZUL_OSCURO, 40);
        $doc->tabla([
            ['titulo' => 'Categoría', 'ancho' => 4],
            ['titulo' => 'Total dado', 'ancho' => 2, 'alinear' => 'derecha'],
        ], array_map(fn (array $c) => [$c['nombre'], Dinero::numero($c['dado'])], array_values($resumen['categorias'])),
            ['Total', Dinero::numero($resumen['total_dado'])], tam: 9.0);

        $doc->tituloSeccion('Persona por persona', DocumentoPdf::AZUL_OSCURO, 40);
        $filas = [];
        foreach ($lote->estados as $datos) {
            $filas[] = $datos['tiene_compromisos'] ? [
                $datos['persona']->nombre,
                ['texto' => Dinero::numero($datos['total_dado']), 'negrita' => true],
                Dinero::numero($datos['total_esperado']),
                Dinero::numero($datos['dado_en_compromisos']),
                $datos['al_dia']
                    ? ['texto' => 'Al día', 'color' => DocumentoPdf::VERDE, 'negrita' => true]
                    : ['texto' => 'Le falta '.Dinero::numero(abs($datos['diferencia'])), 'color' => DocumentoPdf::ROJO],
            ] : [
                $datos['persona']->nombre,
                ['texto' => Dinero::numero($datos['total_dado']), 'negrita' => true],
                '–', '–',
                ['texto' => 'Sin promesa', 'color' => DocumentoPdf::GRIS_CLARO],
            ];
        }
        $doc->tabla([
            ['titulo' => 'Nombre', 'ancho' => 4.2],
            ['titulo' => 'Total que dio', 'ancho' => 1.9, 'alinear' => 'derecha'],
            ['titulo' => 'Prometió a la fecha', 'ancho' => 1.9, 'alinear' => 'derecha'],
            ['titulo' => 'Dio para sus promesas', 'ancho' => 1.9, 'alinear' => 'derecha'],
            ['titulo' => 'Cómo va', 'ancho' => 2.3, 'alinear' => 'derecha'],
        ], $filas, [
            'Total', Dinero::numero($resumen['total_dado']), Dinero::numero($resumen['prometido']), Dinero::numero($resumen['dado_promesas']), '',
        ], tam: 8.5);

        $doc->nota($lote->notaSencilla(), 8.0);

        return $doc->salida();
    }
}
