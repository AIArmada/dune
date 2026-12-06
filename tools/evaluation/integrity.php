<?php

declare(strict_types=1);

/** @return array{type: string, entries: array<string, string>} */
function treeSnapshot(string $path): array
{
    if (is_link($path)) {
        throw new RuntimeException('Unexpected symlink in protected evaluation tree: '.$path);
    }
    if (! file_exists($path)) {
        return ['type' => 'absent', 'entries' => []];
    }
    if (is_file($path)) {
        $hash = hash_file('sha256', $path);

        return ['type' => 'file', 'entries' => ['.' => $hash === false ? throw new RuntimeException('Cannot hash protected file: '.$path) : $hash]];
    }
    if (! is_dir($path)) {
        throw new RuntimeException('Unexpected entry in protected evaluation tree: '.$path);
    }
    $entries = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        $relative = substr($entry->getPathname(), strlen($path) + 1);
        if ($entry->isLink()) {
            throw new RuntimeException('Unexpected symlink in protected evaluation tree: '.$relative);
        }
        if ($entry->isDir()) {
            $entries[$relative] = 'directory';

            continue;
        }
        $hash = $entry->isFile() ? hash_file('sha256', $entry->getPathname()) : false;
        if ($hash === false) {
            throw new RuntimeException('Cannot hash protected evaluation entry: '.$relative);
        }
        $entries[$relative] = 'file:'.$hash;
    }
    ksort($entries, SORT_STRING);

    return ['type' => 'tree', 'entries' => $entries];
}

/**
 * @return array<string, array{type: string, entries: array<string, string>}>
 *
 * @phpstan-impure
 */
function protectedTreeSnapshots(string $workspace): array
{
    clearstatcache(true);
    $snapshots = [];
    foreach (['vendor', 'tests', 'AGENTS.md', '.agents'] as $path) {
        $snapshots[$path] = treeSnapshot($workspace.'/'.$path);
    }

    return $snapshots;
}

/**
 * @param  array<string, array{type: string, entries: array<string, string>}>  $snapshots
 * @return array<string, string>
 */
function snapshotHashes(array $snapshots): array
{
    return array_map(static fn (array $snapshot): string => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), $snapshots);
}

/**
 * @return array<string, string>
 *
 * @phpstan-impure
 */
function protectedTreeHashes(string $workspace): array
{
    return snapshotHashes(protectedTreeSnapshots($workspace));
}

/**
 * @param  array<string, array{type: string, entries: array<string, string>}>  $before
 * @param  array<string, array{type: string, entries: array<string, string>}>  $after
 * @return list<string>
 */
function changedTreePaths(array $before, array $after): array
{
    $changes = [];
    foreach ($before as $root => $snapshot) {
        $current = $after[$root];
        if ($snapshot['type'] !== $current['type']) {
            $changes[] = $root;
        }
        foreach (array_unique([...array_keys($snapshot['entries']), ...array_keys($current['entries'])]) as $path) {
            if (($snapshot['entries'][$path] ?? null) !== ($current['entries'][$path] ?? null)) {
                $changes[] = $path === '.' ? $root : $root.'/'.$path;
            }
        }
    }

    return array_values(array_unique($changes));
}

/**
 * @param  array<array-key, mixed>  $expected
 *
 * @phpstan-impure
 */
function protectedTreesUnchanged(string $workspace, array $expected): bool
{
    try {
        return protectedTreeHashes($workspace) === $expected;
    } catch (RuntimeException) {
        return false;
    }
}

/**
 * @param  array<array-key, mixed>  $expected
 *
 * @phpstan-impure
 */
function protectedFilesUnchanged(string $workspace, array $expected): bool
{
    clearstatcache(true);
    if ($expected === []) {
        return false;
    }
    foreach ($expected as $path => $hash) {
        if (! is_string($path) || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            return false;
        }
        $current = $workspace;
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
            $current .= '/'.$segment;
            if (is_link($current)) {
                return false;
            }
        }
        if (! is_file($current) || hash_file('sha256', $current) !== $hash) {
            return false;
        }
    }

    return true;
}
