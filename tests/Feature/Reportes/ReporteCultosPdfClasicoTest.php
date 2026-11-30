<?php

namespace Tests\Feature\Reportes;

use App\Models\AuditLog;
use App\Models\Culto;
use App\Models\Egreso;
use App\Models\OfrendaSuelta;
use App\Services\Reportes\AuditoriaReportes;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\Concerns\CreaEscenarioReportes;
use Tests\TestCase;

/**
 * Interruptor ibbla.reportes.cultos_pdf_clasico (IBBLA_CULTOS_PDF_CLASICO en el .env de una instalacion): quien lo
 * enciende (IBBSC) recibe en «Ver PDF» y «Descargar PDF» del Reporte de cultos su hoja de siempre, el «Resumen de
 * ingresos» con firmas, con los mismos cultos de la pantalla. Apagado, como en ibbla.eu, no cambia nada.
 */
class ReporteCultosPdfClasicoTest extends TestCase
{
    use CreaEscenarioReportes;
    use RefreshDatabase;

    private const FEBRERO = ['fecha_inicio' => '2026-02-01', 'fecha_fin' => '2026-02-28'];

    private const PRIMER_TRIMESTRE = ['fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-03-31'];

    /** Lo que recibio la vista de la hoja clasica en la ultima peticion (null = no se dibujo). */
    private ?array $hoja = null;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-15 10:00:00');
        $this->crearEscenarioReportes();
        View::composer('pdfs.resumen-ingresos', function ($vista) {
            $this->hoja = $vista->getData();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_apagado_por_defecto_el_pdf_sigue_siendo_el_de_la_plantilla_comun(): void
    {
        $this->assertFalse(config('ibbla.reportes.cultos_pdf_clasico'));
        $this->assertStringContainsString("env('IBBLA_CULTOS_PDF_CLASICO', false)", file_get_contents(config_path('ibbla.php')));

        $pdf = $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::FEBRERO + ['accion' => 'ver']))->assertOk();

        $this->assertNull($this->hoja, 'Con el interruptor apagado no se dibuja la hoja clásica');
        $this->assertSame('inline; filename=reporte_cultos_2026-02-01_a_2026-02-28.pdf', $pdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $auditoria = json_decode(AuditLog::where('action', AuditoriaReportes::ACCION)->sole()->details, true);
        $this->assertSame(3, $auditoria['cultos']);
        $this->assertArrayNotHasKey('hoja', $auditoria);
    }

    public function test_encendido_ver_y_descargar_entregan_el_resumen_con_firmas_del_mismo_rango(): void
    {
        config(['ibbla.reportes.cultos_pdf_clasico' => true]);

        // Lo que complica un culto: transferencia, suelto, egreso y firmas
        $culto = Culto::whereDate('fecha', '2026-02-15')->firstOrFail();
        $this->crearSobre($culto, $this->carla, ['diezmo' => 12345.67])->update(['metodo_pago' => 'transferencia']);
        OfrendaSuelta::create(['culto_id' => $culto->id, 'monto' => 1500.25, 'moneda' => 'CRC', 'metodo_pago' => 'efectivo']);
        Egreso::create(['culto_id' => $culto->id, 'monto' => 2000, 'moneda' => 'CRC']);
        $culto->update(['firma_pastor' => 'Quien Deposita', 'firmas_tesoreros' => ['Tesorero Uno']]);

        $pantalla = $this->actingAs($this->admin)->get(route('reportes.cultos', self::FEBRERO))->assertOk();
        $totalEnPantalla = $pantalla->viewData('reporte')->totales()['total'];

        $ver = $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::FEBRERO + ['accion' => 'ver']))->assertOk();

        $this->assertSame('application/pdf', $ver->headers->get('Content-Type'));
        $this->assertSame('inline; filename=resumen_ingresos_2026-02-01.pdf', $ver->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $ver->getContent());

        // La hoja: los tres cultos de febrero, con las mismas cifras que la pantalla
        $this->assertNotNull($this->hoja, 'Con el interruptor encendido sale la hoja clásica');
        $this->assertSame('01/02/2026 al 28/02/2026', $this->hoja['periodoTexto']);
        $this->assertSame(['01/02/2026', '08/02/2026', '15/02/2026'], array_column($this->hoja['registros'], 'fecha'));
        $this->assertSame(3, $this->hoja['cantidadCultos']);
        $this->assertSame(4, $this->hoja['cantidadSobres']);
        // Efectivo: 15.000 + $20 a 510 + 25.000 en sobres, + 1.500,25 de suelto - 2.000 de egresos
        $this->assertEqualsWithDelta(15000 + 10200 + 25000 + 1500.25 - 2000, $this->hoja['totalEfectivo'], 0.001);
        $this->assertEqualsWithDelta(12345.67, $this->hoja['totalTransferencias'], 0.001);
        $this->assertEqualsWithDelta(62045.92, $this->hoja['totalGeneral'], 0.001);
        $this->assertEqualsWithDelta($totalEnPantalla, $this->hoja['totalGeneral'], 0.001, 'El total de la hoja es el «Total del rango» de la pantalla');
        $this->assertSame(
            [['Tesorero Uno', 'Tesorero'], ['Quien Deposita', 'Recibido por · deposita en banco']],
            array_map(fn (array $f) => [$f['nombre'], $f['rol']], $this->hoja['firmas']),
        );

        // Descargar: la misma hoja, como archivo adjunto. La saca también el tesorero
        $this->hoja = null;
        $descarga = $this->actingAs($this->crearUsuarioConRol('tesorero'))->get(route('reportes.cultos.pdf', self::FEBRERO + ['accion' => 'descargar']))->assertOk();

        $this->assertSame('attachment; filename=resumen_ingresos_2026-02-01.pdf', $descarga->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $descarga->getContent());
        $this->assertSame(3, $this->hoja['cantidadCultos']);

        // Las dos descargas quedan auditadas como PDF del reporte de cultos, anotando que fue la hoja clásica
        $auditorias = AuditLog::where('action', AuditoriaReportes::ACCION)->get()->map(fn ($a) => json_decode($a->details, true));
        $this->assertCount(2, $auditorias);
        foreach ($auditorias as $auditoria) {
            $this->assertSame(['cultos', 'pdf', 3, 'resumen-ingresos'], [$auditoria['reporte'], $auditoria['formato'], $auditoria['cultos'], $auditoria['hoja']]);
            $this->assertEqualsWithDelta(62045.92, $auditoria['total'], 0.001);
        }
    }

    public function test_encendido_usa_el_rango_que_resolvio_el_filtro_aunque_no_vengan_fechas_escritas(): void
    {
        config(['ibbla.reportes.cultos_pdf_clasico' => true]);

        // Periodo predefinido (mes y año): todo febrero
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', ['mes' => 2, 'año' => 2026]))->assertOk();
        $this->assertSame('01/02/2026 al 28/02/2026', $this->hoja['periodoTexto']);
        $this->assertSame(3, $this->hoja['cantidadCultos']);

        // Sin nada en la URL: el mes actual, como la pantalla (y no todos los cultos de la historia). Sin «accion» se ve
        $this->hoja = null;
        $mesActual = $this->actingAs($this->admin)->get(route('reportes.cultos.pdf'))->assertOk();
        $this->assertSame('inline; filename=resumen_ingresos_2026-10-01.pdf', $mesActual->headers->get('Content-Disposition'));
        $this->assertSame('01/10/2026 al 31/10/2026', $this->hoja['periodoTexto']);
        $this->assertSame(['04/10/2026'], array_column($this->hoja['registros'], 'fecha'));

        // Más de un año: el mismo recorte de la pantalla (un año desde el inicio)
        $this->hoja = null;
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', ['fecha_inicio' => '2025-12-01', 'fecha_fin' => '2027-06-30']))->assertOk();
        $this->assertSame('01/12/2025 al 01/12/2026', $this->hoja['periodoTexto']);
        $this->assertSame(14, $this->hoja['cantidadCultos'], 'El de diciembre de 2025 y los 13 de 2026');
    }

    public function test_encendido_lleva_solo_los_tipos_y_los_cultos_elegidos_en_el_filtro(): void
    {
        config(['ibbla.reportes.cultos_pdf_clasico' => true]);

        // Todo el trimestre: los 8 cultos de esta iglesia (el de la otra no entra)
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::PRIMER_TRIMESTRE))->assertOk();
        $this->assertSame(8, $this->hoja['cantidadCultos']);

        // Solo domingos: el culto del miércoles 04/03 queda fuera
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::PRIMER_TRIMESTRE + ['tipos' => ['domingo']]))->assertOk();
        $this->assertSame(7, $this->hoja['cantidadCultos']);
        $this->assertNotContains('04/03/2026', array_column($this->hoja['registros'], 'fecha'));

        // Un culto elegido: solo ese
        $miercoles = Culto::whereDate('fecha', '2026-03-04')->firstOrFail();
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::PRIMER_TRIMESTRE + ['cultos' => [$miercoles->id]]))->assertOk();
        $this->assertSame(['04/03/2026'], array_column($this->hoja['registros'], 'fecha'));
    }

    public function test_encendido_los_cultos_del_mismo_dia_salen_en_el_orden_en_que_se_registraron(): void
    {
        config(['ibbla.reportes.cultos_pdf_clasico' => true]);

        // Como en IBBSC: la hora de la tarde quedó guardada sin formato de 24 horas, y por hora saldría primero
        $manana = $this->crearCulto('2026-05-03');
        $manana->update(['hora' => '09:30:00']);
        $tarde = $this->crearCulto('2026-05-03', 'domingo_pm');
        $tarde->update(['hora' => '05:30:00']);
        $this->crearSobre($manana, $this->ana, ['diezmo' => 1000]);
        $this->crearSobre($tarde, $this->ana, ['diezmo' => 2000]);

        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', ['fecha_inicio' => '2026-05-03', 'fecha_fin' => '2026-05-03']))->assertOk();

        $this->assertEqualsWithDelta([1000.0, 2000.0], array_column($this->hoja['registros'], 'total'), 0.001, 'Primero el culto de la mañana');
    }

    public function test_encendido_no_abre_el_pdf_a_quien_no_puede_ver_el_reporte_y_el_excel_sigue_igual(): void
    {
        config(['ibbla.reportes.cultos_pdf_clasico' => true]);

        $this->get(route('reportes.cultos.pdf', self::FEBRERO))->assertRedirect(route('login'));
        $this->actingAs($this->crearUsuarioConRol('asistente'))->get(route('reportes.cultos.pdf', self::FEBRERO))->assertForbidden();
        $this->actingAs($this->crearUsuarioConRol('miembro'))->get(route('reportes.cultos.pdf', self::FEBRERO))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reportes.cultos.pdf', self::FEBRERO + ['accion' => 'imprimir']))->assertSessionHasErrors('accion');
        $this->assertNull($this->hoja);

        $excel = $this->actingAs($this->admin)->get(route('reportes.cultos.excel', self::FEBRERO))->assertOk();
        $this->assertStringContainsString('reporte_cultos_2026-02-01_a_2026-02-28.xlsx', $excel->headers->get('Content-Disposition'));
    }
}
