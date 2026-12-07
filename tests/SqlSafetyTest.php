<?php

declare(strict_types=1);

use AIArmada\Dune\SqlSafety;

it('rejects known PostgreSQL side effects in read queries and fragments', function (string $fragment): void {
    expect(SqlSafety::isProvablyReadOnly('SELECT '.$fragment))->toBeFalse()
        ->and(SqlSafety::isSafeRawFragment($fragment))->toBeFalse();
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

it('allows safe SQL expressions and ignores function names inside identifiers and literals', function (): void {
    expect(SqlSafety::isProvablyReadOnly('SELECT "nextval", setval, lo_get(1) FROM invoices'))->toBeTrue()
        ->and(SqlSafety::isSafeRawFragment('amount > ?'))->toBeTrue()
        ->and(SqlSafety::isSafeRawFragment('COUNT(*)'))->toBeTrue()
        ->and(SqlSafety::isSafeRawFragment("payload->>'nextval' = ? /* DROP TABLE */"))->toBeTrue()
        ->and(SqlSafety::isSafeRawFragment("'a;b'"))->toBeTrue()
        ->and(SqlSafety::isSafeRawFragment('id = 1;'))->toBeFalse()
        ->and(SqlSafety::isSafeRawFragment('id = 1; DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::isSafeRawFragment('/* unclosed'))->toBeFalse();
});
