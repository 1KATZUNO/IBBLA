<?php

namespace Tests\Feature\Recuento;

use App\Models\Tenant;
use App\Models\TenantCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConIglesia;
use Tests\Support\ConRecuento;
use Tests\TestCase;

/**
 * IBBSC retiro el rubro «Micro» (06/12/2026): se desactiva y deja de ofrecerse, pero los sobres viejos que lo
 * tienen no pueden perder ese monto al corregirlos (update rehace todas las lineas del sobre).
 */
class RubroRetiradoTest extends TestCase
{
    use ConIglesia, ConRecuento, RefreshDatabase;

    private Tenant $iglesia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iglesia = $this->crearIglesia();
        TenantCategory::where('tenant_id', $this->iglesia->id)->where('slug', 'micro')->update(['activa' => false]);
    }

    public function test_un_sobre_nuevo_no_ofrece_el_rubro_retirado(): void
    {
        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $culto = $this->crearCulto($this->iglesia, '2026-12-06');

        $this->actingAs($admin)->get(route('recuento.create', ['culto_id' => $culto->id]))
            ->assertOk()
            ->assertSee('id="monto_diezmo"', false)
            ->assertDontSee('id="monto_micro"', false);
    }

    public function test_corregir_un_sobre_viejo_conserva_el_monto_del_rubro_retirado(): void
    {
        $admin = $this->crearUsuario($this->iglesia, 'admin');
        $culto = $this->crearCulto($this->iglesia, '2026-11-29');
        $sobre = $this->crearSobreEn($culto, $this->crearPersonaDe($this->iglesia), ['diezmo' => 10000, 'micro' => 5000]);

        $this->actingAs($admin)->get(route('recuento.edit', $sobre))
            ->assertOk()
            ->assertSee('id="monto_micro"', false)
            ->assertSee('value="5000', false);

        // Lo que manda el formulario: una linea por rubro mostrado, el retirado incluido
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
