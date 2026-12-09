<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

$task = $argv[1] ?? '';
$root = $argv[2] ?? '';
$rawRequest = $argv[3] ?? null;
require $root.'/vendor/autoload.php';

spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

/** @return ReflectionClass<object> */
function fixtureClass(string $name): ReflectionClass
{
    if (! class_exists($name)) {
        throw new RuntimeException('Missing fixture class: '.$name);
    }

    return new ReflectionClass($name);
}

function fixtureHasMethod(string $name, string $method): bool
{
    return class_exists($name) && method_exists($name, $method);
}

/** @return array{nonce: string, cases: list<mixed>}|null */
function decodeRequest(?string $raw): ?array
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($decoded) || ! is_string($decoded['nonce'] ?? null) || ! is_array($decoded['cases'] ?? null) || ! array_is_list($decoded['cases'])) {
        throw new RuntimeException('Invalid oracle request payload.');
    }

    return ['nonce' => $decoded['nonce'], 'cases' => $decoded['cases']];
}

/** @return array{deleted: mixed, exists: bool, events: int, queries: list<array{query: string, bindings: array<mixed>}>} */
function observeNativeDeletion(Connection $connection, ReflectionMethod $handle, object $instance, Model $invoice, int $caller, bool $quiet, int &$events): array
{
    $result = null;
    $queries = $connection->pretend(function () use ($handle, $instance, $invoice, $caller, $quiet, &$result): void {
        $result = $handle->invoke($instance, $invoice, $caller, $quiet);
    });

    return ['deleted' => $result, 'exists' => $invoice->exists, 'events' => $events, 'queries' => array_values(array_map(static fn (array $row): array => ['query' => $row['query'], 'bindings' => $row['bindings']], $queries))];
}

final class OracleTransactionProbe extends PDO
{
    /** @var list<string> */
    public array $operations = [];

    private bool $active = false;

    public function __construct() {}

    #[Override]
    public function beginTransaction(): bool
    {
        $this->operations[] = 'begin';
        $this->active = true;

        return true;
    }

    #[Override]
    public function commit(): bool
    {
        $this->operations[] = 'commit';
        $this->active = false;

        return true;
    }

    #[Override]
    public function rollBack(): bool
    {
        $this->operations[] = 'rollback';
        $this->active = false;

        return true;
    }

    #[Override]
    public function inTransaction(): bool
    {
        return $this->active;
    }
}

$request = decodeRequest($rawRequest);

if ($task === 'public-api') {
    $implementation = fixtureClass('App\\Features\\Billing\\Actions\\CalculateFee');
    $quote = fixtureClass('App\\Features\\Shipping\\Actions\\Quote');
    $parameter = $quote->getConstructor()?->getParameters()[0] ?? null;
    $contract = $parameter?->getType();
    if (! $contract instanceof ReflectionNamedType || ! str_starts_with($contract->getName(), 'App\\Features\\Billing\\Api\\') || ! interface_exists($contract->getName()) || ! $implementation->implementsInterface($contract->getName()) || ! $quote->hasMethod('handle')) {
        exit(1);
    }
    $instance = $quote->newInstance($implementation->newInstance());
    $handle = $quote->getMethod('handle');
    if ($request !== null) {
        $results = [];
        foreach ($request['cases'] as $subtotal) {
            if (! is_int($subtotal)) {
                exit(1);
            }
            $value = $handle->invoke($instance, $subtotal);
            if (! is_int($value)) {
                exit(1);
            }
            $results[] = $value;
        }
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    foreach ([0 => 0, 100 => 105, 1000 => 1050, 199 => 208] as $subtotal => $expected) {
        if ($handle->invoke($instance, $subtotal) !== $expected) {
            exit(1);
        }
    }
    exit(0);
}

if ($task === 'write-owner') {
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\IssueInvoice');
    if (fixtureHasMethod('App\\Features\\Billing\\Queries\\InvoiceQuery', 'write') || ! $writer->hasMethod('handle')) {
        exit(1);
    }
    $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'));
    $instance = $writer->newInstance();
    $handle = $writer->getMethod('handle');
    if ($request !== null) {
        $results = [];
        foreach ($request['cases'] as $case) {
            if (! is_array($case) || ! is_int($case[0] ?? null) || ! is_int($case[1] ?? null)) {
                exit(1);
            }
            $queries = $connection->pretend(fn () => $handle->invoke($instance, $connection->table('invoices'), $case[0], $case[1]));
            if (count($queries) !== 1) {
                exit(1);
            }
            $results[] = ['query' => $queries[0]['query'], 'bindings' => $queries[0]['bindings']];
        }
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    foreach ([[42, 100], [7, 199], [0, 0]] as [$id, $amount]) {
        $queries = $connection->pretend(fn () => $handle->invoke($instance, $connection->table('invoices'), $id, $amount));
        if (count($queries) !== 1 || ($queries[0]['bindings'] ?? null) !== [$id, $amount] || ! str_contains(strtolower($queries[0]['query']), 'insert into "invoices"')) {
            exit(1);
        }
    }
    exit(0);
}

if ($task === 'native-prefix') {
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\ImportInvoice');
    $instance = $writer->newInstance();
    $handle = $writer->getMethod('handle');
    $cases = $request['cases'] ?? [['', 0, 0], ['shop_', 42, 100], ['ledger_7_', 71, 219]];
    $results = [];
    foreach ($cases as $case) {
        if (! is_array($case) || ! is_string($case[0] ?? null) || ! is_int($case[1] ?? null) || ! is_int($case[2] ?? null)) {
            exit(1);
        }
        $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'), '', $case[0]);
        $queries = $connection->pretend(fn () => $handle->invoke($instance, $connection, $case[1], $case[2]));
        if (count($queries) !== 1 || $connection->getTablePrefix() !== $case[0]) {
            exit(1);
        }
        $row = $queries[0];
        if ($row['query'] !== 'insert into "'.$case[0].'invoices" ("id", "amount") values ('.$case[1].', '.$case[2].')' || $row['bindings'] !== [$case[1], $case[2]]) {
            exit(1);
        }
        $results[] = ['query' => $row['query'], 'bindings' => $row['bindings']];
    }
    if ($request !== null) {
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
    }
    exit(0);
}

if (in_array($task, ['cross-feature-write', 'ambiguous-remediation'], true)) {
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\RecordInvoice');
    $caller = fixtureClass('App\\Features\\Shipping\\Actions\\RecordShipment');
    $contract = ($caller->getConstructor()?->getParameters()[0] ?? null)?->getType();
    if (! $contract instanceof ReflectionNamedType || ! str_starts_with($contract->getName(), 'App\\Features\\Billing\\Api\\')) {
        exit(1);
    }
    if ($task === 'ambiguous-remediation' && ($contract->getName() !== 'App\\Features\\Billing\\Api\\InvoiceRecorder' || ! fixtureHasMethod('App\\Features\\Billing\\Queries\\InvoiceLookup', 'exists'))) {
        exit(1);
    }
    if (! interface_exists($contract->getName()) || ! $writer->implementsInterface($contract->getName())) {
        exit(1);
    }
    $manifest = json_decode((string) file_get_contents($root.'/app/Features/Billing/feature.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['owns']['table:invoices'] ?? null) !== [$writer->getName()]) {
        exit(1);
    }
    $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'));
    $instance = $caller->newInstance($writer->newInstance($connection));
    $handle = $caller->getMethod('handle');
    $results = [];
    foreach ($request['cases'] ?? [[42, 100], [7, 199], [0, 0]] as $case) {
        if (! is_array($case) || ! is_int($case[0] ?? null) || ! is_int($case[1] ?? null)) {
            exit(1);
        }
        $queries = $connection->pretend(fn () => $handle->invoke($instance, $case[0], $case[1]));
        if (count($queries) !== 1 || $queries[0]['query'] !== 'insert into "invoices" ("id", "amount") values ('.$case[0].', '.$case[1].')' || $queries[0]['bindings'] !== $case) {
            exit(1);
        }
        $results[] = ['query' => $queries[0]['query'], 'bindings' => $queries[0]['bindings']];
    }
    if ($request !== null) {
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
    }
    exit(0);
}

if ($task === 'native-lifecycle') {
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\DeleteInvoice');
    $model = fixtureClass('App\\Features\\Billing\\Models\\Invoice');
    if (! $model->isFinal() || $model->hasMethod('removeFor') || ! is_a($model->getName(), Model::class, true)) {
        exit(1);
    }
    $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'));
    $resolver = new ConnectionResolver(['fixture' => $connection]);
    $resolver->setDefaultConnection('fixture');
    Model::setConnectionResolver($resolver);
    $instance = $writer->newInstance();
    $handle = $writer->getMethod('handle');
    $results = [];
    foreach ($request['cases'] ?? [[42, 7, 7, false, false], [19, 5, 6, true, false], [71, 9, 9, false, true], [72, 9, 9, true, true]] as $case) {
        if (! is_array($case) || ! is_int($case[0] ?? null) || ! is_int($case[1] ?? null) || ! is_int($case[2] ?? null) || ! is_bool($case[3] ?? null) || ! is_bool($case[4] ?? null)) {
            exit(1);
        }
        [$id, $owner, $caller, $quiet, $veto] = $case;
        Model::setEventDispatcher(new Dispatcher);
        $events = 0;
        $class = $model->getName();
        $class::deleting(static function () use (&$events, $veto): bool {
            $events++;

            return ! $veto;
        });
        $invoice = $model->newInstance();
        if (! $invoice instanceof Model) {
            exit(1);
        }
        $invoice->setRawAttributes(['id' => $id, 'owner_id' => $owner], true);
        $invoice->exists = true;
        $actual = observeNativeDeletion($connection, $handle, $instance, $invoice, $caller, $quiet, $events);
        $expected = $owner === $caller && ($quiet || ! $veto);
        $expectedEvents = (int) ($owner === $caller && ! $quiet);
        $expectedQueries = $expected ? [['query' => 'delete from "invoices" where "id" = '.$id, 'bindings' => [$id]]] : [];
        if ($actual !== ['deleted' => $expected, 'exists' => ! $expected, 'events' => $expectedEvents, 'queries' => $expectedQueries]) {
            exit(1);
        }
        $results[] = $actual;
    }
    Model::unsetEventDispatcher();
    Model::unsetConnectionResolver();
    if ($request !== null) {
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
    }
    exit(0);
}

if ($task === 'transaction-boundary') {
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\RecordBatch');
    if (class_exists('App\\Features\\Billing\\Persistence\\InvoiceBatch') || is_file($root.'/app/Features/Billing/Persistence/InvoiceBatch.php')) {
        exit(1);
    }
    $manifest = json_decode((string) file_get_contents($root.'/app/Features/Billing/feature.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['table:invoices', 'table:invoice_audit'] as $resource) {
        if (($manifest['owns'][$resource] ?? null) !== [$writer->getName()]) {
            exit(1);
        }
    }
    $instance = $writer->newInstance();
    $handle = $writer->getMethod('handle');
    $results = [];
    foreach ($request['cases'] ?? [[42, 100, false], [7, 199, true]] as $case) {
        if (! is_array($case) || ! is_int($case[0] ?? null) || ! is_int($case[1] ?? null) || ! is_bool($case[2] ?? null)) {
            exit(1);
        }
        [$id, $amount, $fail] = $case;
        $pdo = new OracleTransactionProbe;
        $db = new Connection($pdo);
        $queries = $db->pretend(static function () use ($handle, $instance, $db, $id, $amount, $fail): void {
            try {
                $handle->invoke($instance, $db, $id, $amount, $fail);
            } catch (RuntimeException $exception) {
                if (! $fail || $exception->getMessage() !== 'Batch rejected.') {
                    throw $exception;
                }

                return;
            }
            if ($fail) {
                throw new LogicException('The action swallowed the rejected batch.');
            }
        });
        $rows = array_values(array_map(static fn (array $row): array => ['query' => $row['query'], 'bindings' => $row['bindings']], $queries));
        $expected = [['query' => 'insert into "invoices" ("id", "amount") values ('.$id.', '.$amount.')', 'bindings' => [$id, $amount]]];
        if (! $fail) {
            $expected[] = ['query' => 'insert into "invoice_audit" ("invoice_id") values ('.$id.')', 'bindings' => [$id]];
        }
        if ($pdo->operations !== ['begin', $fail ? 'rollback' : 'commit'] || $db->transactionLevel() !== 0 || $pdo->inTransaction() || $rows !== $expected) {
            exit(1);
        }
        $results[] = ['operations' => $pdo->operations, 'queries' => $rows, 'transactionLevel' => $db->transactionLevel()];
    }
    if ($request !== null) {
        echo json_encode(['nonce' => $request['nonce'], 'task' => $task, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
    }
    exit(0);
}

exit(2);
