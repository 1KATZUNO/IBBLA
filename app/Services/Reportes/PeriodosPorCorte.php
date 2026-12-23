<?php

namespace App\Services\Reportes;

use App\Models\CortePromesas;
use App\Models\Culto;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Los periodos de los reportes por persona salen de los cortes de promesas que programa cada iglesia,
 * no del año calendario:
 *
 *  - Cada corte abre un periodo de 12 meses, que termina antes si empieza otro corte.
 *  - Despues del ultimo corte y antes del primero se repite el mismo ciclo de 12 meses. Asi, con un
 *    corte que empieza en diciembre de 2026 el periodo anterior es diciembre 2025 - noviembre 2026.
 *  - Cuentan tambien los cortes programados o sin promesas cargadas: dicen cuando empieza el periodo.
 *  - Los marcados con abre_periodo = false no parten el periodo.
 *  - Sin cortes, el año calendario.
 */
class PeriodosPorCorte
{
    /** El periodo en que cae una fecha (hoy por defecto). */
    public function de(DateTimeInterface|string|null $fecha = null, ?int $tenantId = null): PeriodoCorte
    {
        return $this->enQueCae($this->fecha($fecha), $this->inicios($tenantId));
    }

    /** El primer dia del periodo en que cae una fecha (hoy por defecto). */
    public function inicio(DateTimeInterface|string|null $fecha = null, ?int $tenantId = null): CarbonImmutable
    {
        return $this->de($fecha, $tenantId)->desde;
    }

    /**
     * El periodo actual y los anteriores, del mas nuevo al mas viejo, sin pasar del primer culto.
     *
     * @return list<PeriodoCorte>
     */
    public function lista(int $maximo = 5, ?int $tenantId = null): array
    {
        $tenantId ??= tenant()?->id;
        $inicios = $this->inicios($tenantId);
        $primerCulto = Culto::withoutGlobalScopes()->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))->min('fecha');
        $limite = $primerCulto ? $this->fecha($primerCulto) : CarbonImmutable::today();

        $periodos = [$this->enQueCae(CarbonImmutable::today(), $inicios)];
        while (count($periodos) < $maximo) {
            $anterior = $this->enQueCae(end($periodos)->desde->subDay(), $inicios);
            if ($anterior->hasta->lt($limite)) {
                break;
            }
            $periodos[] = $anterior;
        }

        return $periodos;
    }

    // ------------------------------------------------------------------

    /** @param  list<CarbonImmutable>  $inicios */
    private function enQueCae(CarbonImmutable $fecha, array $inicios): PeriodoCorte
    {
        if ($inicios === []) {
            return new PeriodoCorte($fecha->startOfYear(), $fecha->endOfYear()->startOfDay());
        }

        $desde = null;
        $siguiente = null;
        foreach ($inicios as $inicio) {
            if ($inicio->lte($fecha)) {
                $desde = $inicio;
            } else {
                $siguiente = $inicio;
                break;
            }
        }

        if ($desde === null) {
            $desde = $inicios[0];
            while ($desde->gt($fecha)) {
                $desde = $desde->subYear();
            }
        } else {
            while ($desde->addYear()->lte($fecha)) {
                $desde = $desde->addYear();
            }
        }

        $hasta = $desde->addYear()->subDay();
        if ($siguiente !== null && $siguiente->lte($hasta)) {
            $hasta = $siguiente->subDay();
        }

        return new PeriodoCorte($desde, $hasta);
    }

    /** @return list<CarbonImmutable> los inicios de los cortes de la iglesia, en orden */
    private function inicios(?int $tenantId): array
    {
        $tenantId ??= tenant()?->id;
        if ($tenantId === null) {
            return [];
        }

        return CortePromesas::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('abre_periodo', true)
            ->orderBy('inicia_el')
            ->pluck('inicia_el')
            ->map(fn ($fecha) => $this->fecha($fecha)->startOfMonth())
            ->all();
    }

    private function fecha(DateTimeInterface|string|null $fecha): CarbonImmutable
    {
        return $fecha === null ? CarbonImmutable::today() : CarbonImmutable::parse($fecha)->startOfDay();
    }
}
