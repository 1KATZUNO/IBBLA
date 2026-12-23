<?php

namespace App\Services\Reportes;

use Carbon\CarbonImmutable;

/** Un periodo de la iglesia segun sus cortes de promesas: "Diciembre 2025 a noviembre 2026" (ver PeriodosPorCorte). */
final class PeriodoCorte
{
    public function __construct(
        public readonly CarbonImmutable $desde,
        public readonly CarbonImmutable $hasta,
    ) {}

    /** Para la URL: el mes en que empieza, "2025-12". */
    public function clave(): string
    {
        return $this->desde->format('Y-m');
    }

    public function terminado(): bool
    {
        return $this->hasta->lt(CarbonImmutable::today());
    }

    /** De enero a diciembre del mismo año. */
    public function esAnioCalendario(): bool
    {
        return $this->desde->month === 1 && $this->hasta->month === 12 && $this->desde->year === $this->hasta->year;
    }

    public function nombre(): string
    {
        $mes = fn (CarbonImmutable $f) => PeriodoReporte::NOMBRES_MESES[$f->month];

        return $mes($this->desde).($this->desde->year !== $this->hasta->year ? ' '.$this->desde->year : '')
            .' a '.mb_strtolower($mes($this->hasta)).' '.$this->hasta->year;
    }

    /** Para nombres de archivo: "2026" o "diciembre-2025-a-noviembre-2026". */
    public function sufijoArchivo(): string
    {
        return $this->esAnioCalendario() ? (string) $this->desde->year : str_replace(' ', '-', mb_strtolower($this->nombre()));
    }

    /** El periodo para los reportes: completo si ya termino, hasta el mes actual si esta en curso. */
    public function periodo(): PeriodoReporte
    {
        $fin = $this->hasta->min(CarbonImmutable::today());

        return PeriodoReporte::deMeses($this->desde->year, $this->desde->month, $fin->month, $fin->year);
    }
}
