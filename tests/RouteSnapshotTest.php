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

it('matches unnamed routes against Laravel generated cache names without masking real name changes', function (): void {
    $uncached = [['method' => 'GET|HEAD', 'uri' => 'up', 'domain' => null, 'name' => null, 'middleware' => []]];
    $cached = [['method' => 'GET|HEAD', 'uri' => 'up', 'domain' => null, 'name' => 'generated::AbCdEfGhIjKlMnOp', 'middleware' => []]];
    $named = [['method' => 'GET|HEAD', 'uri' => 'up', 'domain' => null, 'name' => 'health.up', 'middleware' => []]];
    $differentGenerated = [['method' => 'GET|HEAD', 'uri' => 'up', 'domain' => null, 'name' => 'generated::short', 'middleware' => []]];

    expect(RouteSnapshot::compare($uncached, $cached)['same'])->toBeTrue()
        ->and(RouteSnapshot::compare($uncached, $named)['same'])->toBeFalse()
        ->and(RouteSnapshot::compare($named, $cached)['same'])->toBeFalse()
        ->and(RouteSnapshot::compare($uncached, $differentGenerated)['same'])->toBeFalse();
});


it('requires exact complete route origin evidence including duplicate multiplicity', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'dune-origins-');
    if ($file === false) {
        throw new RuntimeException('Cannot create route evidence fixture.');
    }
    $route = ['method' => 'GET|HEAD', 'uri' => 'orders', 'middleware' => []];
    $key = RouteSnapshot::provenanceSignature(null, 'GET|HEAD', 'orders', null);
    $entry = ['registration' => '/project/routes/web.php', 'handler' => '/vendor/controller.php'];
    try {
        foreach ([
            '{',
            '{"schema":1,"routes":{}}',
            json_encode(['schema' => 1, 'routes' => [$key => [$entry]]], JSON_THROW_ON_ERROR),
            json_encode(['schema' => 1, 'routes' => [$key => [$entry, $entry, $entry]]], JSON_THROW_ON_ERROR),
            json_encode(['schema' => 1, 'routes' => [$key => [$entry, ['registration' => '', 'handler' => '']]]], JSON_THROW_ON_ERROR),
            json_encode(['schema' => 1, 'routes' => [$key => [$entry, $entry], 'extra' => [$entry]]], JSON_THROW_ON_ERROR),
        ] as $invalid) {
            file_put_contents($file, $invalid);
            expect(fn () => RouteSnapshot::readOrigins($file, [$route, $route]))->toThrow(RuntimeException::class);
        }
        file_put_contents($file, json_encode(['schema' => 1, 'routes' => [$key => [$entry, $entry]]], JSON_THROW_ON_ERROR));
        expect(RouteSnapshot::readOrigins($file, [$route, $route]))->toBe([$key => [$entry, $entry]]);
        file_put_contents($file, '{"schema":1,"routes":{}}');
        expect(RouteSnapshot::readOrigins($file, []))->toBe([]);
    } finally {
        unlink($file);
    }
    expect(fn () => RouteSnapshot::readOrigins($file, []))->toThrow(RuntimeException::class);
});
