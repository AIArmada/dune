<?php

declare(strict_types=1);

use App\Platform\FeatureCatalog;

require_once dirname(__DIR__).'/resources/scaffold/app/FeatureCatalog.php.stub';

it('rejects traversal and NUL bytes in platform cache overrides', function (string $override): void {
    $previous = $_SERVER['APP_PLATFORM_CACHE'] ?? null;
    $_SERVER['APP_PLATFORM_CACHE'] = $override;
    try {
        expect(fn () => FeatureCatalog::cachePath(sys_get_temp_dir()))->toThrow(RuntimeException::class, 'Invalid platform cache path.');
    } finally {
        if ($previous === null) {
            unset($_SERVER['APP_PLATFORM_CACHE']);
        } else {
            $_SERVER['APP_PLATFORM_CACHE'] = $previous;
        }
    }
})->with(['../outside/platform.php', '/tmp/../platform.php', "cache\0.php"]);

it('permits only verified Darwin system aliases and rejects nested symlinks', function (): void {
    $root = tempnam(PHP_OS_FAMILY === 'Darwin' ? '/tmp' : sys_get_temp_dir(), 'dune-path-');
    if ($root === false) {
        throw new RuntimeException('Cannot create path fixture.');
    }
    unlink($root);
    if (PHP_OS_FAMILY === 'Darwin') {
        $root = '/tmp/'.basename($root);
    }
    mkdir($root);
    try {
        FeatureCatalog::assertNoSymlink($root.'/cache.php', $root);
        mkdir($root.'/real');
        symlink($root.'/real', $root.'/link');
        expect(fn () => FeatureCatalog::assertNoSymlink($root.'/link/cache.php', $root))->toThrow(RuntimeException::class, 'Symlinked platform cache.')
            ->and(fn () => FeatureCatalog::assertNoSymlink($root.'/link/cache.php', $root.'/link'))->toThrow(RuntimeException::class, 'Symlinked platform cache.');
        if (PHP_OS_FAMILY === 'Darwin') {
            expect(realpath('/tmp'))->toBe('/private/tmp')
                ->and(realpath('/var'))->toBe('/private/var');
            FeatureCatalog::assertNoSymlink('/tmp/dune-platform.php', $root);
            FeatureCatalog::assertNoSymlink('/var/dune-platform.php', $root);
        }
    } finally {
        if (is_link($root.'/link')) {
            unlink($root.'/link');
        }
        if (is_dir($root.'/real')) {
            rmdir($root.'/real');
        }
        rmdir($root);
    }
});
