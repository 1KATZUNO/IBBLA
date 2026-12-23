<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Persona;
use App\Services\Reportes\AuditoriaReportes;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarioReportes;
use Tests\Concerns\LeeReportes;
use Tests\TestCase;

/**
 * «Reporte general y por persona»: la pantalla, el Excel (General + una hoja por persona), el PDF
 * general, el PDF con una hoja por persona y las descargas de una sola persona. Hoy simulado:
 * 20/03/2026; escenario en CreaEscenarioReportes. Que las cifras sean las de las demas salidas lo
 * vigila ContratoReportesTest.
 */
class ReporteGeneralTest extends TestCase
{
    use CreaEscenarioReportes;
    use LeeReportes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-20 10:00:00');
        $this->crearEscenarioReportes();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_la_pantalla_ofrece_las_descargas_y_lista_a_cada_persona(): void
    {
        $this->crearPersona('Sin Nada', '1111-2222');

        $this->get(route('reportes.general'))->assertOk()
            ->assertSee('Del 1 de enero al 20 de marzo de 2026')
            ->assertSee('Marzo todavía no termina')
            ->assertSeeInOrder(['Ana Mora', '₡68,826', 'Le falta ₡10,175', 'Beto Rojas', 'Sin promesa', 'Carla Solano'])
            ->assertSee(route('reportes.general.excel', ['corte' => '2026-01']))
            ->assertSee(route('reportes.general.persona', ['persona' => $this->ana->id, 'formato' => 'pdf', 'corte' => '2026-01']))
            ->assertDontSee('Sin Nada')
            ->assertDontSee('Zoe Ajena')
            ->assertDontSee('Diego Inactivo');
    }

    public function test_el_enlace_viejo_lleva_a_la_pantalla_nueva(): void
    {
        $this->get('/personas/reporte-general?accion=ver')->assertRedirect('/reportes/general');
    }

    public function test_el_excel_trae_el_general_y_una_hoja_por_persona_enlazadas(): void
    {
        $respuesta = $this->get(route('reportes.general.excel'))->assertOk();
        $this->assertStringContainsString('reporte-general-2026.xlsx', $respuesta->headers->get('Content-Disposition'));

        $libro = $this->leerExcel($respuesta->getContent());
        $this->assertSame(['General', 'Ana Mora', 'Beto Rojas', 'Carla Solano'], $libro->getSheetNames());

        $general = $libro->getSheetByName('General');
        $this->assertSame('Ana Mora', $general->getCell('A7')->getValue());
        $this->assertStringContainsString("'Ana Mora'!A1", $general->getCell('A7')->getHyperlink()->getUrl());
        $this->assertSame('TOTAL', $general->getCell('A10')->getValue());

        $ana = $libro->getSheetByName('Ana Mora')->toArray(null, false, false);
        $this->assertSame('← Volver al general', $ana[0][0]);
        $this->assertSame('Del 1 de enero al 20 de marzo de 2026. Montos en colones.', $ana[2][0]);
        $this->assertSame(['Mes', 'Diezmo', 'Misiones', 'Seminario', 'Construcción', 'CAMPA', 'Total del mes'], array_slice($ana[5], 0, 7));
        $this->assertEquals(['Enero', 30000, 10000.5, 0, 0, 0, 40000.5], array_slice($ana[6], 0, 7));
        $this->assertEquals(['Total', 30000, 30200.5, 3625, 2000, 3000, 68825.5], array_slice($ana[9], 0, 7));
        $this->assertContains('Sus promesas', array_column($ana, 0));
        $this->assertNotContains('Sus promesas', array_column($libro->getSheetByName('Beto Rojas')->toArray(null, false, false), 0));

        // Ni una celda ni un formato con el simbolo: es lo que otros programas cambian por «?».
        foreach ($libro->getAllSheets() as $hoja) {
            $this->assertStringNotContainsString('₡', json_encode($hoja->toArray(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_los_nombres_que_excel_no_admite_o_se_repiten_tienen_su_hoja(): void
    {
        $largo = 'María de los Ángeles Fernández Villalobos';
        foreach ([$largo, $largo, 'ana mora', 'Pérez/Solís [hija]', 'General'] as $i => $nombre) {
            $persona = Persona::create(['nombre' => $nombre, 'activo' => true, 'tenant_id' => $this->iglesia->id]);
            $this->promesa($persona, 'misiones', 1000 + $i, 'mensual');
        }

        $nombres = $this->leerExcel($this->get(route('reportes.general.excel'))->assertOk()->getContent())->getSheetNames();

        $this->assertCount(9, $nombres);
        $this->assertCount(9, array_unique(array_map('mb_strtolower', $nombres)));
        $this->assertLessThanOrEqual(31, max(array_map('mb_strlen', $nombres)));
        $this->assertContains('Pérez Solís hija', $nombres);
        $this->assertContains('General (2)', $nombres);
    }

    public function test_el_pdf_general_es_corto_y_sin_simbolo_de_moneda(): void
    {
        $respuesta = $this->get(route('reportes.general.pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', $respuesta->headers->get('Content-Disposition'));
        $this->assertStringContainsString('reporte-general-2026.pdf', $respuesta->headers->get('Content-Disposition'));

        $texto = $this->textoDelPdf($respuesta->getContent());
        $this->assertSame(1, $this->paginasDelPdf($respuesta->getContent()));
        foreach (['Ana Mora', '68,826', 'Le falta 10,175', 'Beto Rojas', 'Sin promesa', 'Montos en colones'] as $esperado) {
            $this->assertStringContainsString($esperado, $texto);
        }
        $this->assertStringNotContainsString('₡', $texto);
        $this->assertStringNotContainsString('Diego', $texto);
        $this->assertStringContainsString('inline', $this->get(route('reportes.general.pdf', ['accion' => 'ver']))->headers->get('Content-Disposition'));

        $detalles = json_decode(AuditLog::where('action', AuditoriaReportes::ACCION)->first()->details, true);
        $this->assertSame(['reporte-general', 'pdf', 3], [$detalles['reporte'], $detalles['formato'], $detalles['personas']]);
    }

    public function test_el_pdf_por_persona_trae_una_hoja_para_cada_una(): void
    {
        $pdf = $this->get(route('reportes.general.pdf-personas'))->assertOk()->getContent();

        $this->assertSame(4, $this->paginasDelPdf($pdf)); // indice + 3 personas
        $this->assertStringNotContainsString('₡', $this->textoDelPdf($pdf));
    }

    public function test_se_descarga_el_de_una_sola_persona_en_pdf_y_en_excel(): void
    {
        $pdf = $this->get(route('reportes.general.persona', [$this->ana, 'pdf']))->assertOk();
        $this->assertStringContainsString('ana-mora-2026.pdf', $pdf->headers->get('Content-Disposition'));
        $this->assertSame(1, $this->paginasDelPdf($pdf->getContent()));
        $this->assertStringContainsString('Le falta', $this->textoDelPdf($pdf->getContent()));
        $this->assertStringNotContainsString('Carla', $this->textoDelPdf($pdf->getContent()));

        $excel = $this->get(route('reportes.general.persona', [$this->ana, 'excel']))->assertOk();
        $this->assertStringContainsString('ana-mora-2026.xlsx', $excel->headers->get('Content-Disposition'));
        $libro = $this->leerExcel($excel->getContent());
        $this->assertSame(1, $libro->getSheetCount());
        $this->assertSame('Ana Mora', $libro->getSheet(0)->getCell('A1')->getValue());

        // La de otra iglesia no se puede pedir.
        $ajena = Persona::withoutGlobalScopes()->where('nombre', 'Zoe Ajena')->firstOrFail();
        $this->get(route('reportes.general.persona', [$ajena->id, 'pdf']))->assertNotFound();
    }

    public function test_las_personas_inactivas_solo_entran_si_se_piden(): void
    {
        $inactiva = Persona::where('nombre', 'Diego Inactivo')->firstOrFail();
        $this->crearSobre($this->crearCulto('2026-02-22'), $inactiva, ['misiones' => 4000]);

        $this->get(route('reportes.general'))->assertSee('Hay 1 persona inactiva que dio en estas fechas')->assertDontSee('Diego Inactivo');
        $this->get(route('reportes.general', ['inactivas' => 1]))->assertSee('Diego Inactivo')->assertDontSee('Hay 1 persona inactiva');
        $this->assertContains('Diego Inactivo', $this->leerExcel($this->get(route('reportes.general.excel', ['inactivas' => 1]))->getContent())->getSheetNames());
    }

    public function test_en_enero_se_puede_bajar_el_ano_anterior_completo(): void
    {
        Carbon::setTestNow('2027-01-05 10:00:00');

        $this->get(route('reportes.general', ['corte' => '2026-01']))->assertOk()
            ->assertSee('Del 1 de enero al 31 de diciembre de 2026')
            ->assertDontSee('todavía no termina')
            // 68.825,50 + 15.000 + 48.000,75 + 99.999 de noviembre
            ->assertSee('₡231,825');
        $this->assertStringContainsString('reporte-general-2026.pdf', $this->get(route('reportes.general.pdf', ['corte' => '2026-01']))->headers->get('Content-Disposition'));
        // Un corte que no se ofrece cae en el actual.
        $this->get(route('reportes.general', ['corte' => '1990-01']))->assertOk()->assertSee('de 2027');
    }

    public function test_sin_datos_lo_dice(): void
    {
        Carbon::setTestNow('2024-05-05 10:00:00');
        \App\Models\Promesa::query()->delete();

        $this->get(route('reportes.general'))->assertOk()->assertSee('No hay aportes ni promesas en este corte (Enero a diciembre 2024)');
        $this->get(route('reportes.general.pdf'))->assertOk();
        $this->get(route('reportes.general.excel'))->assertOk();
    }
}
