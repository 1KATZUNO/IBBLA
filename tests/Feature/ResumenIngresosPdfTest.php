<?php

namespace Tests\Feature;

use App\Models\Culto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConIglesia;
use Tests\TestCase;

/**
 * Resumen de ingresos con firmas (el reporte de una hoja que usaba IBBSC): lo sacan administrador y tesorero
 * desde Reportes > Cultos, con el rango de fechas elegido.
 */
class ResumenIngresosPdfTest extends TestCase
{
    use ConIglesia;
    use RefreshDatabase;

    public function test_el_administrador_y_el_tesorero_sacan_el_resumen_en_pdf(): void
    {
        $iglesia = $this->crearIglesia();
        Culto::create(['tenant_id' => $iglesia->id, 'fecha' => '2026-11-22', 'hora' => '10:00', 'tipo_culto' => 'domingo',
            'firma_pastor' => 'Quien Deposita', 'firmas_tesoreros' => ['Tesorero Uno']]);
        $rango = ['fecha_inicio' => '2026-11-18', 'fecha_fin' => '2026-11-22'];

        foreach (['admin', 'tesorero'] as $rol) {
            $respuesta = $this->actingAs($this->crearUsuario($iglesia, $rol))
                ->get(route('ingresos-asistencia.pdf-resumen', $rango + ['accion' => 'ver']));
            $respuesta->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $respuesta->getContent());
        }

        $descarga = $this->actingAs($this->crearUsuario($iglesia, 'admin'))->get(route('ingresos-asistencia.pdf-resumen', $rango));
        $descarga->assertOk();
        $this->assertStringContainsString('resumen_ingresos_2026-11-18.pdf', (string) $descarga->headers->get('content-disposition'));
    }

    public function test_un_miembro_no_puede_sacarlo_y_sin_sesion_pide_entrar(): void
    {
        $iglesia = $this->crearIglesia();

        $this->get(route('ingresos-asistencia.pdf-resumen'))->assertRedirect(route('login'));
        $this->actingAs($this->crearUsuario($iglesia, 'miembro'))->get(route('ingresos-asistencia.pdf-resumen'))->assertForbidden();
    }

    public function test_la_pantalla_de_cultos_ofrece_el_resumen_con_firmas(): void
    {
        $iglesia = $this->crearIglesia();

        $this->actingAs($this->crearUsuario($iglesia, 'admin'))->get(route('reportes.cultos'))
            ->assertOk()->assertSee('Resumen con firmas (PDF)')->assertSee('ingresos-asistencia/pdf-resumen', false);
    }
}
