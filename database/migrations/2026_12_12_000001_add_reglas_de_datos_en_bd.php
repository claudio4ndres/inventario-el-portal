<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de datos que se ejecutan en el motor de base de datos, además de la capa de aplicación.
 *
 * 1. Vista v_stock_productos: stock de cada producto como suma de los saldos de sus lotes
 *    (una sola fuente de verdad, C5 y K1). La usa la alerta de reorden (K3).
 * 2. Bitácora inmutable (K8, Ley 21.459): los movimientos no se pueden modificar ni borrar.
 *    Una corrección se registra como un movimiento nuevo (AJUSTE), nunca editando la historia.
 * 3. Movimiento válido: tipo dentro del catálogo y cantidad mayor que cero.
 *
 * Los triggers se escriben para MySQL (producción) y SQLite (pruebas y ambiente de pruebas),
 * porque la sintaxis de ambos motores es distinta.
 */
return new class extends Migration
{
    private const TRIGGERS = ['trg_movimientos_no_update', 'trg_movimientos_no_delete', 'trg_movimientos_valido'];

    public function up(): void
    {
        $mysql = DB::getDriverName() === 'mysql';

        DB::statement('DROP VIEW IF EXISTS v_stock_productos');
        DB::statement(<<<'SQL'
            CREATE VIEW v_stock_productos AS
            SELECT p.id AS producto_id,
                   p.codigo_barras,
                   p.nombre,
                   p.punto_reorden,
                   p.activo,
                   COALESCE(SUM(l.cantidad_disponible), 0) AS stock
            FROM productos p
            LEFT JOIN lotes l ON l.producto_id = p.id
            GROUP BY p.id, p.codigo_barras, p.nombre, p.punto_reorden, p.activo
            SQL);

        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }

        if ($mysql) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_movimientos_no_update BEFORE UPDATE ON movimientos FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La bitácora de movimientos no se puede modificar: registre un ajuste'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_movimientos_no_delete BEFORE DELETE ON movimientos FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La bitácora de movimientos no se puede borrar'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_movimientos_valido BEFORE INSERT ON movimientos FOR EACH ROW
                BEGIN
                    IF NEW.tipo NOT IN ('ENTRADA', 'SALIDA', 'AJUSTE', 'MERMA') OR NEW.cantidad <= 0 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Movimiento inválido: tipo desconocido o cantidad no positiva';
                    END IF;
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_movimientos_no_update BEFORE UPDATE ON movimientos
            BEGIN
                SELECT RAISE(ABORT, 'La bitácora de movimientos no se puede modificar: registre un ajuste');
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_movimientos_no_delete BEFORE DELETE ON movimientos
            BEGIN
                SELECT RAISE(ABORT, 'La bitácora de movimientos no se puede borrar');
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_movimientos_valido BEFORE INSERT ON movimientos
            WHEN NEW.tipo NOT IN ('ENTRADA', 'SALIDA', 'AJUSTE', 'MERMA') OR NEW.cantidad <= 0
            BEGIN
                SELECT RAISE(ABORT, 'Movimiento inválido: tipo desconocido o cantidad no positiva');
            END
            SQL);
    }

    public function down(): void
    {
        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        DB::statement('DROP VIEW IF EXISTS v_stock_productos');
    }
};
