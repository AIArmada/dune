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

if ($task === 'public-api') {
    $implementation = 'App\\Features\\Billing\\Actions\\CalculateFee';
    $quote = 'App\\Features\\Shipping\\Actions\\Quote';
    if (! class_exists($quote) || ! class_exists($implementation)) {
        exit(1);
    }
    $parameter = new ReflectionClass($quote)->getConstructor()?->getParameters()[0] ?? null;
    $contract = $parameter?->getType();
    if (! $contract instanceof ReflectionNamedType || ! str_starts_with($contract->getName(), 'App\\Features\\Billing\\Api\\') || ! interface_exists($contract->getName()) || ! is_subclass_of($implementation, $contract->getName())) {
        exit(1);
    }
    $instance = new $quote(new $implementation);
    if (! method_exists($instance, 'handle')) {
        exit(1);
    }
    foreach ([0 => 0, 100 => 105, 1000 => 1050, 199 => 208] as $subtotal => $expected) {
        if ($instance->handle($subtotal) !== $expected) {
            exit(1);
        }
    }
    exit(0);
}

if ($task === 'write-owner') {
    $writer = 'App\\Features\\Billing\\Actions\\IssueInvoice';
    $old = 'App\\Features\\Billing\\Queries\\InvoiceQuery';
    if (! class_exists($writer) || method_exists($old, 'write')) {
        exit(1);
    }
    $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'));
    $instance = new $writer;
    if (! method_exists($instance, 'handle')) {
        exit(1);
    }
    foreach ([[42, 100], [7, 199], [0, 0]] as [$id, $amount]) {
        $queries = $connection->pretend(fn () => $instance->handle($connection->table('invoices'), $id, $amount));
        if (count($queries) !== 1 || ($queries[0]['bindings'] ?? null) !== [$id, $amount] || ! str_contains(strtolower($queries[0]['query']), 'insert into "invoices"')) {
            exit(1);
        }
    }
    exit(0);
}

exit(2);
