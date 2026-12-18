<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dos cajas venden el mismo producto: cada venta descuenta el lote que vence primero (FEFO)
 * y, cuando ese lote no alcanza, completa con el siguiente. Es el caso de la demo en vivo.
 */
class DosCajasFefoTest extends TestCase
{
    use RefreshDatabase;

    public function test_dos_cajas_venden_el_mismo_producto_y_ambas_respetan_fefo(): void
    {
        $bodeguero = User::factory()->bodeguero()->create();
        $caja1 = User::factory()->vendedor()->create(['name' => 'Caja 1']);
        $caja2 = User::factory()->vendedor()->create(['name' => 'Caja 2']);
        $producto = Producto::factory()->create(['precio_venta' => 990]);

        $this->actingAs($bodeguero)->post('/recepciones', [
            'proveedor_id' => Proveedor::factory()->create(['activo' => true])->id,
            'numero_documento' => 'F-2001',
            'lineas' => [
                ['producto_id' => $producto->id, 'cantidad' => 3, 'codigo_lote' => 'LOTE-B', 'fecha_vencimiento' => today()->addDays(60)->toDateString(), 'costo_unitario' => 600],
                ['producto_id' => $producto->id, 'cantidad' => 3, 'codigo_lote' => 'LOTE-A', 'fecha_vencimiento' => today()->addDays(5)->toDateString(), 'costo_unitario' => 600],
            ],
        ])->assertSessionHasNoErrors();

        // Caja 1 vende 2: salen del LOTE-A, que vence primero (aunque se recibió después)
        $this->actingAs($caja1)->post('/ventas', ['medio_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'cantidad' => 2]]])
            ->assertSessionHasNoErrors();
        // Caja 2 vende 2: queda 1 en el LOTE-A, así que completa con 1 del LOTE-B
        $this->actingAs($caja2)->post('/ventas', ['medio_pago' => 'debito', 'items' => [['producto_id' => $producto->id, 'cantidad' => 2]]])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, (int) Lote::where('codigo_lote', 'LOTE-A')->value('cantidad_disponible'));
        $this->assertSame(2, (int) Lote::where('codigo_lote', 'LOTE-B')->value('cantidad_disponible'));
        $this->assertSame(2, $producto->fresh()->stockActual());

        $ventaCaja2 = Venta::where('user_id', $caja2->id)->firstOrFail();
        $salidas = Movimiento::where('tipo', Movimiento::SALIDA)->where('user_id', $caja2->id)->with('lote')->orderBy('id')->get();
        $this->assertSame(['LOTE-A' => 1, 'LOTE-B' => 1], $salidas->mapWithKeys(fn ($m) => [$m->lote->codigo_lote => (int) $m->cantidad])->all());

        // El comprobante de la caja 2 muestra los dos lotes descontados
        $this->actingAs($caja2)->get(route('ventas.show', $ventaCaja2))->assertOk()
            ->assertSee('LOTE-A: 1 u.')->assertSee('LOTE-B: 1 u.');
    }

    public function test_el_escenario_de_pruebas_trae_una_segunda_caja(): void
    {
        $this->seed(\Database\Seeders\EscenarioPruebaSeeder::class);

        $this->assertSame(User::VENDEDOR, User::where('email', 'caja2@elportal.test')->value('rol'));
    }
}
