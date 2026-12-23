<?php

namespace App\Services\Reportes;

use Carbon\CarbonImmutable;

/**
 * Los estados de cuenta de un grupo: una entrada por persona con las cifras del informe individual
 * (ver InformePersonaService::datosDeCuenta) y el resultado del motor del que salieron.
 */
final class LoteEstadosCuenta
{
    public readonly CarbonImmutable $generadoEn;

    /**
     * @param  list<array<string, mixed>>  $estados  en el orden de las personas (por nombre)
     * @param  int  $totalPersonas  cuantas cumplian el filtro (puede ser mas que las incluidas si se paso el tope)
     */
    public function __construct(
        public readonly PeriodoReporte $periodo,
        public readonly FiltroPersonas $filtro,
        public readonly ResultadoMotor $resultado,
        public readonly array $estados,
        public readonly int $totalPersonas,
    ) {
        $this->generadoEn = CarbonImmutable::now();
    }

    public function cantidad(): int
    {
        return count($this->estados);
    }

    public function recortado(): bool
    {
        return $this->totalPersonas > $this->cantidad();
    }

    /**
     * Los totales del grupo, sumados en centimos: lo dado, lo dado por categoria (en el orden de la
     * iglesia, solo las que tuvieron aportes o promesas) y, de quienes tienen promesa, lo prometido a
     * la fecha y lo dado para ellas.
     *
     * @return array{total_dado: float, prometido: float, dado_promesas: float, diferencia: float, al_dia: int, pendientes: int, sin_promesa: int, categorias: array<string, array{nombre: string, dado: float}>}
     */
    public function resumen(): array
    {
        $suma = ['total_dado' => 0, 'prometido' => 0, 'dado_promesas' => 0, 'diferencia' => 0];
        $cuantos = ['al_dia' => 0, 'pendientes' => 0, 'sin_promesa' => 0];
        $nombres = [];
        $porCategoria = [];

        foreach ($this->estados as $datos) {
            $suma['total_dado'] += Dinero::centimos($datos['total_dado']);
            $nombres += $datos['categorias'];
            foreach ($datos['totales_categoria'] as $slug => $monto) {
                $porCategoria[$slug] = ($porCategoria[$slug] ?? 0) + Dinero::centimos($monto);
            }
            if (! $datos['tiene_compromisos']) {
                $cuantos['sin_promesa']++;

                continue;
            }
            $suma['prometido'] += Dinero::centimos($datos['total_esperado']);
            $suma['dado_promesas'] += Dinero::centimos($datos['dado_en_compromisos']);
            $suma['diferencia'] += Dinero::centimos($datos['diferencia']);
            $cuantos[$datos['al_dia'] ? 'al_dia' : 'pendientes']++;
        }

        $categorias = [];
        foreach (array_intersect_key($this->resultado->categorias, $nombres) + $nombres as $slug => $nombre) {
            $categorias[$slug] = ['nombre' => $nombre, 'dado' => Dinero::colones($porCategoria[$slug] ?? 0)];
        }

        return array_map(fn (int $c) => Dinero::colones($c), $suma) + $cuantos + ['categorias' => $categorias];
    }

    /** Lo que hay que saber para leer el reporte general, en frases cortas. */
    public function notaSencilla(): string
    {
        $cobrados = $this->periodo->textoMesesCobrables();
        $enCurso = $this->periodo->mesEnCurso();

        return trim(implode(' ', array_filter([
            $cobrados === ''
                ? '«Prometió a la fecha» todavía es cero porque no ha terminado ningún mes.'
                : '«Prometió a la fecha» suma los meses que ya terminaron ('.$cobrados.').',
            $enCurso ? $enCurso->nombre.' no ha terminado, así que todavía no se cuenta.' : null,
            'Se suman los sobres con nombre; los sobres sin nombre y el dinero suelto no se le pueden contar a nadie y están en el Reporte de ingresos.',
        ])));
    }

    /**
     * Explicacion de lo esperado segun los meses que se cobran en el periodo, para la nota de cada
     * estado de cuenta.
     */
    public function explicacionEsperado(): string
    {
        $cobrados = $this->periodo->textoMesesCobrables();
        $enCurso = $this->periodo->mesEnCurso();

        if ($cobrados === '') {
            return '«Le corresponde» todavía es cero: no hay meses completos en el periodo.';
        }

        return '«Le corresponde» suma lo prometido de '.$cobrados
            .($enCurso ? ' ('.mb_strtolower($enCurso->nombre).' está en curso y no se cobra)' : '')
            .'. La diferencia compara lo dado en las categorías en que cada persona tiene promesa (el diezmo y lo demás no cuentan) con lo que le corresponde.';
    }
}
