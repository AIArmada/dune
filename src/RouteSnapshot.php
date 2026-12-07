<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final class RouteSnapshot
{
    /** @return list<array<string, mixed>> */
    public static function read(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Cannot read route snapshot: '.$path);
        }

        return self::decode($raw);
    }

    /** @return list<array<string, mixed>> */
    public static function decode(string $raw): array
    {
        $rows = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Expected an artisan route:list --json array.');
        }
        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                throw new RuntimeException('Invalid route snapshot row.');
            }
            $row = get_object_vars($row);
            if (! isset($row['method'], $row['uri'], $row['middleware'])) {
                throw new RuntimeException('Invalid route snapshot row.');
            }
            $result[] = ['method' => $row['method'], 'uri' => $row['uri'], 'middleware' => $row['middleware'], 'domain' => $row['domain'] ?? null, 'name' => $row['name'] ?? null];
        }

        self::counts($result);

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{same: bool, removed: array<string, int>, added: array<string, int>}
     */
    public static function compare(array $before, array $after): array
    {
        $old = self::counts($before);
        $new = self::counts($after);
        $removed = [];
        $added = [];
        foreach ($old as $signature => $count) {
            $delta = $count - ($new[$signature] ?? 0);
            if ($delta > 0) {
                $removed[$signature] = $delta;
            }
        }
        foreach ($new as $signature => $count) {
            $delta = $count - ($old[$signature] ?? 0);
            if ($delta > 0) {
                $added[$signature] = $delta;
            }
        }

        return ['same' => $removed === [] && $added === [], 'removed' => $removed, 'added' => $added];
    }

    /**
     * @param  list<string>  $featureNamespaces
     * @param  list<string>  $featurePaths
     * @param  array<string, list<string>>  $routeOrigins
     * @return list<string>
     */
    public static function emptyFeatureMiddlewareRoutes(string $raw, array $featureNamespaces, array $featurePaths, array $routeOrigins = []): array
    {
        $rows = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Expected an artisan route:list --json array.');
        }
        $isProjectPath = static fn (string $candidate): bool => $candidate !== '' && array_any($featurePaths, static fn (string $prefix): bool => str_starts_with($candidate, $prefix));
        $empty = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                throw new RuntimeException('Invalid route snapshot row.');
            }
            $data = get_object_vars($row);
            if (! isset($data['method'], $data['uri'], $data['middleware'])) {
                throw new RuntimeException('Invalid route snapshot row.');
            }
            if (($data['vendor'] ?? false) === true) {
                continue;
            }
            $domain = is_string($data['domain'] ?? null) ? $data['domain'] : null;
            $name = is_string($data['name'] ?? null) ? self::normalizeName($data['name']) : null;
            $method = is_string($data['method']) ? $data['method'] : '';
            $uri = is_string($data['uri']) ? $data['uri'] : '';
            $action = is_string($data['action'] ?? null) ? ltrim($data['action'], '\\') : '';
            $path = is_string($data['path'] ?? null) ? str_replace('\\', '/', $data['path']) : '';
            $signature = json_encode([$domain, $method, $uri, $name], JSON_THROW_ON_ERROR);
            $matchedOrigins = $routeOrigins[$signature] ?? [];
            $isFrameworkShortcut = in_array($action, ['Illuminate\\Routing\\RedirectController', 'Illuminate\\Routing\\ViewController'], true);
            $hasProjectOrigin = array_any(
                $matchedOrigins,
                static fn (string $origin): bool => ($origin === RouteOriginProvider::ROUTE_SERVICE_PROVIDER_ORIGIN && $isFrameworkShortcut)
                    || $isProjectPath(str_replace('\\', '/', $origin)),
            );
            $isFeature = ($action !== '' && array_any($featureNamespaces, static fn (string $prefix): bool => str_starts_with($action, $prefix)))
                || $isProjectPath($path)
                || $hasProjectOrigin;
            if (! $isFeature) {
                continue;
            }
            $middleware = $data['middleware'];
            if (is_string($middleware)) {
                $middleware = array_values(array_filter(array_map(trim(...), explode("\n", $middleware)), static fn (string $item): bool => $item !== ''));
            } elseif (is_array($middleware)) {
                $middleware = array_values(array_filter($middleware, static fn (mixed $item): bool => is_string($item) && trim($item) !== ''));
            }
            if ($middleware === [] && is_string($data['method']) && is_string($data['uri'])) {
                $empty[] = $data['method'].' '.$data['uri'];
            }
        }

        return array_values(array_unique($empty));
    }

    public static function normalizeName(?string $name): ?string
    {
        if ($name !== null && preg_match('/^generated::[A-Za-z0-9]{16}$/D', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private static function counts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $method = $row['method'] ?? null;
            $uri = $row['uri'] ?? null;
            $domain = $row['domain'] ?? null;
            $name = $row['name'] ?? null;
            $middleware = $row['middleware'] ?? null;
            if (is_string($middleware)) {
                $middleware = array_values(array_filter(array_map(trim(...), explode("\n", $middleware)), static fn (string $item): bool => $item !== ''));
            }
            if (! is_string($method) || ! is_string($uri) || ($domain !== null && ! is_string($domain)) || ($name !== null && ! is_string($name)) || ! is_array($middleware) || ! array_is_list($middleware) || array_any($middleware, static fn (mixed $item): bool => ! is_string($item))) {
                throw new RuntimeException('Invalid route signature.');
            }
            $signature = json_encode([$domain, $method, $uri, self::normalizeName($name), $middleware], JSON_THROW_ON_ERROR);
            $counts[$signature] = ($counts[$signature] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
