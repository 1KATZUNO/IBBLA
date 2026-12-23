<?php

namespace App\Services\Reportes\Exportaciones;

use App\Services\Reportes\Dinero;
use App\Support\Pdf\DocumentoPdf;

/**
 * La hoja de una persona: cuanto dio, cuanto dio cada mes y como va con sus promesas, en una sola
 * pagina. Es la misma en todas partes: la ficha, Mi perfil, el enlace de WhatsApp, el reporte
 * general y los estados de cuenta en lote. Recibe los datos de InformePersonaService::datosDeCuenta().
 *
 * Los montos van sin simbolo y sin centimos (ver Dinero::numero); la hoja lo dice una vez arriba.
 */
class HojaPersonaPdf
{
    public const TITULO = 'Estado de cuenta';

    /** El PDF de una sola persona. */
    public function generar(array $datos, ?array $iglesia = null): string
    {
        $doc = new DocumentoPdf(self::TITULO, $datos['periodo_texto'], iglesia: $iglesia);
        $this->dibujar($doc, $datos);

        return $doc->salida();
    }

    /** Dibuja la hoja desde el principio de la pagina actual del documento. */
    public function dibujar(DocumentoPdf $doc, array $datos): void
    {
        $doc->encabezado(self::TITULO);
        $doc->encabezadoSeccion($datos['persona']->nombre, 'Montos en colones');
        $this->resumen($doc, $datos);
        $this->mesAMes($doc, $datos);
        $this->promesas($doc, $datos);
        $doc->nota($this->nota($datos), 8.0);
    }

    private function resumen(DocumentoPdf $doc, array $datos): void
    {
        $tarjetas = [['etiqueta' => 'Total que dio', 'valor' => Dinero::numero($datos['total_dado'])]];

        if ($datos['tiene_compromisos']) {
            $tarjetas[] = ['etiqueta' => 'Prometió a la fecha', 'valor' => Dinero::numero($datos['total_esperado'])];
            $tarjetas[] = ['etiqueta' => 'Dio para sus promesas', 'valor' => Dinero::numero($datos['dado_en_compromisos'])];
            $tarjetas[] = $datos['al_dia']
                ? ['etiqueta' => $datos['diferencia'] >= 1 ? 'Dio de más' : 'Le falta', 'valor' => Dinero::numero(max(0, $datos['diferencia'])), 'color' => DocumentoPdf::VERDE]
                : ['etiqueta' => 'Le falta', 'valor' => Dinero::numero(abs($datos['diferencia'])), 'color' => DocumentoPdf::ROJO];
            $tarjetas[] = $datos['al_dia']
                ? ['etiqueta' => 'Estado', 'valor' => 'Al día', 'color' => DocumentoPdf::VERDE]
                : ['etiqueta' => 'Estado', 'valor' => 'Pendiente', 'color' => DocumentoPdf::ROJO];
        }

        $doc->tarjetas($tarjetas);
    }

    private function mesAMes(DocumentoPdf $doc, array $datos): void
    {
        $doc->tituloSeccion('Lo que dio cada mes', DocumentoPdf::AZUL_OSCURO, 40);
        if ($datos['categorias'] === [] || $datos['total_dado'] <= 0) {
            $doc->parrafo('No tiene aportes registrados en estas fechas.', 9, DocumentoPdf::GRIS);

            return;
        }

        // Solo las categorias en que dio algo: las que prometio y no ha dado salen en «Sus promesas».
        $categorias = array_filter($datos['categorias'], fn (string $slug) => $datos['totales_categoria'][$slug] > 0, ARRAY_FILTER_USE_KEY);

        $columnas = [['titulo' => 'Mes', 'ancho' => max(array_map(fn (array $m) => mb_strlen($m['nombre']), $datos['meses'])) > 10 ? 2.3 : 1.7]];
        foreach ($categorias as $nombre) {
            // Un poco mas de ancho para las palabras largas («Construcción»), que si no salen con letra chica.
            $palabra = max(array_map('mb_strlen', explode(' ', $nombre)));
            $columnas[] = ['titulo' => $nombre, 'ancho' => max(1.4, $palabra * 0.15), 'alinear' => 'derecha'];
        }
        $columnas[] = ['titulo' => 'Total del mes', 'ancho' => 1.6, 'alinear' => 'derecha'];

        $monto = fn (float $valor) => $valor > 0 ? Dinero::numero($valor) : '–';
        $filas = [];
        foreach ($datos['meses'] as $mes) {
            $fila = [$mes['nombre']];
            foreach (array_keys($categorias) as $slug) {
                $fila[] = $monto($mes['por_categoria'][$slug]);
            }
            $fila[] = ['texto' => $monto($mes['total']), 'negrita' => true];
            $filas[] = $fila;
        }

        $total = ['Total'];
        foreach (array_keys($categorias) as $slug) {
            $total[] = Dinero::numero($datos['totales_categoria'][$slug]);
        }
        $total[] = Dinero::numero($datos['total_dado']);

        $doc->tabla($columnas, $filas, $total, tam: count($columnas) > 8 ? 8.0 : 9.0);
    }

    private function promesas(DocumentoPdf $doc, array $datos): void
    {
        if (! $datos['tiene_compromisos']) {
            return;
        }

        $doc->tituloSeccion('Sus promesas', DocumentoPdf::AZUL_OSCURO, 40);
        $filas = [];
        foreach ($datos['compromisos'] as $c) {
            $filas[] = [
                ['texto' => $c['nombre'], 'negrita' => true],
                self::compromiso($c['detalle']),
                Dinero::numero($c['esperado']),
                Dinero::numero($c['dado']),
                $c['al_dia']
                    ? ['texto' => 'Al día', 'color' => DocumentoPdf::VERDE, 'negrita' => true]
                    : ['texto' => 'Le falta '.Dinero::numero(abs($c['diferencia'])), 'color' => DocumentoPdf::ROJO, 'negrita' => true],
            ];
        }

        $doc->tabla([
            ['titulo' => 'Promesa', 'ancho' => 2.2],
            ['titulo' => 'Prometió dar', 'ancho' => 3.0],
            ['titulo' => 'Prometió a la fecha', 'ancho' => 2.0, 'alinear' => 'derecha'],
            ['titulo' => 'Ha dado', 'ancho' => 1.8, 'alinear' => 'derecha'],
            ['titulo' => 'Cómo va', 'ancho' => 2.4, 'alinear' => 'derecha'],
        ], $filas, [
            'Total', '',
            Dinero::numero($datos['total_esperado']),
            Dinero::numero($datos['dado_en_compromisos']),
            '',
        ], tam: 9.0);
    }

    /** "₡24,500.00 cada quincena" -> "24,500 cada quincena"; una promesa en dolares conserva el $. */
    public static function compromiso(string $detalle): string
    {
        return str_replace([Dinero::SIMBOLO, '.00 '], ['', ' '], $detalle);
    }

    private function nota(array $datos): string
    {
        $partes = [];
        if ($datos['tiene_compromisos']) {
            $partes[] = $datos['meses_cobrados'] === ''
                ? '«Prometió a la fecha» todavía es cero porque no ha terminado ningún mes.'
                : '«Prometió a la fecha» suma los meses que ya terminaron ('.$datos['meses_cobrados'].').';
            if ($datos['mes_en_curso']) {
                $partes[] = $datos['mes_en_curso'].' no ha terminado, así que todavía no se cuenta.';
            }
        }
        if ($datos['hay_usd']) {
            $partes[] = 'Lo que dio en dólares está convertido a colones.';
        }
        $partes[] = 'Si nota alguna diferencia, avise a la tesorería de la iglesia.';

        return implode(' ', $partes);
    }
}
