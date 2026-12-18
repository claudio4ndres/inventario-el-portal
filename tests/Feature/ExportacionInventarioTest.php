<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/** Exportación del inventario completo a Excel (solo administrador). */
class ExportacionInventarioTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> contenido XML de cada parte del libro */
    private function abrirLibro(string $ruta): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta) === true, 'El archivo no es un .xlsx válido');
        $partes = [];
        foreach (['xl/workbook.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml'] as $parte) {
            $partes[$parte] = (string) $zip->getFromName($parte);
        }
        $zip->close();

        return $partes;
    }

    public function test_el_administrador_descarga_todos_los_productos_con_lotes_y_resumen(): void
    {
        $admin = User::factory()->administrador()->create();
        $bodeguero = User::factory()->bodeguero()->create();
        $proveedor = Proveedor::factory()->create(['activo' => true, 'razon_social' => 'Distribuidora Prueba']);
        $conStock = Producto::factory()->create(['codigo_barras' => '7800000000011', 'nombre' => 'Arroz 1 kg', 'precio_venta' => 1500, 'punto_reorden' => 2]);
        $sinStock = Producto::factory()->create(['codigo_barras' => '7800000000022', 'nombre' => 'Aceite 1 L', 'punto_reorden' => 2]);
        $inactivo = Producto::factory()->create(['codigo_barras' => '7800000000033', 'nombre' => 'Producto descontinuado', 'activo' => false]);

        $this->actingAs($bodeguero)->post('/recepciones', [
            'proveedor_id' => $proveedor->id,
            'numero_documento' => 'F-77',
            'lineas' => [['producto_id' => $conStock->id, 'cantidad' => 10, 'codigo_lote' => 'L-ARROZ', 'fecha_vencimiento' => today()->addDays(5)->toDateString(), 'costo_unitario' => 900]],
        ])->assertSessionHasNoErrors();

        $respuesta = $this->actingAs($admin)->get('/productos/exportar');
        $respuesta->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('.xlsx', (string) $respuesta->headers->get('Content-Disposition'));

        $libro = $this->abrirLibro($respuesta->baseResponse->getFile()->getPathname());

        // Tres hojas, cada una con filtros y la fila de títulos fija
        foreach (['Productos', 'Lotes', 'Resumen'] as $hoja) {
            $this->assertStringContainsString('name="'.$hoja.'"', $libro['xl/workbook.xml']);
        }
        $this->assertStringContainsString('<autoFilter ref="A1:Z4"/>', $libro['xl/worksheets/sheet1.xml']);
        $this->assertStringContainsString('state="frozen"', $libro['xl/worksheets/sheet1.xml']);

        // Hoja Productos: todos los productos, también los inactivos y sin stock
        $productos = $libro['xl/worksheets/sheet1.xml'];
        foreach (['Arroz 1 kg', 'Aceite 1 L', 'Producto descontinuado', 'Distribuidora Prueba', 'Quiebre de stock', 'Inactivo', 'OK'] as $texto) {
            $this->assertStringContainsString($texto, $productos);
        }
        $this->assertStringContainsString('<v>9000</v>', $productos);   // valor a costo: 10 × $900
        $this->assertStringContainsString('<v>15000</v>', $productos);  // valor a precio: 10 × $1.500

        // Hoja Lotes y hoja Resumen
        $this->assertStringContainsString('L-ARROZ', $libro['xl/worksheets/sheet2.xml']);
        $this->assertStringContainsString('Por vencer (7 días)', $libro['xl/worksheets/sheet2.xml']);
        $this->assertStringContainsString('Valor del inventario a costo', $libro['xl/worksheets/sheet3.xml']);
    }

    public function test_solo_el_administrador_puede_exportar(): void
    {
        foreach (['vendedor', 'bodeguero'] as $rol) {
            $this->actingAs(User::factory()->{$rol}()->create())->get('/productos/exportar')->assertForbidden();
        }
        $this->actingAs(User::factory()->vendedor()->create())->get('/productos')->assertOk()->assertDontSee('Exportar Excel');
        $this->actingAs(User::factory()->administrador()->create())->get('/productos')->assertOk()->assertSee('Exportar Excel');
    }
}
