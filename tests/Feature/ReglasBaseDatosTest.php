<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Recepcion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Reglas de datos que ejecuta el motor de base de datos (vista y triggers),
 * probadas en SQLite y en MySQL 8.4 por la integración continua.
 */
class ReglasBaseDatosTest extends TestCase
{
    use RefreshDatabase;

    private function productoConLote(int $cantidad, int $puntoReorden = 0): array
    {
        $producto = Producto::factory()->create(['punto_reorden' => $puntoReorden]);
        $recepcion = Recepcion::create([
            'proveedor_id' => Proveedor::factory()->create()->id,
            'user_id' => User::factory()->bodeguero()->create()->id,
            'numero_documento' => 'F-1',
        ]);
        $lote = $this->lote($producto, $recepcion->id, $cantidad, $cantidad);

        return [$producto, $lote];
    }

    private function lote(Producto $producto, int $recepcionId, int $inicial, int $disponible): Lote
    {
        return Lote::create([
            'producto_id' => $producto->id,
            'recepcion_id' => $recepcionId,
            'codigo_lote' => 'L-'.uniqid(),
            'cantidad_inicial' => $inicial,
            'cantidad_disponible' => $disponible,
        ]);
    }

    private function movimiento(Producto $producto, Lote $lote, array $datos = []): Movimiento
    {
        return Movimiento::create(array_merge([
            'producto_id' => $producto->id,
            'lote_id' => $lote->id,
            'user_id' => User::factory()->create()->id,
            'tipo' => Movimiento::ENTRADA,
            'cantidad' => 5,
            'stock_resultante' => 5,
        ], $datos));
    }

    public function test_la_vista_calcula_el_stock_como_suma_de_los_lotes(): void
    {
        [$producto, $lote] = $this->productoConLote(7);
        $this->lote($producto, $lote->recepcion_id, 4, 3);
        $sinLotes = Producto::factory()->create();

        $stock = DB::table('v_stock_productos')->pluck('stock', 'producto_id');

        $this->assertSame(10, (int) $stock[$producto->id]);
        $this->assertSame(0, (int) $stock[$sinLotes->id]);
    }

    public function test_la_alerta_de_reorden_usa_la_vista_de_stock(): void
    {
        [$bajo] = $this->productoConLote(3, 3);    // stock 3 <= punto 3: alerta
        [$sobre] = $this->productoConLote(10, 3);  // stock 10 > punto 3: sin alerta

        $ids = Producto::bajoPuntoReorden()->pluck('id');

        $this->assertTrue($ids->contains($bajo->id));
        $this->assertFalse($ids->contains($sobre->id));
    }

    public function test_un_movimiento_no_se_puede_modificar(): void
    {
        [$producto, $lote] = $this->productoConLote(5);
        $movimiento = $this->movimiento($producto, $lote);

        $this->expectException(QueryException::class);
        DB::table('movimientos')->where('id', $movimiento->id)->update(['cantidad' => 50]);
    }

    public function test_un_movimiento_no_se_puede_borrar(): void
    {
        [$producto, $lote] = $this->productoConLote(5);
        $movimiento = $this->movimiento($producto, $lote);

        try {
            DB::table('movimientos')->where('id', $movimiento->id)->delete();
            $this->fail('El trigger debía impedir el borrado');
        } catch (QueryException) {
            $this->assertDatabaseHas('movimientos', ['id' => $movimiento->id, 'cantidad' => 5]);
        }
    }

    public function test_un_movimiento_con_tipo_desconocido_o_cantidad_cero_se_rechaza(): void
    {
        [$producto, $lote] = $this->productoConLote(5);

        foreach ([['tipo' => 'REGALO'], ['cantidad' => 0]] as $invalido) {
            try {
                $this->movimiento($producto, $lote, $invalido);
                $this->fail('El trigger debía rechazar: '.json_encode($invalido));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_manual_de_usuario_se_abre_desde_la_aplicacion(): void
    {
        $usuario = User::factory()->bodeguero()->create();

        $this->actingAs($usuario)->get('/')->assertOk()
            ->assertSee('/ayuda#page=10', false);

        $this->actingAs($usuario)->get('/ayuda')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        auth()->logout();
        $this->get('/ayuda')->assertRedirect('/login');
    }
}
