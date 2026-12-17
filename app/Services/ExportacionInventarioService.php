<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Support\XlsxWriter as X;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Exportación del inventario a Excel para el administrador.
 *
 * Hoja «Productos»: todos los productos (activos e inactivos) con stock, reposición,
 * vencimientos, valorización, ventas y mermas de los últimos 28 días.
 * Hoja «Lotes»: cada lote con su saldo, vencimiento y valor.
 * Hoja «Resumen»: los totales del inventario a la fecha de exportación.
 */
class ExportacionInventarioService
{
    public const VENTANA_DIAS = 28;     // misma ventana que el punto de reorden
    public const POR_VENCER_DIAS = 7;   // misma ventana que la alerta de vencimientos

    public function generar(?CarbonImmutable $ahora = null): string
    {
        $ahora ??= CarbonImmutable::now();
        $hoy = $ahora->startOfDay();
        $desde = $ahora->subDays(self::VENTANA_DIAS);
        $limiteVence = $hoy->addDays(self::POR_VENCER_DIAS);

        $productos = Producto::query()->conUltimoProveedor()->orderBy('nombre')->get();
        $proveedores = Proveedor::query()->pluck('razon_social', 'id');

        // Stock y valorización por producto, solo lotes con saldo
        $lotes = Lote::query()->where('cantidad_disponible', '>', 0)
            ->selectRaw('producto_id, SUM(cantidad_disponible) AS stock, COUNT(*) AS lotes, SUM(cantidad_disponible * costo_unitario) AS valor_costo, MIN(fecha_vencimiento) AS proximo_vencimiento')
            ->groupBy('producto_id')->get()->keyBy('producto_id');
        $porVencer = Lote::query()->where('cantidad_disponible', '>', 0)
            ->whereNotNull('fecha_vencimiento')->whereDate('fecha_vencimiento', '<=', $limiteVence->toDateString())
            ->selectRaw('producto_id, SUM(cantidad_disponible) AS unidades')
            ->groupBy('producto_id')->pluck('unidades', 'producto_id');
        $ventas = DB::table('detalle_ventas')->join('ventas', 'ventas.id', '=', 'detalle_ventas.venta_id')
            ->where('ventas.fecha_venta', '>=', $desde)
            ->selectRaw('detalle_ventas.producto_id, SUM(detalle_ventas.cantidad) AS unidades, SUM(detalle_ventas.subtotal) AS monto')
            ->groupBy('detalle_ventas.producto_id')->get()->keyBy('producto_id');
        $mermas = Movimiento::query()->where('tipo', Movimiento::MERMA)->where('created_at', '>=', $desde)
            ->selectRaw('producto_id, SUM(cantidad) AS unidades, SUM(COALESCE(costo_total, 0)) AS costo')
            ->groupBy('producto_id')->get()->keyBy('producto_id');
        $ultimoMovimiento = Movimiento::query()->selectRaw('producto_id, MAX(created_at) AS ultimo')
            ->groupBy('producto_id')->pluck('ultimo', 'producto_id');

        $filasProductos = [];
        $totales = ['activos' => 0, 'quiebre' => 0, 'reorden' => 0, 'valor_costo' => 0, 'valor_precio' => 0, 'por_vencer' => 0, 'ventas' => 0, 'mermas' => 0];
        foreach ($productos as $p) {
            $l = $lotes->get($p->id);
            $stock = (int) ($l->stock ?? 0);
            $valorCosto = (int) ($l->valor_costo ?? 0);
            $vendidas = (int) ($ventas->get($p->id)->unidades ?? 0);
            $diaria = $vendidas / self::VENTANA_DIAS;
            $proximo = isset($l->proximo_vencimiento) ? CarbonImmutable::parse($l->proximo_vencimiento)->startOfDay() : null;
            $estado = ! $p->activo ? 'Inactivo' : ($stock === 0 ? 'Quiebre de stock' : ($stock <= $p->punto_reorden ? 'Bajo punto de reorden' : 'OK'));

            if ($p->activo) {
                $totales['activos']++;
                $totales['quiebre'] += $stock === 0 ? 1 : 0;
                $totales['reorden'] += ($stock > 0 && $stock <= $p->punto_reorden) ? 1 : 0;
            }
            $totales['valor_costo'] += $valorCosto;
            $totales['valor_precio'] += $stock * $p->precio_venta;
            $totales['por_vencer'] += (int) ($porVencer[$p->id] ?? 0);
            $totales['ventas'] += (int) ($ventas->get($p->id)->monto ?? 0);
            $totales['mermas'] += (int) ($mermas->get($p->id)->costo ?? 0);

            $filasProductos[] = [
                $p->codigo_barras, $p->nombre, $estado, $p->activo ? 'Sí' : 'No', $p->clase_abc, $p->alta_rotacion ? 'Sí' : 'No',
                $proveedores[$p->ultimo_proveedor_id] ?? null,
                $p->precio_venta, $stock > 0 ? round($valorCosto / $stock) : null,
                $stock, $p->punto_reorden, $p->stock_seguridad, $p->dias_reposicion,
                (int) ($l->lotes ?? 0), $proximo, $proximo ? (int) $hoy->diffInDays($proximo, false) : null, (int) ($porVencer[$p->id] ?? 0),
                $valorCosto, $stock * $p->precio_venta,
                $vendidas, (int) ($ventas->get($p->id)->monto ?? 0), round($diaria, 1), $diaria > 0 ? round($stock / $diaria, 1) : null,
                (int) ($mermas->get($p->id)->unidades ?? 0), (int) ($mermas->get($p->id)->costo ?? 0),
                isset($ultimoMovimiento[$p->id]) ? CarbonImmutable::parse($ultimoMovimiento[$p->id]) : null,
            ];
        }

        $filasLotes = [];
        $todosLotes = Lote::query()->with(['producto:id,codigo_barras,nombre', 'recepcion:id,proveedor_id,numero_documento,fecha_recepcion'])
            ->orderBy('producto_id')->orderByRaw('fecha_vencimiento IS NULL')->orderBy('fecha_vencimiento')->orderBy('id')->get();
        foreach ($todosLotes as $lote) {
            $vence = $lote->fecha_vencimiento ? CarbonImmutable::parse($lote->fecha_vencimiento)->startOfDay() : null;
            $dias = $vence ? (int) $hoy->diffInDays($vence, false) : null;
            $estado = (int) $lote->cantidad_disponible === 0 ? 'Agotado'
                : ($vence === null ? 'Sin vencimiento' : ($dias < 0 ? 'Vencido' : ($dias <= self::POR_VENCER_DIAS ? 'Por vencer (7 días)' : 'Vigente')));
            $filasLotes[] = [
                $lote->producto->codigo_barras, $lote->producto->nombre, $lote->codigo_lote, $estado,
                $vence, $dias, $lote->cantidad_inicial, $lote->cantidad_disponible, $lote->costo_unitario,
                (int) $lote->cantidad_disponible * (int) $lote->costo_unitario,
                $lote->recepcion ? ($proveedores[$lote->recepcion->proveedor_id] ?? null) : null,
                $lote->recepcion?->numero_documento,
                $lote->recepcion?->fecha_recepcion ? CarbonImmutable::parse($lote->recepcion->fecha_recepcion) : null,
            ];
        }

        $resumen = [
            ['Fecha de exportación', $ahora->format('d-m-Y H:i')],
            ['Productos activos', $totales['activos']],
            ['Productos en quiebre de stock (stock 0)', $totales['quiebre']],
            ['Productos bajo el punto de reorden (con stock)', $totales['reorden']],
            ['Valor del inventario a costo ($)', $totales['valor_costo']],
            ['Valor del inventario a precio de venta ($)', $totales['valor_precio']],
            ['Unidades que vencen en los próximos 7 días', $totales['por_vencer']],
            ['Ventas de los últimos 28 días ($)', $totales['ventas']],
            ['Costo de mermas de los últimos 28 días ($)', $totales['mermas']],
        ];

        return (new X)
            ->agregarHoja('Productos', [
                ['titulo' => 'Código de barras', 'tipo' => X::TEXTO, 'ancho' => 17],
                ['titulo' => 'Producto', 'tipo' => X::TEXTO, 'ancho' => 34],
                ['titulo' => 'Estado', 'tipo' => X::TEXTO, 'ancho' => 22],
                ['titulo' => 'Activo', 'tipo' => X::TEXTO, 'ancho' => 8],
                ['titulo' => 'Clase ABC', 'tipo' => X::TEXTO, 'ancho' => 10],
                ['titulo' => 'Alta rotación', 'tipo' => X::TEXTO, 'ancho' => 11],
                ['titulo' => 'Último proveedor', 'tipo' => X::TEXTO, 'ancho' => 26],
                ['titulo' => 'Precio de venta', 'tipo' => X::PESOS, 'ancho' => 13],
                ['titulo' => 'Costo unitario promedio', 'tipo' => X::PESOS, 'ancho' => 14],
                ['titulo' => 'Stock actual', 'tipo' => X::ENTERO, 'ancho' => 11],
                ['titulo' => 'Punto de reorden', 'tipo' => X::ENTERO, 'ancho' => 11],
                ['titulo' => 'Stock de seguridad', 'tipo' => X::ENTERO, 'ancho' => 11],
                ['titulo' => 'Días de reposición', 'tipo' => X::ENTERO, 'ancho' => 11],
                ['titulo' => 'Lotes con saldo', 'tipo' => X::ENTERO, 'ancho' => 10],
                ['titulo' => 'Próximo vencimiento', 'tipo' => X::FECHA, 'ancho' => 13],
                ['titulo' => 'Días para vencer', 'tipo' => X::ENTERO, 'ancho' => 10],
                ['titulo' => 'Unidades que vencen en 7 días', 'tipo' => X::ENTERO, 'ancho' => 13],
                ['titulo' => 'Valor del stock a costo', 'tipo' => X::PESOS, 'ancho' => 14],
                ['titulo' => 'Valor del stock a precio', 'tipo' => X::PESOS, 'ancho' => 14],
                ['titulo' => 'Unidades vendidas (28 días)', 'tipo' => X::ENTERO, 'ancho' => 13],
                ['titulo' => 'Monto vendido (28 días)', 'tipo' => X::PESOS, 'ancho' => 14],
                ['titulo' => 'Venta promedio diaria (u.)', 'tipo' => X::DECIMAL, 'ancho' => 13],
                ['titulo' => 'Días de cobertura', 'tipo' => X::DECIMAL, 'ancho' => 11],
                ['titulo' => 'Mermas (28 días, u.)', 'tipo' => X::ENTERO, 'ancho' => 11],
                ['titulo' => 'Costo de mermas (28 días)', 'tipo' => X::PESOS, 'ancho' => 13],
                ['titulo' => 'Último movimiento', 'tipo' => X::FECHA_HORA, 'ancho' => 17],
            ], $filasProductos)
            ->agregarHoja('Lotes', [
                ['titulo' => 'Código de barras', 'tipo' => X::TEXTO, 'ancho' => 17],
                ['titulo' => 'Producto', 'tipo' => X::TEXTO, 'ancho' => 34],
                ['titulo' => 'Lote', 'tipo' => X::TEXTO, 'ancho' => 14],
                ['titulo' => 'Estado', 'tipo' => X::TEXTO, 'ancho' => 18],
                ['titulo' => 'Vencimiento', 'tipo' => X::FECHA, 'ancho' => 12],
                ['titulo' => 'Días para vencer', 'tipo' => X::ENTERO, 'ancho' => 10],
                ['titulo' => 'Cantidad recibida', 'tipo' => X::ENTERO, 'ancho' => 10],
                ['titulo' => 'Saldo', 'tipo' => X::ENTERO, 'ancho' => 9],
                ['titulo' => 'Costo unitario', 'tipo' => X::PESOS, 'ancho' => 11],
                ['titulo' => 'Valor del saldo', 'tipo' => X::PESOS, 'ancho' => 12],
                ['titulo' => 'Proveedor', 'tipo' => X::TEXTO, 'ancho' => 26],
                ['titulo' => 'Documento', 'tipo' => X::TEXTO, 'ancho' => 12],
                ['titulo' => 'Fecha de recepción', 'tipo' => X::FECHA_HORA, 'ancho' => 17],
            ], $filasLotes)
            ->agregarHoja('Resumen', [
                ['titulo' => 'Indicador', 'tipo' => X::TEXTO, 'ancho' => 46],
                ['titulo' => 'Valor', 'tipo' => X::ENTERO, 'ancho' => 18],
            ], $resumen)
            ->guardar();
    }
}
