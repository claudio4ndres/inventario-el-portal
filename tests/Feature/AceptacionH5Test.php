<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Recepcion;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba de aceptación automatizada del hito H5 (issue #49).
 *
 * Recorre, a través de las pantallas (peticiones HTTP) y con los tres perfiles, los 11 casos
 * de la pauta de prueba de aceptación guiada (CA-01 a CA-11), con un mismo producto de punta
 * a punta: alta con su código de barras, recepción en dos lotes, venta FEFO, venta rechazada
 * por stock, merma, alerta de reorden, acceso denegado por rol, bitácora y tablero.
 *
 * Complementa la prueba guiada con una persona distinta del autor: esta verifica que el
 * sistema hace lo que dice la pauta; la guiada verifica que una persona puede usarlo.
 */
class AceptacionH5Test extends TestCase
{
    use RefreshDatabase;

    private const CODIGO = '7804000000017';

    public function test_pauta_de_aceptacion_h5_casos_ca01_a_ca11(): void
    {
        $admin = User::factory()->administrador()->create();
        $bodeguero = User::factory()->bodeguero()->create();
        $vendedor = User::factory()->vendedor()->create();
        $proveedor = Proveedor::factory()->create(['activo' => true]);

        // CA-01 · Administrador crea el producto leyendo su código de barras (HU01, HU02, K5)
        $this->actingAs($admin)->post('/productos', [
            'codigo_barras' => self::CODIGO,
            'nombre' => 'Bebida de prueba 1,5 L',
            'precio_venta' => 1290,
            'punto_reorden' => 3,
            'clase_abc' => 'A',
            'alta_rotacion' => '1',
        ])->assertRedirect(route('productos.index'))->assertSessionHasNoErrors();
        $producto = Producto::where('codigo_barras', self::CODIGO)->firstOrFail();
        $this->assertTrue($producto->alta_rotacion);

        // CA-02 · El código duplicado se rechaza (K5)
        $this->actingAs($admin)->post('/productos', [
            'codigo_barras' => self::CODIGO,
            'nombre' => 'Duplicado',
            'precio_venta' => 1000,
            'punto_reorden' => 1,
            'clase_abc' => 'C',
        ])->assertSessionHasErrors('codigo_barras');
        $this->assertSame(1, Producto::where('codigo_barras', self::CODIGO)->count());

        // CA-03 · Bodeguero recibe dos lotes: A vence en 5 días, B en 60 (HU03, K2)
        $this->actingAs($bodeguero)->post('/recepciones', [
            'proveedor_id' => $proveedor->id,
            'numero_documento' => 'F-1001',
            'lineas' => [
                ['producto_id' => $producto->id, 'cantidad' => 3, 'codigo_lote' => 'LOTE-A', 'fecha_vencimiento' => today()->addDays(5)->toDateString(), 'costo_unitario' => 800],
                ['producto_id' => $producto->id, 'cantidad' => 3, 'codigo_lote' => 'LOTE-B', 'fecha_vencimiento' => today()->addDays(60)->toDateString(), 'costo_unitario' => 800],
            ],
        ])->assertRedirect(route('recepciones.index'))->assertSessionHasNoErrors();
        $this->assertSame(6, $producto->fresh()->stockActual());

        // CA-04 · Un lote con vencimiento pasado se rechaza y no se registra nada (K2, K5)
        $this->actingAs($bodeguero)->post('/recepciones', [
            'proveedor_id' => $proveedor->id,
            'numero_documento' => 'F-1002',
            'lineas' => [
                ['producto_id' => $producto->id, 'cantidad' => 2, 'codigo_lote' => 'LOTE-V', 'fecha_vencimiento' => today()->subDay()->toDateString(), 'costo_unitario' => 800],
            ],
        ])->assertSessionHasErrors('lineas.0.fecha_vencimiento');
        $this->assertSame(1, Recepcion::count());
        $this->assertSame(6, $producto->fresh()->stockActual());

        // CA-05 · Vendedor vende 2 unidades y el stock baja a 4 (HU04, HU05, K1)
        $this->actingAs($vendedor)->post('/ventas', [
            'medio_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 2]],
        ])->assertSessionHasNoErrors();
        $venta = Venta::firstOrFail();
        $this->assertSame(2 * 1290, (int) $venta->total);
        $this->assertSame(4, $producto->fresh()->stockActual());

        // CA-06 · FEFO: se descontó el lote A (vence antes); el B queda intacto (HU12, K4)
        $loteA = Lote::where('codigo_lote', 'LOTE-A')->firstOrFail();
        $loteB = Lote::where('codigo_lote', 'LOTE-B')->firstOrFail();
        $this->assertSame(1, (int) $loteA->cantidad_disponible);
        $this->assertSame(3, (int) $loteB->cantidad_disponible);
        $this->actingAs($bodeguero)->get('/lotes/por-vencer')
            ->assertOk()->assertSee('LOTE-A')->assertDontSee('LOTE-B');

        // CA-07 · Una venta mayor que el stock se rechaza completa (K1, K5)
        $this->actingAs($vendedor)->post('/ventas', [
            'medio_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 10]],
        ])->assertSessionHasErrors('items');
        $this->assertSame(1, Venta::count());
        $this->assertSame(4, $producto->fresh()->stockActual());

        // CA-08 · Merma de 1 unidad del lote A por daño, con su costo (HU13, K7)
        $this->actingAs($bodeguero)->post('/mermas', [
            'lote_id' => $loteA->id,
            'cantidad' => 1,
            'motivo_merma' => 'dano',
        ])->assertRedirect(route('mermas.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimientos', [
            'producto_id' => $producto->id, 'lote_id' => $loteA->id, 'tipo' => Movimiento::MERMA,
            'motivo_merma' => 'dano', 'cantidad' => 1, 'costo_total' => 800, 'user_id' => $bodeguero->id,
        ]);
        $this->assertSame(3, $producto->fresh()->stockActual());

        // CA-09 · Con stock igual al punto de reorden (3), el producto aparece en alerta (HU06, K3)
        $this->actingAs($bodeguero)->get('/alertas')->assertOk()->assertSee('Bebida de prueba 1,5 L');

        // CA-10 · El vendedor no puede entrar a mermas (K8)
        $this->actingAs($vendedor)->get('/mermas')->assertForbidden();

        // CA-11 · Bitácora con cada movimiento y su usuario, y tablero con sus indicadores (HU07, HU15)
        $movimientos = Movimiento::where('producto_id', $producto->id)->orderBy('id')->get();
        $this->assertSame(
            [[Movimiento::ENTRADA, $bodeguero->id], [Movimiento::ENTRADA, $bodeguero->id], [Movimiento::SALIDA, $vendedor->id], [Movimiento::MERMA, $bodeguero->id]],
            $movimientos->map(fn (Movimiento $m) => [$m->tipo, (int) $m->user_id])->all(),
        );
        // Cuadratura: el último stock de la bitácora coincide con la suma de los lotes
        $this->assertSame(3, (int) $movimientos->last()->stock_resultante);
        $this->actingAs($admin)->get('/movimientos')->assertOk()->assertSee('Bebida de prueba 1,5 L');
        $this->actingAs($admin)->get('/indicadores')->assertOk()
            ->assertSee('M1.1')->assertSee('M1.2')->assertSee('M2')->assertSee('M3');
    }
}
