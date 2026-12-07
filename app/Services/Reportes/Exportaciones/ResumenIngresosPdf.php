<?php

namespace App\Services\Reportes\Exportaciones;

use App\Models\Culto;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as HojaPdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * «Resumen de Ingresos» de una sola hoja (A4 apaisada): total general, efectivo y transferencias, el detalle por
 * culto y por categoria, y las firmas de los cultos (tesoreros y quien recibe y deposita). Es la hoja que usaba
 * IBBSC en su sistema anterior.
 *
 * Sale por dos puertas y las dos dibujan lo mismo: el boton «Resumen con firmas (PDF)» de Reportes > Cultos
 * (IngresosAsistenciaController@pdfResumen) y, en la instalacion que enciende ibbla.reportes.cultos_pdf_clasico,
 * los botones «Ver PDF» y «Descargar PDF» del Reporte de cultos (Reportes\CultosController@pdf).
 */
class ResumenIngresosPdf
{
    /** Lo que la hoja lee de cada culto, para cargarlo de una vez. */
    public const RELACIONES = ['sobres.detalles', 'ofrendasSueltas', 'egresos'];

    /**
     * Los cultos pedidos con todo lo que lee la hoja (las firmas van en el propio culto), por fecha y, dentro del
     * dia, en el orden en que se registraron: asi los listaba el sistema anterior. No por hora: IBBSC guardo la de
     * la tarde sin formato de 24 horas (05:30) y el culto de la tarde saldria antes que el de la manana.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Culto>
     */
    public function cultos(array $ids): Collection
    {
        return Culto::with(self::RELACIONES)->whereIn('id', $ids)
            ->orderBy('fecha')->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Culto>  $cultos  en el orden en que deben salir, con RELACIONES cargadas
     */
    public function generar(Collection $cultos, string $periodoTexto): HojaPdf
    {
        return $this->dibujar($this->datos($cultos, $periodoTexto));
    }

    /** @param  array<string, mixed>  $datos  los de datos() */
    public function dibujar(array $datos): HojaPdf
    {
        return Pdf::loadView('pdfs.resumen-ingresos', $datos + tenant_pdf_data())->setPaper('a4', 'landscape');
    }

    public static function nombreArchivo(CarbonInterface $desde): string
    {
        return 'resumen_ingresos_'.$desde->format('Y-m-d').'.pdf';
    }

    /**
     * Las cifras y las firmas de la hoja: lo que recibe la vista pdfs.resumen-ingresos, sin los datos de la iglesia.
     *
     * @param  Collection<int, Culto>  $cultos
     * @return array<string, mixed>
     */
    public function datos(Collection $cultos, string $periodoTexto): array
    {
        // Rubros vigentes desde el primer culto de la hoja (un rubro retirado sale si la hoja empieza antes del retiro)
        $categories = tenant_categories(['vigentes_en' => $cultos->min('fecha')]);

        $sobresEfectivo = 0.0;
        $sobresTransferencias = 0.0;
        $totalSuelto = 0.0;
        $totalEgresos = 0.0;
        $cantidadSobres = 0;
        $registros = [];

        foreach ($cultos as $culto) {
            $porCategoria = [];
            foreach ($categories as $cat) {
                $porCategoria[$cat->slug] = 0.0;
            }

            $sobresCulto = 0.0;
            foreach ($culto->sobres as $sobre) {
                $cantidadSobres++;
                $sobresCulto += (float) $sobre->total_declarado_crc;

                if ($sobre->metodo_pago === 'transferencia') {
                    $sobresTransferencias += $sobre->total_declarado_crc;
                } else {
                    $sobresEfectivo += $sobre->total_declarado_crc;
                }

                // Mismo tipo de cambio que usa el accesor del sobre, para que
                // las columnas sumen exactamente lo que muestran las tarjetas.
                $tc = ($sobre->moneda === 'USD' && $sobre->tipo_cambio_venta > 0)
                    ? (float) $sobre->tipo_cambio_venta
                    : 1.0;

                foreach ($sobre->detalles as $detalle) {
                    $slug = strtolower($detalle->categoria);
                    if (! array_key_exists($slug, $porCategoria)) {
                        continue;
                    }
                    $porCategoria[$slug] += $tc === 1.0
                        ? (float) $detalle->monto
                        : round((float) $detalle->monto * $tc, 2);
                }
            }

            $sueltoCulto = (float) $culto->ofrendasSueltas->sum(fn ($o) => $o->monto_crc);
            $egresosCulto = (float) $culto->egresos->sum(fn ($e) => $e->monto_crc);
            $totalSuelto += $sueltoCulto;
            $totalEgresos += $egresosCulto;

            $registros[] = $porCategoria + [
                'fecha' => $culto->fecha->format('d/m/Y'),
                'tipo' => $culto->tipo_nombre,
                'suelto' => $sueltoCulto,
                'egresos' => $egresosCulto,
                // Con el total de los sobres y no con la suma de columnas: lo dado a un rubro retirado (sin columna)
                // sigue contando, igual que en el total general de la hoja.
                'total' => $sobresCulto + $sueltoCulto - $egresosCulto,
            ];
        }

        $totalEfectivo = $sobresEfectivo + $totalSuelto - $totalEgresos;
        $totalTransferencias = $sobresTransferencias;
        $totalGeneral = $totalEfectivo + $totalTransferencias;
        $hayEgresos = $totalEgresos > 0;

        // Firmas: se recogen las de todos los cultos del rango, no solo las de
        // uno. Antes solo salian si el rango cubria exactamente un culto, y
        // como los domingos tienen dos (AM y PM) hasta eligiendo un solo dia
        // el resumen salia con las lineas en blanco.
        $bloques = [];
        $porCulto = [];
        $variosCultos = $cultos->count() > 1;

        foreach ($cultos as $c) {
            $etiqueta = $c->fecha->format('d/m/Y').' · '.$c->tipo_nombre;

            foreach ($this->firmasTesorerosDe($c) as $t) {
                $bloques[] = [
                    'nombre' => $t['nombre'],
                    'imagen' => $t['imagen'],
                    'rol' => 'Tesorero',
                    'detalle' => $variosCultos ? $etiqueta : '',
                ];
                $porCulto[$etiqueta][] = $t['nombre'] !== '' ? $t['nombre'] : '(firma sin nombre)';
            }

            $dep = trim((string) ($c->firma_pastor ?? ''));
            $depImg = (string) ($c->firma_pastor_imagen ?? '');
            if ($dep !== '' || $depImg !== '') {
                $bloques[] = [
                    'nombre' => $dep,
                    'imagen' => $depImg,
                    'rol' => 'Recibido por · deposita en banco',
                    'detalle' => $variosCultos ? $etiqueta : '',
                ];
                $porCulto[$etiqueta][] = ($dep !== '' ? $dep : '(firma sin nombre)').' — recibido';
            }
        }

        // Con pocas firmas caben los bloques; con muchas no, asi que se listan
        // por culto y se dejan lineas en blanco para firmar el resumen a mano.
        $firmasPorCulto = [];
        if (count($bloques) > 6) {
            $firmasPorCulto = $porCulto;
            $bloques = [];
        }

        $firmas = $bloques ?: [
            ['nombre' => '', 'imagen' => '', 'rol' => 'Tesorero', 'detalle' => ''],
            ['nombre' => '', 'imagen' => '', 'rol' => 'Tesorero', 'detalle' => ''],
            ['nombre' => '', 'imagen' => '', 'rol' => 'Recibido por · deposita en banco', 'detalle' => ''],
        ];

        return [
            'periodoTexto' => $periodoTexto,
            'cantidadCultos' => $cultos->count(),
            'cantidadSobres' => $cantidadSobres,
            'categories' => $categories,
            'registros' => $registros,
            'hayEgresos' => $hayEgresos,
            'sobresEfectivo' => $sobresEfectivo,
            'sobresTransferencias' => $sobresTransferencias,
            'totalSuelto' => $totalSuelto,
            'totalEgresos' => $totalEgresos,
            'totalEfectivo' => $totalEfectivo,
            'totalTransferencias' => $totalTransferencias,
            'totalGeneral' => $totalGeneral,
            'firmas' => $firmas,
            'firmasPorCulto' => $firmasPorCulto,
        ];
    }

    /**
     * Firmas de los tesoreros de un culto: con imagen si la hay; si no, solo los nombres.
     *
     * @return list<array{nombre: string, imagen: string}>
     */
    private function firmasTesorerosDe(Culto $culto): array
    {
        $comoArreglo = function ($valor) {
            if (is_array($valor)) {
                return $valor;
            }
            if (is_string($valor) && $valor !== '') {
                $decodificado = json_decode($valor, true);

                return is_array($decodificado) ? $decodificado : [];
            }

            return [];
        };

        $firmas = [];
        foreach ($comoArreglo($culto->firmas_tesoreros_imagenes) as $t) {
            $nombre = trim((string) (is_array($t) ? ($t['nombre'] ?? '') : $t));
            $imagen = is_array($t) ? (string) ($t['imagen'] ?? '') : '';
            if ($nombre !== '' || $imagen !== '') {
                $firmas[] = ['nombre' => $nombre, 'imagen' => $imagen];
            }
        }

        if (empty($firmas)) {
            foreach ($comoArreglo($culto->firmas_tesoreros) as $n) {
                $nombre = trim((string) $n);
                if ($nombre !== '') {
                    $firmas[] = ['nombre' => $nombre, 'imagen' => ''];
                }
            }
        }

        return $firmas;
    }
}
