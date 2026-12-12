<?php

declare(strict_types=1);

use AIArmada\Dune\SqlSafety;

it('does not recognize known PostgreSQL side effects as simple read shape', function (string $fragment): void {
    expect(SqlSafety::hasReadShape('SELECT '.$fragment))->toBeFalse();
})->with([
    "nextval('seq')",
    'pg_catalog."setval"(?, ?)',
    '"pg_catalog"."pg_advisory_lock"(1)',
    "pg_notify('ch', 'p')",
    "pg_logical_emit_message(true, 'x', 'y')",
    "pg_backup_start('b')",
    'U&"\006eextval"(?)',
    'pg_logical_slot_get_changes(?, ?, ?)',
    'lo_close(1)',
]);

it('recognizes SQL read expressions without claiming runtime safety', function (): void {
    expect(SqlSafety::hasReadShape('SELECT "nextval", setval, lo_get(1) FROM invoices'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT COUNT(*) FROM invoices'))->toBeTrue()
        ->and(SqlSafety::hasReadShape("SELECT payload->>'nextval' FROM invoices /* DROP TABLE */"))->toBeTrue()
        ->and(SqlSafety::hasReadShape("SELECT 'a;b'"))->toBeTrue();
});

it('distinguishes recognized SQL read shape from modifying CTEs and stacked statements', function (): void {
    expect(SqlSafety::hasReadShape('SELECT * FROM invoices FOR UPDATE'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT * FROM invoices FOR NO KEY UPDATE'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT replace(?, ?, ?)'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('WITH active AS (SELECT id FROM invoices) SELECT * FROM active'))->toBeTrue()
        ->and(SqlSafety::hasReadShape("SELECT 'a; DELETE FROM invoices' /* ; DROP TABLE invoices */"))->toBeTrue()
        ->and(SqlSafety::hasReadShape('WITH deleted AS (DELETE FROM invoices RETURNING id) SELECT * FROM deleted'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('WITH upd AS (UPDATE invoices SET total = 0 RETURNING id) SELECT * FROM upd'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('WITH ins AS (INSERT INTO invoices VALUES (1)) SELECT * FROM ins'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('REPLACE INTO invoices VALUES (1)'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('SELECT 1; DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('EXPLAIN ANALYZE DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('/* unclosed'))->toBeFalse()
        ->and(SqlSafety::hasReadShape("SELECT 'unclosed"))->toBeFalse()
        ->and(SqlSafety::hasReadShape(''))->toBeFalse();
});

it('recognizes SQL comment columns and distinguishes comment statements', function (): void {
    expect(SqlSafety::hasReadShape('SELECT comment FROM reviews'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT start, UPPER(comment) FROM reviews'))->toBeTrue()
        ->and(SqlSafety::hasReadShape("COMMENT ON TABLE reviews IS 'x'"))->toBeFalse()
        ->and(SqlSafety::hasReadShape("EXPLAIN COMMENT ON TABLE reviews IS 'x'"))->toBeFalse()
        ->and(SqlSafety::hasReadShape('START TRANSACTION'))->toBeFalse();
});

it('recognizes literal SQL mutation targets without claiming physical connection identity', function (): void {
    expect(SqlSafety::literalMutationTable('/* native */ INSERT INTO invoices (id) VALUES (?)'))->toBe('invoices')
        ->and(SqlSafety::literalMutationTable('UPDATE billing.invoices SET total = ?'))->toBe('billing.invoices')
        ->and(SqlSafety::literalMutationTable('DELETE FROM "Invoices" WHERE id = ?;'))->toBe('Invoices')
        ->and(SqlSafety::literalMutationTable('UPDATE "Billing"."Invoices" SET total = 100'))->toBe('Billing.Invoices')
        ->and(SqlSafety::literalMutationTable('DELETE FROM invoices'))->toBe('invoices')
        ->and(SqlSafety::literalMutationTable('DELETE FROM ONLY invoices'))->toBeNull()
        ->and(SqlSafety::literalMutationTable('DELETE FROM INVOICES'))->toBeNull()
        ->and(SqlSafety::literalMutationTable('DELETE FROM db.schema.invoices'))->toBeNull()
        ->and(SqlSafety::literalMutationTable('DELETE FROM invoices; DELETE FROM entries'))->toBeNull()
        ->and(SqlSafety::literalMutationTable('WITH changed AS (DELETE FROM invoices RETURNING id) SELECT * FROM changed'))->toBeNull()
        ->and(SqlSafety::literalMutationTable("DELETE FROM invoices WHERE name = 'unclosed"))->toBeNull()
        ->and(SqlSafety::isSchemaMutation("SELECT 'unclosed"))->toBeFalse();
});

it('handles SQL named bindings without confusing them with keywords', function (): void {
    expect(SqlSafety::hasReadShape('SELECT CAST(:comment AS text) AS label'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT :set::text, :update, :delete, :into'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('COMMENT ON TABLE invoices IS :comment'))->toBeFalse()
        ->and(SqlSafety::isSchemaMutation('COMMENT ON TABLE invoices IS :comment'))->toBeTrue()
        ->and(SqlSafety::hasReadShape('DELETE FROM invoices WHERE id = :id'))->toBeFalse();
});

it('recognizes a single literal read-only transaction control without accepting general SQL settings', function (): void {
    foreach ([
        'SET TRANSACTION READ ONLY',
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
        " \tset transaction\nisolation level serializable read only; \r\n",
        'SET TRANSACTION ISOLATION LEVEL READ COMMITTED READ ONLY',
        'SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED READ ONLY',
    ] as $sql) {
        expect(SqlSafety::isReadOnlyTransactionControl($sql))->toBeTrue()
            ->and(SqlSafety::hasReadShape($sql))->toBeFalse();
    }

    foreach ([
        'SET TRANSACTION READ WRITE',
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
        'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY',
        'SET LOCAL search_path TO other',
        'SET TRANSACTION READ ONLY; DELETE FROM invoices',
        'SET TRANSACTION READ ONLY; SET TRANSACTION READ WRITE',
        'SET TRANSACTION READ ONLY; CREATE TABLE invoices (id int)',
        'SET TRANSACTION READ ONLY;;',
        'SET TRANSACTION READ ONLY /* comment */',
        'SET TRANSACTION /*! READ WRITE */ READ ONLY',
        'SET TRANSACTION READ ONLY, READ WRITE',
        'SET TRANSACTION SNAPSHOT ?',
        'SET TRANSACTION READ ?',
        "SET TRANSACTION READ ONLY\0",
        '"SET" TRANSACTION READ ONLY',
        'SELECT pg_advisory_xact_lock(1)',
        '',
    ] as $sql) {
        expect(SqlSafety::isReadOnlyTransactionControl($sql))->toBeFalse();
    }
});
