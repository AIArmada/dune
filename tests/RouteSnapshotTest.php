<?php

declare(strict_types=1);

use AIArmada\Dune\RouteSnapshot;

it('preserves route identity while allowing action class relocation', function (): void {
    $before = [['method' => 'GET|HEAD', 'uri' => 'orders', 'domain' => null, 'name' => 'orders.index', 'middleware' => ['web', 'auth'], 'action' => 'LegacyController']];
    $after = [['method' => 'GET|HEAD', 'uri' => 'orders', 'domain' => null, 'name' => 'orders.index', 'middleware' => "web\nauth", 'action' => 'FeatureController']];
    expect(RouteSnapshot::compare($before, $after)['same'])->toBeTrue();
});

it('detects changed middleware order and route multiplicity', function (): void {
    $route = ['method' => 'POST', 'uri' => 'orders', 'middleware' => ['web', 'auth']];
    $changed = array_replace($route, ['middleware' => ['auth', 'web']]);
    expect(RouteSnapshot::compare([$route], [$changed])['same'])->toBeFalse()
        ->and(RouteSnapshot::compare([$route, $route], [$route])['same'])->toBeFalse();
});

it('rejects malformed route snapshots', function (): void {
    expect(fn () => RouteSnapshot::compare([['uri' => 'orders']], []))->toThrow(RuntimeException::class)
        ->and(RouteSnapshot::decode('[]'))->toBe([]);
    foreach ([
        '{}',
        '{"0":{"method":"GET","uri":"orders","middleware":[]}}',
        '[["GET","orders",[]]]',
        '[{"method":1,"uri":"orders","middleware":[]}]',
        '[{"method":"GET","uri":"orders","middleware":{}}]',
        '[{"method":"GET","uri":"orders","middleware":[1]}]',
    ] as $snapshot) {
        expect(fn () => RouteSnapshot::decode($snapshot))->toThrow(RuntimeException::class);
    }
});
