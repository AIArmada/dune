<?php

declare(strict_types=1);

namespace App\Platform;

use RuntimeException;

final class FeatureCatalog
{
    /** @var array<string, array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>}> */
    private static array $memory = [];

    public static function flushMemory(): void
    {
        self::$memory = [];
    }

    public static function cachePath(string $root): string
    {
        $override = $_SERVER['APP_PLATFORM_CACHE'] ?? $_ENV['APP_PLATFORM_CACHE'] ?? getenv('APP_PLATFORM_CACHE');
        if (is_string($override) && $override !== '') {
            $segments = explode('/', DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $override) : $override);
            if (str_contains($override, "\0") || in_array('..', $segments, true)) {
                throw new RuntimeException('Invalid platform cache path.');
            }
            $isAbsolute = str_starts_with($override, '/')
                || (DIRECTORY_SEPARATOR === '\\' && (str_starts_with($override, '\\') || preg_match('/^[A-Za-z]:[\/\\\\]/', $override) === 1));
            if ($isAbsolute) {
                return $override;
            }

            return DIRECTORY_SEPARATOR === '\\'
                ? rtrim($root, '/\\').'/'.ltrim($override, '/\\')
                : rtrim($root, '/').'/'.ltrim($override, '/');
        }

        return rtrim($root, '/').'/bootstrap/cache/platform.php';
    }

    public static function assertNoSymlink(string $path, string $root): void
    {
        self::assertPathHasNoSymlink($root);
        self::assertPathHasNoSymlink($path);
    }

    private static function assertPathHasNoSymlink(string $path): void
    {
        $cleanPath = DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
        $current = '';
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^([A-Za-z]:)\/(.*)$/D', $cleanPath, $match) === 1) {
            $current = $match[1];
            $remainder = $match[2];
        } elseif (str_starts_with($cleanPath, '/')) {
            $remainder = ltrim($cleanPath, '/');
        } else {
            $remainder = '';
        }

        if ($remainder === '') {
            $current = '';
            foreach (explode('/', $cleanPath) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                $current = $current === '' ? $segment : $current.'/'.$segment;
                if (is_link($current)) {
                    throw new RuntimeException('Symlinked platform cache.');
                }
            }

            return;
        }

        foreach (explode('/', $remainder) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $current .= '/'.$segment;
            if (is_link($current) && ! self::isDarwinSystemAlias($current)) {
                throw new RuntimeException('Symlinked platform cache.');
            }
        }
    }

    private static function isDarwinSystemAlias(string $path): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && match ($path) {
            '/tmp' => realpath($path) === '/private/tmp',
            '/var' => realpath($path) === '/private/var',
            default => false,
        };
    }

    /** @return array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>} */
    public static function load(string $root, bool $useCache = true): array
    {
        $root = rtrim($root, '/');
        if (! $useCache) {
            return self::scan($root);
        }
        $file = self::cachePath($root);
        $cacheKey = $root.'|'.$file;
        self::assertNoSymlink($file, $root);
        if (isset(self::$memory[$cacheKey])) {
            return self::$memory[$cacheKey];
        }
        if (is_file($file)) {
            /** @var mixed $cached */
            $cached = require $file;
            if (! is_array($cached) || ! is_array($cached['features'] ?? null) || ! is_array($cached['owners'] ?? null) || ! is_array($cached['writes'] ?? null) || ! is_array($cached['extensions'] ?? null)) {
                throw new RuntimeException('Invalid platform cache; clear and regenerate it.');
            }

            /** @var array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>} $cached */
            return self::$memory[$cacheKey] = $cached;
        }

        return self::$memory[$cacheKey] = self::scan($root);
    }

    /** @return array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>} */
    public static function scan(string $root): array
    {
        return CatalogScanner::scan(rtrim($root, '/').'/app', 'App', 'FeatureServiceProvider');
    }
}
