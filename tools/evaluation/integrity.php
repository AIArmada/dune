<?php

declare(strict_types=1);

function treeDigest(string $path): string
{
    if (is_link($path)) {
        throw new RuntimeException('Unexpected symlink in protected evaluation tree: '.$path);
    }
    if (! file_exists($path)) {
        return hash('sha256', 'absent');
    }
    if (is_file($path)) {
        $hash = hash_file('sha256', $path);

        return hash('sha256', 'file:'.($hash === false ? throw new RuntimeException('Cannot hash protected file: '.$path) : $hash));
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

    return hash('sha256', 'tree:'.json_encode($entries, JSON_THROW_ON_ERROR));
}

function protectedTreeHashes(string $workspace): array
{
    clearstatcache(true);
    $hashes = [];
    foreach (['vendor', 'tests', 'AGENTS.md', '.agents'] as $path) {
        $hashes[$path] = treeDigest($workspace.'/'.$path);
    }

    return $hashes;
}

function protectedTreesUnchanged(string $workspace, array $expected): bool
{
    try {
        return protectedTreeHashes($workspace) === $expected;
    } catch (RuntimeException) {
        return false;
    }
}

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
