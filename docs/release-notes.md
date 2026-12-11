# Notas de versión — Inventario El Portal

Cada versión corresponde a una línea base (LB) definida en `docs/gestion-configuracion.md`.
Solo `main` se publica en producción (Railway); `develop` integra los cambios probados.

| Versión | Fecha | Commit (`main`) | Línea base | Pruebas en la CI |
|---------|-------|-----------------|------------|------------------|
| v1.1.0 | 11-12-2026 | (al publicar en `main`) | LB-5 · Validación (H5) | 168 (1066 aserciones) |
| Sin versión (en producción) | 24-11-2026 | `db4597b` | Operación de LB-4 (sin cambios en la aplicación) | 164 + escenario |
| v1.0.1 | 16-11-2026 | `66d6d3e` | Mantención de LB-4 | 164 (989 aserciones) |
| v1.0.0 | 31-10-2026 | `c6745b7` | LB-4 · MPV (H4) | 159 |
| v0.2.0 | 29-10-2026 | `bb6925b` (`develop`) | LB-3 · Diseño (H3) | 150 |
| v0.1.0 | 19-10-2026 | `8b9c39e` | LB-2 · Prototipo (H2) | 33 |

## v1.1.0 — 11-12-2026 · LB-5 Validación (H5)

No cambia la aplicación respecto de la versión en producción: congela la versión validada del hito H5 (CC-05).

- Escenario simulado de 28 días en el ambiente `web-pruebas`, con los indicadores M1.1, M1.2, M2 y M3 verificados contra sus valores esperados (`docs/escenario-pruebas.md`).
- Prueba de aceptación automatizada `AceptacionH5Test`: los 11 casos de la pauta (CA-01 a CA-11) con los tres perfiles (PR #68).
- Prueba de aceptación guiada del 11-12-2026: 11 de 11 casos OK, con un producto real leído con lector de código de barras USB; evidencia en `docs/aceptacion/`.
- Registro de los cambios CC-07 (retiro del OE5) y CC-08 (H6 al 18-12-2026).

**Verificación:** 168 pruebas en verde en SQLite y MySQL 8.4.

## Sin versión — 24-11-2026 (en producción desde `db4597b`, PR #62)

No cambia la aplicación (`app/`, `routes/`, `resources/` ni migraciones), así que no lleva tag. La próxima versión es `v1.1.0`, al cerrar H5 (LB-5).

- Manual de usuario y catálogos CSV de ejemplo para la validación (PR #58).
- Respaldo diario de la base de datos con el servicio cron `respaldo-mysql`: RNF3, simulacro de restauración sin diferencias (PR #60, `docs/respaldo.md`).
- La configuración de Railway pasa a los ajustes de cada servicio y se elimina `railway.json`, porque Railway deja de leerlo el 01-12-2026 (CC-06, PR #61).
- README con la arquitectura del sistema (PR #56).

## v1.0.1 — 16-11-2026 (tag publicado el 24-11-2026)

**Cambios**
- Plataforma actualizada a PHP 8.4 y PHPUnit 13 por seguridad (CC-04, RNF4, riesgo R11). La CI falla si las versiones no corresponden (PR #43).
- Indicador M2: cuenta los quiebres por día y producto sobre una lista fija de alta rotación, igual que la línea base manual. Nueva columna `productos.alta_rotacion` (migración `2026_11_11_000001`) e interruptor «Alta rotación» en el mantenedor de productos (PR #44).

**Acción antes del piloto:** en producción todos los productos quedan con `alta_rotacion = false`; el administrador debe marcar la lista acordada.

**Verificación:** 164 pruebas en verde en SQLite y MySQL 8.4 (ejecución #72); despliegue en Railway exitoso.

## v1.0.0 — 31-10-2026 · LB-4 MPV

- HU01–HU17 (RF1–RF9) integradas; pruebas de integración de punta a punta y matriz de acceso por rol (159 pruebas).
- Publicación en Railway con MySQL persistente y HTTPS (`43f87d3`, `1da3b74`).
- 01-11-2026: menú de navegación en submenús y menú del administrador (`2d9f49b`, PR #42).

## v0.2.0 — 29-10-2026 · LB-3 Diseño

- Modelo de datos de 12 tablas, pantallas y controles K1–K8 aprobados en H3; HU08–HU17 construidas en paralelo al diseño (CC-02).

## v0.1.0 — 19-10-2026 · LB-2 Prototipo

- Prototipo de reducción de riesgo: HU01–HU07 (sesión por rol, productos, recepción por lote, venta FEFO, búsqueda por código de barras, alertas y bitácora).

## Integrado en `develop`, aún no publicado

- Escenario de prueba simulado de 28 días para validar el tablero (PR #46). Se usa solo en el ambiente de pruebas; no cambia producción.
