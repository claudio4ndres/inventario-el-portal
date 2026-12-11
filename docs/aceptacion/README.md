# Prueba de aceptación guiada — hito H5

Cierre de la tarea «Prueba de aceptación guiada y registro de defectos» del hito H5 (issue #49, CC-05).

| Campo | Valor |
|---|---|
| Fecha | 11-12-2026, de 18:24 a 18:47 |
| Ambiente | `web-pruebas` (rama `develop`), escenario simulado de 28 días |
| Ejecutada por | Claudio Andrés Figueroa Arias (autor), con apoyo de un asistente de IA en la navegación (uso declarado en el informe) |
| Equipos | Notebook con Chrome y lector de código de barras USB |
| Producto usado | Galletas Nik, código `7802215504594`, leído con el lector |
| Resultado | **11 de 11 casos OK; 0 defectos** |
| Evidencia | [`evidencia-aceptacion-H5.pdf`](evidencia-aceptacion-H5.pdf): una captura por paso |
| Prueba automatizada equivalente | `tests/Feature/AceptacionH5Test.php` (CA-01 a CA-11) |

## Resultados por caso

| Caso | Perfil | Verifica | Resultado obtenido | Estado |
|---|---|---|---|---|
| CA-01 | Administrador | Alta del producto leyendo su código (HU01, HU02, K5) | Galletas Nik creado con el código leído, punto de reorden 3, clase A y alta rotación | OK |
| CA-02 | Administrador | Código duplicado (K5) | «El código de barras ya está registrado» | OK |
| CA-03 | Bodeguero | Recepción en dos lotes (HU03, K2) | Recepción N.º 54 (F-1001) con LOTE-A y LOTE-B; stock 6 | OK |
| CA-04 | Bodeguero | Vencimiento pasado (K2, K5) | «La fecha de vencimiento debe ser posterior a hoy» | OK |
| CA-05 | Vendedor | Venta escaneando el producto (HU04, HU05, K1) | Venta N.º 435 por $1.980; stock 4 | OK |
| CA-06 | Bodeguero* | Salida FEFO (HU12, K4) | Comprobante «LOTE-A: 2 u.»; LOTE-A con saldo 1, LOTE-B intacto | OK |
| CA-07 | Vendedor | Venta sin stock suficiente (K1, K5) | «Stock insuficiente… se solicitaron 10 y hay 4 disponibles» | OK |
| CA-08 | Bodeguero* | Merma con costo (HU13, K7) | Merma de 1 u. del LOTE-A, motivo daño, costo $600 | OK |
| CA-09 | Bodeguero* | Alerta de reorden (HU06, K3) | Galletas Nik en alerta: stock 3 = punto de reorden 3 | OK |
| CA-10 | Vendedor | Acceso por rol (K8) | `/mermas`: «403 · No tiene permisos para acceder a esta sección» | OK |
| CA-11 | Administrador | Bitácora y tablero (HU07, HU15) | Movimientos con su usuario; tablero con M1.1 100 % (435 de 435), M1.2, M2 y M3 | OK |

\* Ejecutados con el perfil Administrador, que incluye los permisos del Bodeguero.

## Observaciones de mejora (no son defectos)

1. En Recepciones el producto se elige de una lista y no se puede escanear.
2. El lector envía *Enter* después del código: en «Nuevo producto» eso envía el formulario si está a medio llenar.
