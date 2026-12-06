<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

$task = $argv[1] ?? '';
$root = $argv[2] ?? '';
require $root.'/vendor/autoload.php';

spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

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
    foreach ([[42, 100], [7, 199], [0, 0]] as [$id, $amount]) {
        $queries = $connection->pretend(fn () => $handle->invoke($instance, $connection->table('invoices'), $id, $amount));
        if (count($queries) !== 1 || ($queries[0]['bindings'] ?? null) !== [$id, $amount] || ! str_contains(strtolower($queries[0]['query']), 'insert into "invoices"')) {
            exit(1);
        }
    }
    exit(0);
}

exit(2);
