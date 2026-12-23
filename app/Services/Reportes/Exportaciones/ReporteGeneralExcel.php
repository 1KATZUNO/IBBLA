<?php

namespace App\Services\Reportes\Exportaciones;

use App\Services\Reportes\LoteEstadosCuenta;
use App\Support\Excel\LibroExcel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reporte general en Excel: una hoja «General» con una fila por persona y despues una hoja por
 * persona con lo que dio cada mes y como va con sus promesas. El nombre en «General» lleva a su hoja
 * y cada hoja trae el enlace de vuelta.
 *
 * Los montos son numeros sin simbolo (se pueden sumar, y ningun programa cambia ₡ por «?»). En las
 * hojas por persona se escriben los estilos por rango y no con HojaExcel::tabla(): son cientos de
 * hojas y el autofiltro, los formatos condicionales y los paneles fijos no aportan ahi.
 */
class ReporteGeneralExcel
{
    private const GENERAL = 'General';

    /** Miles con coma y un guion donde no hubo nada: una tabla llena de ceros cuesta de leer. */
    private const MONTO = '#,##0;-#,##0;"–"';

    private const VERDE = '15803D';

    private const ROJO = 'B91C1C';

    /** General + una hoja por persona. */
    public function generar(LoteEstadosCuenta $lote): LibroExcel
    {
        $libro = new LibroExcel('Reporte general', filtros: [$lote->periodo->textoFechas(), 'Montos en colones'], generadoEn: $lote->generadoEn);
        $hojas = $this->nombresDeHojas($lote);

        $this->general($libro, $lote, $hojas);
        foreach ($lote->estados as $i => $datos) {
            $hoja = $libro->libro()->createSheet();
            $hoja->setTitle($hojas[$i], false);
            $this->persona($hoja, $datos, conRegreso: true);
        }

        return $libro;
    }

    /** Un libro con la hoja de una sola persona. */
    public function individual(array $datos): LibroExcel
    {
        $libro = new LibroExcel('Estado de cuenta', $datos['periodo_texto']);
        $hoja = $libro->hoja('Estado de cuenta')->delegado();
        $this->persona($hoja, $datos, conRegreso: false);

        return $libro;
    }

    // ------------------------------------------------------------------

    /** @param  list<string>  $hojas */
    private function general(LibroExcel $libro, LoteEstadosCuenta $lote, array $hojas): void
    {
        $resumen = $lote->resumen();
        $numero = ['ancho' => 15, 'formato' => self::MONTO];

        $columnas = [['titulo' => 'Nombre', 'ancho' => 36]];
        foreach ($resumen['categorias'] as $categoria) {
            $columnas[] = ['titulo' => $categoria['nombre']] + $numero;
        }
        array_push($columnas,
            ['titulo' => 'Total que dio'] + $numero,
            ['titulo' => 'Prometió a la fecha'] + $numero,
            ['titulo' => 'Dio para sus promesas'] + $numero,
            ['titulo' => 'Le falta (−) o dio de más (+)', 'ancho' => 17, 'formato' => '#,##0;[Red]-#,##0;0'],
            ['titulo' => 'Estado', 'ancho' => 14, 'colores' => ['Al día' => LibroExcel::VERDE_SUAVE, 'Pendiente' => LibroExcel::ROJO_SUAVE]],
        );

        $filas = [];
        foreach ($lote->estados as $datos) {
            $fila = [$datos['persona']->nombre];
            foreach (array_keys($resumen['categorias']) as $slug) {
                $fila[] = $datos['totales_categoria'][$slug] ?? 0;
            }
            $fila[] = $datos['total_dado'];
            $filas[] = array_merge($fila, $datos['tiene_compromisos']
                ? [$datos['total_esperado'], $datos['dado_en_compromisos'], $datos['diferencia'], $datos['al_dia'] ? 'Al día' : 'Pendiente']
                : [null, null, null, 'Sin promesa']);
        }

        $total = array_merge(['TOTAL'], array_column($resumen['categorias'], 'dado'),
            [$resumen['total_dado'], $resumen['prometido'], $resumen['dado_promesas'], $resumen['diferencia'], '']);

        $general = $libro->hoja(self::GENERAL)
            ->encabezado('Toque el nombre de una persona para ir a su hoja. '.$lote->notaSencilla(), columnas: min(count($columnas), 8))
            ->tabla($columnas, $filas, $total, columnasFijas: 1);

        $hoja = $general->delegado();
        ['primera' => $primera, 'ultima' => $ultima] = $general->ultimaTabla();
        foreach ($hojas as $i => $nombre) {
            $this->enlace($hoja, 'A'.($primera + $i), $nombre);
        }
        if ($hojas !== []) {
            $hoja->getStyle("A{$primera}:A{$ultima}")->applyFromArray(['font' => ['color' => ['rgb' => '1D4ED8'], 'underline' => true]]);
        }
        $this->imprimible($hoja, PageSetup::ORIENTATION_LANDSCAPE, unaSolaPagina: false);
        $hoja->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($primera - 1, $primera - 1);
    }

    private function persona(Worksheet $hoja, array $datos, bool $conRegreso): void
    {
        $categorias = array_filter($datos['categorias'], fn (string $slug) => $datos['totales_categoria'][$slug] > 0, ARRAY_FILTER_USE_KEY);
        $fila = 1;

        if ($conRegreso) {
            $this->texto($hoja, 'A1', '← Volver al general');
            $this->enlace($hoja, 'A1', self::GENERAL);
            $hoja->getStyle('A1')->applyFromArray(['font' => ['color' => ['rgb' => '1D4ED8'], 'underline' => true]]);
            $fila = 2;
        }

        $this->texto($hoja, 'A'.$fila, $datos['persona']->nombre);
        $hoja->getStyle('A'.$fila)->applyFromArray(['font' => ['bold' => true, 'size' => 15]]);
        $fila++;
        $this->texto($hoja, 'A'.$fila, $datos['periodo_texto'].'. Montos en colones.');
        $fila += 2;

        // Lo que dio cada mes
        $filas = [];
        foreach ($datos['meses'] as $mes) {
            $linea = [$mes['nombre']];
            foreach (array_keys($categorias) as $slug) {
                $linea[] = $mes['por_categoria'][$slug];
            }
            $linea[] = $mes['total'];
            $filas[] = $linea;
        }
        $total = ['Total'];
        foreach (array_keys($categorias) as $slug) {
            $total[] = $datos['totales_categoria'][$slug];
        }
        $total[] = $datos['total_dado'];
        $columnas = max(2, count($categorias) + 2);
        $fila = $this->cuadro($hoja, $fila, 'Lo que dio cada mes', array_merge(['Mes'], array_values($categorias), ['Total del mes']), $filas, $total);

        // Sus promesas
        if ($datos['tiene_compromisos']) {
            $filas = [];
            foreach ($datos['compromisos'] as $c) {
                $filas[] = [$c['nombre'], HojaPersonaPdf::compromiso($c['detalle']), $c['esperado'], $c['dado'], $c['diferencia'], $c['al_dia'] ? 'Al día' : 'Pendiente'];
            }
            $columnas = max($columnas, 6);
            $primera = $fila + 2;
            $fila = $this->cuadro($hoja, $fila, 'Sus promesas',
                ['Promesa', 'Prometió dar', 'Prometió a la fecha', 'Ha dado', 'Le falta (−) o dio de más (+)', 'Estado'],
                $filas,
                ['Total', '', $datos['total_esperado'], $datos['dado_en_compromisos'], $datos['diferencia'], $datos['al_dia'] ? 'Al día' : 'Pendiente']);
            foreach (array_merge(array_column($datos['compromisos'], 'al_dia'), [$datos['al_dia']]) as $i => $alDia) {
                $hoja->getStyle('F'.($primera + $i))->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $alDia ? self::VERDE : self::ROJO]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
            }
        }

        $hoja->getColumnDimension('A')->setWidth(24);
        $hoja->getColumnDimension('B')->setWidth(26);
        for ($i = 3; $i <= $columnas; $i++) {
            $hoja->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth(17);
        }
        $this->imprimible($hoja, $columnas > 6 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT, unaSolaPagina: true);
    }

    /**
     * Titulo, fila de encabezados, filas y total. Devuelve la fila donde puede empezar lo siguiente.
     *
     * @param  list<string>  $encabezados
     * @param  list<list<mixed>>  $filas
     * @param  list<mixed>  $total
     */
    private function cuadro(Worksheet $hoja, int $fila, string $titulo, array $encabezados, array $filas, array $total): int
    {
        $this->texto($hoja, 'A'.$fila, $titulo);
        $hoja->getStyle('A'.$fila)->applyFromArray(['font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => LibroExcel::AZUL_OSCURO]]]);

        $encabezado = $fila + 1;
        $ultima = Coordinate::stringFromColumnIndex(count($encabezados));
        $n = $encabezado;
        foreach (array_merge([$encabezados], $filas, [$total]) as $valores) {
            foreach ($valores as $i => $valor) {
                $celda = Coordinate::stringFromColumnIndex($i + 1).$n;
                if (is_string($valor)) {
                    $this->texto($hoja, $celda, $valor);
                } else {
                    $hoja->setCellValueExplicit($celda, $valor, DataType::TYPE_NUMERIC);
                }
            }
            $n++;
        }
        $filaTotal = $n - 1;

        $hoja->getStyle("A{$encabezado}:{$ultima}{$filaTotal}")->applyFromArray([
            'numberFormat' => ['formatCode' => self::MONTO],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => LibroExcel::BORDE]]],
        ]);
        $hoja->getStyle("A{$encabezado}:{$ultima}{$encabezado}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => LibroExcel::AZUL_OSCURO]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $hoja->getRowDimension($encabezado)->setRowHeight(32);
        $hoja->getStyle("A{$filaTotal}:{$ultima}{$filaTotal}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => LibroExcel::GRIS]],
        ]);

        return $filaTotal + 2;
    }

    private function texto(Worksheet $hoja, string $celda, string $valor): void
    {
        if ($valor !== '') {
            $hoja->setCellValueExplicit($celda, $valor, DataType::TYPE_STRING);
        }
    }

    private function enlace(Worksheet $hoja, string $celda, string $destino): void
    {
        $hoja->getCell($celda)->getHyperlink()->setUrl("sheet://'".str_replace("'", "''", $destino)."'!A1");
    }

    private function imprimible(Worksheet $hoja, string $orientacion, bool $unaSolaPagina): void
    {
        $hoja->getPageSetup()
            ->setOrientation($orientacion)
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setFitToWidth(1)
            ->setFitToHeight($unaSolaPagina ? 1 : 0);
    }

    /**
     * El nombre de cada hoja: el de la persona, como lo admite Excel (31 caracteres, sin \ / ? * [ ] :,
     * sin repetir aunque cambien las mayusculas).
     *
     * @return list<string>
     */
    private function nombresDeHojas(LoteEstadosCuenta $lote): array
    {
        $usados = [mb_strtolower(self::GENERAL) => true];
        $nombres = [];
        foreach ($lote->estados as $datos) {
            $limpio = trim(preg_replace('/\s+/u', ' ', str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $datos['persona']->nombre)), " '");
            $limpio = $limpio !== '' ? $limpio : 'Persona';
            $nombre = trim(mb_substr($limpio, 0, 31), " '");
            for ($n = 2; isset($usados[mb_strtolower($nombre)]); $n++) {
                $sufijo = ' ('.$n.')';
                $nombre = trim(mb_substr($limpio, 0, 31 - mb_strlen($sufijo))).$sufijo;
            }
            $usados[mb_strtolower($nombre)] = true;
            $nombres[] = $nombre;
        }

        return $nombres;
    }
}
