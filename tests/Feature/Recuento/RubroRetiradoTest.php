<?php

namespace Tests\Feature\Recuento;

use App\Models\Tenant;
use App\Models\TenantCategory;
use App\Services\Reportes\Exportaciones\ResumenIngresosPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConIglesia;
use Tests\Support\ConRecuento;
use Tests\TestCase;

/**
 * IBBSC deja de usar «Micro» desde los cultos de diciembre 2026 (retirada_desde = 2026-12-01). Los cultos de
 * diciembre en adelante no lo muestran; noviembre y antes lo siguen mostrando con sus montos.
 */
class RubroRetiradoTest extends TestCase
{
    use ConIglesia, ConRecuento, RefreshDatabase;

    private Tenant $iglesia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iglesia = $this->crearIglesia();
        TenantCategory::where('tenant_id', $this->iglesia->id)->where('slug', 'micro')->update(['retirada_desde' => '2026-12-01']);
    }

    public function test_los_cultos_desde_la_fecha_de_retiro_no_ofrecen_el_rubro(): void
    {
        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $diciembre = $this->crearCulto($this->iglesia, '2026-12-06');

        $this->actingAs($admin)->get(route('recuento.create', ['culto_id' => $diciembre->id]))
            ->assertOk()
            ->assertSee('id="monto_diezmo"', false)
            ->assertDontSee('id="monto_micro"', false);
    }

    public function test_los_cultos_anteriores_siguen_mostrando_el_rubro_y_sus_montos(): void
    {
        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $noviembre = $this->crearCulto($this->iglesia, '2026-11-29');
        $this->crearSobreEn($noviembre, $this->crearPersonaDe($this->iglesia), ['diezmo' => 10000, 'micro' => 5000]);

        $this->actingAs($admin)->get(route('recuento.create', ['culto_id' => $noviembre->id]))
            ->assertOk()
            ->assertSee('id="monto_micro"', false);

        $this->actingAs($admin)->get(route('recuento.culto', $noviembre))
            ->assertOk()
            ->assertSee('Micro');

        // La hoja de resumen de noviembre lleva su columna
        $hoja = app(ResumenIngresosPdf::class);
        $datos = $hoja->datos($hoja->cultos([$noviembre->id]), 'noviembre');
        $this->assertContains('micro', $datos['categories']->pluck('slug')->all());
        $this->assertEquals(5000, $datos['registros'][0]['micro']);
    }

    public function test_corregir_un_sobre_viejo_conserva_el_monto_aunque_el_rubro_este_retirado_o_inactivo(): void
    {
        TenantCategory::where('tenant_id', $this->iglesia->id)->where('slug', 'micro')->update(['activa' => false]);
        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $culto = $this->crearCulto($this->iglesia, '2026-12-06');
        $sobre = $this->crearSobreEn($culto, $this->crearPersonaDe($this->iglesia), ['diezmo' => 10000, 'micro' => 5000]);

        $this->actingAs($admin)->get(route('recuento.edit', $sobre))
            ->assertOk()
            ->assertSee('id="monto_micro"', false)
            ->assertSee('value="5000', false);

        $this->actingAs($admin)->put(route('recuento.update', $sobre), [
            'persona_id' => $sobre->persona_id,
            'metodo_pago' => 'efectivo',
            'detalles' => [['categoria' => 'diezmo', 'monto' => 12000], ['categoria' => 'micro', 'monto' => 5000]],
        ])->assertRedirect(route('recuento.culto', $culto));

        $sobre->refresh()->load('detalles');
        $this->assertEquals(17000, (float) $sobre->total_declarado);
        $this->assertEquals(5000, (float) $sobre->detalles->firstWhere('categoria', 'micro')->monto);
    }
}
