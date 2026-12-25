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
        $mode = fileperms($path);

        return ['type' => 'file', 'entries' => ['.' => ($hash === false ? throw new RuntimeException('Cannot hash protected file: '.$path) : $hash).':'.($mode === false ? '?' : decoct($mode & 0777))]];
    }
    if (! is_dir($path)) {
        throw new RuntimeException('Unexpected entry in protected evaluation tree: '.$path);
    }
    $rootMode = fileperms($path);
    $entries = ['.' => 'directory:'.($rootMode === false ? '?' : decoct($rootMode & 0777))];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        $relative = substr($entry->getPathname(), strlen($path) + 1);
        if ($entry->isLink()) {
            throw new RuntimeException('Unexpected symlink in protected evaluation tree: '.$relative);
        }
        $mode = decoct((fileperms($entry->getPathname()) ?: 0) & 0777);
        if ($entry->isDir()) {
            $entries[$relative] = 'directory:'.$mode;

            continue;
        }
        $hash = $entry->isFile() ? hash_file('sha256', $entry->getPathname()) : false;
        if ($hash === false) {
            throw new RuntimeException('Cannot hash protected evaluation entry: '.$relative);
        }
        $entries[$relative] = 'file:'.$hash.':'.$mode;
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

/** @param array<array-key, mixed> $left
 *  @param array<array-key, mixed> $right */
function hashMapsEqual(array $left, array $right): bool
{
    ksort($left, SORT_STRING);
    ksort($right, SORT_STRING);

    return $left === $right;
}

/**
 * @param  array<array-key, mixed>  $expected
 *
 * @phpstan-impure
 */
function protectedTreesUnchanged(string $workspace, array $expected): bool
{
    try {
        return hashMapsEqual(protectedTreeHashes($workspace), $expected);
    } catch (Throwable) {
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

function regularFileContents(string $path, string $label): string
{
    clearstatcache(true, $path);
    if (is_link($path) || ! is_file($path)) {
        throw new RuntimeException($label.' must be a regular non-symlink file: '.$path);
    }
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read '.$label.': '.$path);
    }

    return $contents;
}

function regularFileHash(string $path, string $label): string
{
    return hash('sha256', regularFileContents($path, $label));
}

function regularFileHashWithin(string $root, string $relative, string $label): string
{
    $current = $root;
    foreach (explode('/', $relative) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            throw new RuntimeException($label.' has an unsafe relative path: '.$relative);
        }
        $current .= '/'.$segment;
        if (is_link($current)) {
            throw new RuntimeException($label.' contains a symlink: '.$relative);
        }
    }

    return regularFileHash($current, $label);
}

function canonicalDirectoryPath(string $path): string
{
    clearstatcache(true, $path);
    if ($path === '' || ! str_starts_with($path, '/')) {
        throw new RuntimeException('Expected an absolute directory path: '.$path);
    }
    if (is_link($path)) {
        throw new RuntimeException('Directory path may not be a symlink: '.$path);
    }
    $real = realpath($path);
    if ($real !== false) {
        if (! is_dir($real)) {
            throw new RuntimeException('Expected a directory: '.$path);
        }

        return $real === '/' ? '/' : rtrim($real, '/');
    }
    $parent = dirname($path);
    if ($parent === $path) {
        throw new RuntimeException('Cannot resolve directory path: '.$path);
    }
    $parentReal = realpath($parent);
    if ($parentReal === false || ! is_dir($parentReal) || is_link($parent)) {
        throw new RuntimeException('Directory parent must exist and not be a symlink: '.$parent);
    }
    $name = basename($path);
    if ($name === '' || $name === '.' || $name === '..') {
        throw new RuntimeException('Invalid directory name: '.$path);
    }

    return ($parentReal === '/' ? '' : rtrim($parentReal, '/')).'/'.$name;
}

function assertDistinctDirectories(string $controlDir, string $workspacesDir): void
{
    $control = canonicalDirectoryPath($controlDir);
    $workspaces = canonicalDirectoryPath($workspacesDir);
    if ($control === $workspaces || str_starts_with($control, $workspaces.'/') || str_starts_with($workspaces, $control.'/')) {
        throw new RuntimeException('Control and workspace directories must be distinct and not nested.');
    }
}

function directoryTreeHash(string $directory): string
{
    $snapshot = treeSnapshot($directory);
    if ($snapshot['type'] !== 'tree') {
        throw new RuntimeException('Expected a directory tree: '.$directory);
    }

    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
}

function copyTreeStrict(string $source, string $destination): void
{
    clearstatcache(true, $source);
    if (is_link($source) || ! is_dir($source)) {
        throw new RuntimeException('Expected a regular source directory: '.$source);
    }
    if (is_link($destination)) {
        throw new RuntimeException('Destination may not be a symlink: '.$destination);
    }
    if (! is_dir($destination) && ! mkdir($destination, 0700, true)) {
        throw new RuntimeException('Cannot create destination directory: '.$destination);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    $directories = [[$destination, $source]];
    foreach ($iterator as $entry) {
        if (! $entry instanceof SplFileInfo) {
            throw new RuntimeException('Unexpected filesystem entry in '.$source);
        }
        if ($entry->isLink()) {
            throw new RuntimeException('Unexpected symlink in evaluation tree: '.$entry->getPathname());
        }
        $relative = substr($entry->getPathname(), strlen($source) + 1);
        $target = $destination.'/'.$relative;
        if ($entry->isDir()) {
            if (! is_dir($target) && ! mkdir($target, 0700, true)) {
                throw new RuntimeException('Cannot create scoring directory: '.$target);
            }
            $directories[] = [$target, $entry->getPathname()];

            continue;
        }
        if (! $entry->isFile()) {
            throw new RuntimeException('Unexpected special file in evaluation tree: '.$entry->getPathname());
        }
        $contents = file_get_contents($entry->getPathname());
        if ($contents === false || file_put_contents($target, $contents) === false) {
            throw new RuntimeException('Cannot copy evaluation entry: '.$relative);
        }
        $mode = fileperms($entry->getPathname());
        if ($mode !== false && ! chmod($target, $mode & 0777)) {
            throw new RuntimeException('Cannot preserve evaluation entry mode: '.$relative);
        }
    }
    foreach (array_reverse($directories) as [$target, $sourcePath]) {
        $mode = fileperms($sourcePath);
        if ($mode !== false && ! chmod($target, $mode & 0777)) {
            throw new RuntimeException('Cannot preserve evaluation directory mode: '.$target);
        }
    }
}

function removeTree(string $directory): void
{
    clearstatcache(true, $directory);
    if (is_link($directory) || is_file($directory)) {
        unlink($directory);

        return;
    }
    if (! is_dir($directory)) {
        return;
    }
    chmod($directory, 0700);
    $writable = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($writable as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            chmod($entry->getPathname(), 0700);
        }
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        if (! $entry instanceof SplFileInfo) {
            continue;
        }
        if ($entry->isLink() || ! $entry->isDir()) {
            unlink($entry->getPathname());

            continue;
        }
        rmdir($entry->getPathname());
    }
    rmdir($directory);
}

/**
 * @return array<string, string>
 *
 * @phpstan-impure
 */
function directoryFileHashes(string $directory): array
{
    $snapshot = treeSnapshot($directory);
    if ($snapshot['type'] === 'absent') {
        return [];
    }
    if ($snapshot['type'] === 'file') {
        return ['.' => explode(':', $snapshot['entries']['.'], 2)[0]];
    }
    $hashes = [];
    foreach ($snapshot['entries'] as $relative => $entry) {
        if (str_starts_with($entry, 'file:')) {
            $hashes[$relative] = explode(':', substr($entry, 5), 2)[0];
        }
    }
    ksort($hashes, SORT_STRING);

    return $hashes;
}

/**
 * @return array{harness: array<string, string>, sources: array<string, string>, policyManifest: string, packageLock: ?string}
 *
 * @phpstan-impure
 */
function provenanceHashes(string $packageRoot): array
{
    $harness = directoryFileHashes($packageRoot.'/tools/evaluation');
    $sources = [];
    foreach (['src', 'bin', 'resources/boost'] as $directory) {
        foreach (directoryFileHashes($packageRoot.'/'.$directory) as $relative => $hash) {
            $sources[$directory.'/'.$relative] = $hash;
        }
    }
    $sources['resources/rule-coverage.json'] = regularFileHash($packageRoot.'/resources/rule-coverage.json', 'rule coverage');
    ksort($sources, SORT_STRING);
    $lockPath = $packageRoot.'/composer.lock';
    $packageLock = is_link($lockPath) ? throw new RuntimeException('Package composer.lock may not be a symlink: '.$lockPath) : (file_exists($lockPath) ? regularFileHash($lockPath, 'package composer.lock') : null);

    return [
        'harness' => $harness,
        'sources' => $sources,
        'policyManifest' => regularFileHash($packageRoot.'/composer.json', 'package composer.json'),
        'packageLock' => $packageLock,
    ];
}

/** @return array{lower: float, upper: float}|null */
function wilsonInterval(int $passed, int $total, float $z = 1.959963984540054): ?array
{
    if ($total < 0 || $passed < 0 || $passed > $total) {
        throw new RuntimeException('Wilson interval requires 0 <= passed <= total.');
    }
    if ($total === 0) {
        return null;
    }
    $rate = $passed / $total;
    $denominator = 1 + ($z * $z) / $total;
    $centre = ($rate + ($z * $z) / (2 * $total)) / $denominator;
    $margin = $z * sqrt(($rate * (1 - $rate)) / $total + ($z * $z) / (4 * $total * $total)) / $denominator;

    return ['lower' => max(0.0, $centre - $margin), 'upper' => min(1.0, $centre + $margin)];
}
