<?php

namespace Tests\Feature\Reportes;

use App\Models\CortePromesas;
use App\Services\InformePersonaService;
use App\Services\Reportes\PeriodosPorCorte;
use App\Support\Reportes\EntradaPeriodo;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarioReportes;
use Tests\Concerns\LeeReportes;
use Tests\TestCase;

/**
 * Los reportes por persona van por corte de promesas y no por año calendario: IBBSC va de diciembre
 * a noviembre e IBBLA de enero a diciembre, segun los cortes que programa cada una. Escenario en
 * CreaEscenarioReportes: Ana dio 99.999 el 28/12/2025 y nada en diciembre de 2026.
 */
class PeriodosPorCorteTest extends TestCase
{
    use CreaEscenarioReportes;
    use LeeReportes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-23 10:00:00');
        $this->crearEscenarioReportes();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function corte(string $iniciaEl, bool $abrePeriodo = true, ?int $tenantId = null): CortePromesas
    {
        return CortePromesas::create(['tenant_id' => $tenantId ?? $this->iglesia->id, 'nombre' => 'Corte '.$iniciaEl, 'inicia_el' => $iniciaEl, 'abre_periodo' => $abrePeriodo]);
    }

    private function nombre(string $fecha): string
    {
        return app(PeriodosPorCorte::class)->de($fecha)->nombre();
    }

    /** @return list<string> */
    private function lista(): array
    {
        return array_map(fn ($p) => $p->nombre(), app(PeriodosPorCorte::class)->lista());
    }

    public function test_sin_cortes_es_el_ano_calendario(): void
    {
        $this->assertSame(['Enero a diciembre 2026', 'Enero a diciembre 2025'], $this->lista());
        // Los cortes de otra iglesia no cuentan.
        $this->corte('2026-06-01', tenantId: \App\Models\Tenant::where('id', '!=', $this->iglesia->id)->firstOrFail()->id);
        $this->assertSame('Enero a diciembre 2026', $this->nombre('2026-12-23'));
    }

    public function test_un_corte_de_enero_programado_deja_enero_a_diciembre(): void
    {
        $this->corte('2027-01-01');

        $this->assertSame('Enero a diciembre 2026', $this->nombre('2026-12-31'));
        $this->assertSame('Enero a diciembre 2027', $this->nombre('2027-01-01'));
        $this->assertSame('2026', app(PeriodosPorCorte::class)->de()->sufijoArchivo());
    }

    public function test_un_corte_de_diciembre_va_de_diciembre_a_noviembre_tambien_hacia_atras_y_adelante(): void
    {
        $this->corte('2026-03-01', abrePeriodo: false); // el ajuste de marzo no parte el periodo
        $this->corte('2026-12-01');

        $this->assertSame('Diciembre 2025 a noviembre 2026', $this->nombre('2026-11-30'));
        $this->assertSame('Diciembre 2026 a noviembre 2027', $this->nombre('2026-12-01'));
        $this->assertSame('Diciembre 2027 a noviembre 2028', $this->nombre('2028-02-10'));
        $this->assertSame(['Diciembre 2026 a noviembre 2027', 'Diciembre 2025 a noviembre 2026'], $this->lista());
    }

    public function test_un_corte_a_mitad_del_periodo_lo_termina(): void
    {
        $this->corte('2026-01-01');
        $this->corte('2026-07-01');

        $this->assertSame('Enero a junio 2026', $this->nombre('2026-05-15'));
        $this->assertSame('Julio 2026 a junio 2027', $this->nombre('2026-12-23'));
    }

    public function test_el_reporte_general_se_elige_por_corte(): void
    {
        $this->corte('2026-12-01');

        // El corte en curso acaba de empezar: la pantalla señala el que ya cerro.
        $this->get(route('reportes.general'))->assertOk()
            ->assertSee('Diciembre 2026 a noviembre 2027 (en curso)')
            ->assertSee('Este corte acaba de empezar');

        $this->get(route('reportes.general', ['corte' => '2025-12']))->assertOk()
            ->assertSee('Del 1 de diciembre de 2025 al 30 de noviembre de 2026')
            ->assertDontSee('todavía no termina')
            ->assertDontSee('Este corte acaba de empezar')
            // 99.999 de diciembre 2025 + 68.825,50 + 15.000 + 48.000,75 + 99.999 de noviembre
            ->assertSee('₡331,824');

        $excel = $this->get(route('reportes.general.excel', ['corte' => '2025-12']))->assertOk();
        $this->assertStringContainsString('reporte-general-diciembre-2025-a-noviembre-2026.xlsx', $excel->headers->get('Content-Disposition'));
        $ana = $this->leerExcel($excel->getContent())->getSheetByName('Ana Mora')->toArray(null, false, false);
        $this->assertSame('Diciembre 2025', $ana[6][0]);
        $this->assertSame('Noviembre 2026', $ana[17][0]);
        $this->assertSame('Total', $ana[18][0]);
        $pdf = $this->get(route('reportes.general.persona', [$this->ana, 'pdf', 'corte' => '2025-12']))->assertOk();
        $this->assertSame(1, $this->paginasDelPdf($pdf->getContent()));
        $this->assertStringContainsString('Del 1 de diciembre de 2025 al 30 de noviembre de 2026', $this->textoDelPdf($pdf->getContent()));
    }

    public function test_todas_las_salidas_por_persona_usan_el_corte_en_curso(): void
    {
        $this->corte('2025-12-01');
        Carbon::setTestNow('2026-11-10 10:00:00'); // diciembre 2025 a noviembre 2026, en curso
        $total = 331824.25;

        $this->assertEquals($total, app(InformePersonaService::class)->datos($this->ana)['total_dado']);
        // La ruta publica de WhatsApp no tiene sesion: el corte sale de la iglesia de la persona.
        app()->forgetInstance('current_tenant');
        auth()->logout();
        $this->assertEquals($total, app(InformePersonaService::class)->datos($this->ana)['total_dado']);
        app()->instance('current_tenant', $this->iglesia);
        $this->actingAs($this->admin);

        $this->assertSame('2025-12-01', EntradaPeriodo::desde([])->periodo->desde->toDateString());
        $this->assertSame('2025-12-01', EntradaPeriodo::desde([], EntradaPeriodo::CORTE)->periodo->desde->toDateString());
        $this->assertSame(['periodo' => 'corte', 'corte' => '2026-11-10'], EntradaPeriodo::desde([], EntradaPeriodo::CORTE)->aParametros());
        $this->assertSame('2026-01-01', EntradaPeriodo::desde(['anio' => 2026])->periodo->desde->toDateString(), 'lo que se elige a mano se respeta');

        $this->get(route('personas.show', $this->ana))->assertSee('₡331,824.25')->assertSee('Dado del 01/12/2025 al 10/11/2026');
        $this->get(route('compromisos.show', $this->ana))->assertOk()->assertSee('Diciembre 2025 a noviembre 2026');
        $this->assertStringContainsString('331,824', $this->textoDelPdf($this->get(route('personas.reporte-pdf', ['accion' => 'ver']))->assertOk()->getContent()));
        $this->get(route('personas.index'))->assertSee('Diciembre 2025 - Noviembre 2026');
    }

    public function test_compromisos_deja_ver_el_corte_anterior(): void
    {
        $this->corte('2026-12-01');

        $this->get(route('compromisos.show', $this->ana))->assertOk()->assertSee('Del 1 de diciembre al 23 de diciembre de 2026');
        $this->get(route('compromisos.show', ['persona' => $this->ana, 'corte' => '2025-12']))->assertOk()->assertSee('Del 1 de diciembre de 2025 al 30 de noviembre de 2026');
    }
}
