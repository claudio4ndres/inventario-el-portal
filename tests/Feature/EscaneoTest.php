<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mejoras del lector de código de barras (observaciones de la prueba de aceptación del H5).
 *
 * La lógica corre en el navegador (JavaScript); estas pruebas verifican que cada pantalla
 * entrega lo que esa lógica necesita.
 */
class EscaneoTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_recepcion_ofrece_un_campo_de_escaneo_con_los_codigos_de_los_productos_activos(): void
    {
        $activo = Producto::factory()->create(['codigo_barras' => '7802215504594', 'nombre' => 'Galletas Nik', 'activo' => true]);
        Producto::factory()->create(['codigo_barras' => '7800000000001', 'nombre' => 'Producto inactivo', 'activo' => false]);

        $respuesta = $this->actingAs(User::factory()->bodeguero()->create())
            ->get('/recepciones/crear')
            ->assertOk()
            ->assertSee('id="escanear"', false)
            ->assertSee('Escanee el producto');

        // El mapa código → producto que usa el escaneo incluye solo los productos activos
        $respuesta->assertSee('"codigo":"7802215504594"', false)
            ->assertSee('"id":'.$activo->id, false)
            ->assertDontSee('"codigo":"7800000000001"', false);
    }

    public function test_en_el_formulario_de_producto_el_enter_del_lector_pasa_al_nombre(): void
    {
        $this->actingAs(User::factory()->administrador()->create())
            ->get('/productos/crear')
            ->assertOk()
            ->assertSee('data-enter-siguiente="nombre"', false);
    }
}
