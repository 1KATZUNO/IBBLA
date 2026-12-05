<?php

namespace Tests\Feature\Recuento;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Support\ResumenCulto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConIglesia;
use Tests\Support\ConRecuento;
use Tests\TestCase;

/**
 * Pedido de IBBSC (04/12): la firma que acompana a la de los tesoreros no es la del pastor sino la de quien recibe
 * el efectivo. Cada instalacion le pone su nombre con IBBLA_FIRMA_PASTOR_ETIQUETA; sin ella sigue «Pastor».
 */
class EtiquetaFirmaPastorTest extends TestCase
{
    use ConIglesia, ConRecuento, RefreshDatabase;

    private Tenant $iglesia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iglesia = $this->crearIglesia();
    }

    public function test_sin_configurar_la_firma_se_llama_pastor(): void
    {
        config(['ibbla.firmas.etiqueta_pastor' => null]);
        $this->assertSame('Pastor', etiqueta_firma_pastor());

        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $culto = $this->crearCulto($this->iglesia, '2026-11-29');

        $this->actingAs($admin)->get(route('recuento.culto', $culto))
            ->assertOk()
            ->assertSee('>Pastor</label>', false)
            ->assertDontSee('Responsable del efectivo');
    }

    public function test_la_instalacion_le_pone_otro_nombre_en_pantalla_y_pdf(): void
    {
        config(['ibbla.firmas.etiqueta_pastor' => 'Responsable del efectivo']);

        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $culto = $this->crearCulto($this->iglesia, '2026-11-29');

        $this->actingAs($admin)->get(route('recuento.culto', $culto))
            ->assertOk()
            ->assertSee('>Responsable del efectivo</label>', false)
            ->assertDontSee('>Pastor</label>', false);

        // El PDF del recuento pone el nombre bajo la linea de esa firma (misma vista y datos que pdfRecuento)
        $culto->load(['sobres.persona', 'sobres.detalles', 'ofrendasSueltas', 'egresos', 'totales', 'cerradoPor:id,name']);
        $categorias = tenant_categories()->where('es_ofrenda_suelta', false)->values();
        $html = view('pdfs.recuento-individual', [
            'culto' => $culto,
            'categories' => $categorias,
            'resumen' => ResumenCulto::calcular($culto->sobres, $culto->ofrendasSueltas, $culto->egresos, $categorias, ResumenCulto::tipoCambioDelCulto($culto)),
            'transferenciasOnly' => false,
        ] + tenant_pdf_data())->render();
        $this->assertStringContainsString('<div class="cargo">Responsable del efectivo</div>', $html);
        $this->assertStringNotContainsString('<div class="cargo">Pastor</div>', $html);
    }

    public function test_la_auditoria_de_la_correccion_usa_el_nombre_de_la_instalacion(): void
    {
        config(['ibbla.firmas.etiqueta_pastor' => 'Responsable del efectivo']);

        $tesorero = $this->crearUsuario($this->iglesia, 'tesorero');
        $culto = $this->crearCulto($this->iglesia, '2026-11-29', 'domingo', true, $tesorero);
        $culto->update(['firma_pastor' => 'Ana Mora', 'firma_pastor_imagen' => 'data:image/png;base64,AAA']);

        $this->actingAs($tesorero)->post(route('recuento.firmas.update', $culto), ['firma_pastor' => 'Ana Mora Solís', 'firma_pastor_imagen' => 'data:image/png;base64,AAA'])
            ->assertSessionHas('success');

        $log = AuditLog::where('action', 'Corregir firmas del recuento')->firstOrFail();
        $this->assertSame('Responsable del efectivo', json_decode($log->details, true)['cambios'][0]['firma']);
    }
}
