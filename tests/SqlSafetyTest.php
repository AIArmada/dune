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
        ->and(SqlSafety::hasReadShape("SELECT 'a;b'"))->toBeTrue()
        ->and(SqlSafety::hasReadShape('SELECT 1; DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::hasReadShape('/* unclosed'))->toBeFalse();
});
