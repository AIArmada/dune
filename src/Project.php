<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;

final readonly class Project
{
    public string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('Invalid project directory: '.$root);
        }
        $this->root = rtrim(str_replace('\\', '/', $real), '/');
        if ($this->root === '') {
            throw new RuntimeException('Use a project directory rather than the filesystem root.');
        }
    }

    /** @return array<string, mixed> */
    public function manifest(string $file = 'composer.json'): array
    {
        return JsonDocument::decode($this->readManifest($file), $file);
    }

    private function readManifest(string $file): string
    {
        if ($this->hasSymlink($file)) {
            throw new RuntimeException('Symlinked JSON document: '.$file);
        }
        $contents = file_get_contents($this->root.'/'.$file);
        if ($contents === false) {
            throw new RuntimeException('Cannot read JSON document: '.$file);
        }

        return $contents;
    }

    public function manifestObject(string $file = 'composer.json'): stdClass
    {
        return JsonDocument::decodeObject($this->readManifest($file), $file);
    }

    public function isLaravelApplication(): bool
    {
        $artisan = $this->root.'/artisan';
        if (is_link($artisan)) {
            if (readlink($artisan) !== 'vendor/bin/testbench') {
                throw new RuntimeException('Unsupported artisan symlink; use the canonical Testbench entrypoint or a real Laravel application.');
            }

            return false;
        }

        return is_file($artisan);
    }

    public function applicationDirectory(): ?string
    {
        $manifest = $this->manifest();
        $extra = $manifest['extra'] ?? [];
        $dune = is_array($extra) ? ($extra['dune'] ?? []) : null;
        $directory = is_array($dune) ? ($dune['application'] ?? null) : null;
        if ($directory === null) {
            return $this->isLaravelApplication() ? '' : null;
        }
        if (! is_string($directory) || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $directory) !== 1 || in_array(strtolower($directory), ['app', 'src', 'packages', 'tests', 'vendor', 'node_modules', 'bootstrap', 'database', 'config', 'routes', 'storage'], true) || $this->isLaravelApplication() || $this->hasSymlink($directory.'/artisan') || $this->hasSymlink($directory.'/composer.json') || ! is_file($this->root.'/'.$directory.'/artisan') || ! is_file($this->root.'/'.$directory.'/composer.json')) {
            throw new RuntimeException('Invalid nested Laravel application directory in Composer extra.dune.application.');
        }

        return $directory;
    }

    public function applicationPath(): ?string
    {
        $directory = $this->applicationDirectory();

        return $directory === null ? null : rtrim($this->root.'/'.$directory, '/');
    }

    public function auxiliaryPath(string $relative): string
    {
        return self::memberRelativePath($relative, $this->memberDirectories());
    }

    /** @param list<string> $members */
    public static function memberRelativePath(string $path, array $members): string
    {
        $member = self::memberForPath($path, $members);

        return $member === '.' ? $path : substr($path, strlen($member) + 1);
    }

    /** @return list<string> */
    private function manifestPaths(): array
    {
        $manifests = ['composer.json'];
        $packagesRoot = $this->root.'/packages';
        if (is_link($packagesRoot)) {
            throw new RuntimeException('Symlinked workspace packages directory.');
        }
        if (is_dir($packagesRoot)) {
            $entries = scandir($packagesRoot);
            if ($entries === false) {
                throw new RuntimeException('Cannot scan packages directory: '.$packagesRoot);
            }
            $packageManifests = [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $candidate = $packagesRoot.'/'.$entry.'/composer.json';
                if (is_file($candidate) || is_link($candidate)) {
                    $packageManifests[] = 'packages/'.$entry.'/composer.json';
                }
            }
            sort($packageManifests, SORT_STRING);
            array_push($manifests, ...$packageManifests);
        }
        $application = $this->applicationDirectory();
        if ($application !== null && $application !== '') {
            $manifests[] = $application.'/composer.json';
        }

        $extra = $this->manifestObject()->extra ?? null;
        $dune = $extra instanceof stdClass ? ($extra->dune ?? null) : null;
        if ($dune instanceof stdClass && property_exists($dune, 'workspace')) {
            $workspace = $dune->workspace;
            if (! $workspace instanceof stdClass) {
                throw new RuntimeException('Composer extra.dune.workspace must be an object.');
            }
            $members = property_exists($workspace, 'members') ? $workspace->members : [];
            if (! is_array($members) || ! array_is_list($members)) {
                throw new RuntimeException('Composer extra.dune.workspace.members must be a list of exact relative directories.');
            }
            foreach ($members as $member) {
                if (! is_string($member) || $member === '' || preg_match('~[\\\\:*?\[\]\x00-\x1f\x7f]|(?:^|/)(?:\.{1,2}|vendor|node_modules|\.git)(?:/|$)~i', $member) === 1 || in_array('', explode('/', $member), true)) {
                    throw new RuntimeException('Unsafe workspace member directory.');
                }
                $file = $member.'/composer.json';
                if ($this->hasSymlink($file) || ! is_file($this->root.'/'.$file)) {
                    throw new RuntimeException('Missing or symlinked workspace member manifest: '.$file);
                }
                $parent = $this->root;
                foreach (explode('/', $member) as $segment) {
                    $entries = scandir($parent);
                    if ($entries === false || ! in_array($segment, $entries, true)) {
                        throw new RuntimeException('Noncanonical workspace member directory: '.$member);
                    }
                    $parent .= '/'.$segment;
                }
                $this->manifest($file);
                $manifests[] = $file;
            }
        }

        $manifests = array_values(array_unique(array_slice($manifests, 1)));
        sort($manifests, SORT_STRING);

        return ['composer.json', ...$manifests];
    }

    /** @return list<string> */
    public function memberDirectories(): array
    {
        return array_map(dirname(...), $this->manifestPaths());
    }

    /**
     * @param  list<string>  $members
     * @return array<string, array{directory: string, manifest: string, package: ?string, application: bool}>
     */
    public function memberCoordinates(array $members): array
    {
        $coordinates = [];
        foreach ($members as $member) {
            $prefix = $member === '.' ? '' : $member.'/';
            $manifest = $prefix.'composer.json';
            $name = $this->manifest($manifest)['name'] ?? null;
            if ($name !== null && (! is_string($name) || preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D', $name) !== 1)) {
                throw new RuntimeException('Invalid Composer package identity: '.$manifest);
            }
            if ($member !== '.' && $name === null) {
                throw new RuntimeException('Workspace member requires a Composer package name: '.$manifest);
            }
            $artisan = $this->root.'/'.$prefix.'artisan';
            if (is_link($artisan) && readlink($artisan) !== 'vendor/bin/testbench') {
                throw new RuntimeException('Unsupported artisan symlink in workspace member: '.$member);
            }
            $coordinates[$member] = [
                'directory' => $member,
                'manifest' => $manifest,
                'package' => $name,
                'application' => is_file($artisan) && ! is_link($artisan),
            ];
        }

        return $coordinates;
    }

    /**
     * @param  array<string, array{directory: string, manifest: string, package: ?string, application: bool}>  $coordinates
     * @return array<string, array<string, array{constraint: string, candidates: list<string>, status: string}>>
     */
    public function declaredLocalDependencies(array $coordinates): array
    {
        $identities = [];
        $manifests = [];
        foreach ($coordinates as $member => $coordinate) {
            $manifest = $this->manifest($coordinate['manifest']);
            $manifests[$member] = $manifest;
            $name = $coordinate['package'];
            if ($name !== null) {
                $identities[$name][$member] = true;
            }
            foreach (['replace', 'provide'] as $kind) {
                $aliases = $manifest[$kind] ?? [];
                if (! is_array($aliases)) {
                    throw new RuntimeException('Invalid Composer '.$kind.' declaration: '.$coordinate['manifest']);
                }
                foreach ($aliases as $alias => $constraint) {
                    if (! is_string($alias) || ! is_string($constraint)) {
                        throw new RuntimeException('Invalid Composer '.$kind.' entry: '.$coordinate['manifest']);
                    }
                    $identities[$alias][$member] = true;
                }
            }
        }

        $graph = [];
        foreach ($manifests as $member => $manifest) {
            $dependencies = [];
            $requires = $manifest['require'] ?? [];
            if (! is_array($requires)) {
                throw new RuntimeException('Invalid Composer require declaration: '.$coordinates[$member]['manifest']);
            }
            foreach ($requires as $name => $constraint) {
                if (! is_string($name) || ! is_string($constraint)) {
                    throw new RuntimeException('Invalid Composer require entry: '.$coordinates[$member]['manifest']);
                }
                $candidates = array_keys($identities[$name] ?? []);
                if ($candidates === []) {
                    continue;
                }
                sort($candidates, SORT_STRING);
                $dependencies[$name] = [
                    'constraint' => $constraint,
                    'candidates' => $candidates,
                    'status' => count($candidates) === 1 ? 'declared-candidate' : 'ambiguous-candidates',
                ];
            }
            ksort($dependencies, SORT_STRING);
            $graph[$member] = $dependencies;
        }
        ksort($graph, SORT_STRING);

        return $graph;
    }

    /** @param list<string> $members */
    public static function memberForPath(string $path, array $members): string
    {
        $match = '.';
        foreach ($members as $member) {
            if ($member !== '.' && ($path === $member || str_starts_with($path, $member.'/')) && ($match === '.' || strlen($member) > strlen($match))) {
                $match = $member;
            }
        }

        return $match;
    }

    /**
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @return array<string, list<string>>
     */
    public function workspaceDomains(array $sources): array
    {
        $members = $this->memberDirectories();
        $extra = $this->manifestObject()->extra ?? null;
        $dune = $extra instanceof stdClass ? ($extra->dune ?? null) : null;
        $workspace = $dune instanceof stdClass ? ($dune->workspace ?? null) : null;
        if (! $workspace instanceof stdClass || ! property_exists($workspace, 'domains')) {
            return ['default' => $members];
        }

        $declared = $workspace->domains;
        if (! $declared instanceof stdClass || get_object_vars($declared) === []) {
            throw new RuntimeException('Composer extra.dune.workspace.domains must be a nonempty object.');
        }
        $domains = [];
        $assigned = [];
        foreach (get_object_vars($declared) as $domain => $directories) {
            if (! is_string($domain) || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $domain) !== 1 || ! is_array($directories) || ! array_is_list($directories) || $directories === []) {
                throw new RuntimeException('Invalid workspace deployment domain: '.$domain);
            }
            $seen = [];
            $normalized = [];
            foreach ($directories as $directory) {
                if (! is_string($directory) || ! in_array($directory, $members, true) || isset($seen[$directory])) {
                    throw new RuntimeException('Unknown or duplicate member in workspace deployment domain: '.$domain);
                }
                $seen[$directory] = true;
                $assigned[$directory] = true;
                $normalized[] = $directory;
            }
            sort($normalized, SORT_STRING);
            $domains[$domain] = $normalized;
        }
        foreach ($members as $member) {
            $required = $member !== '.' || $this->isLaravelApplication() || array_any($sources, static fn (array $source): bool => self::memberForPath($source['path'], $members) === '.');
            if ($required && ! isset($assigned[$member])) {
                throw new RuntimeException('Workspace member has no deployment domain: '.$member);
            }
        }
        ksort($domains, SORT_STRING);

        return $domains;
    }

    /** @return array<string, list<string>> */
    public function autoloadFilesByManifest(): array
    {
        $byManifest = [];
        foreach ($this->manifestPaths() as $file) {
            $base = dirname($file);
            $key = $base === '.' ? '' : $base;
            $prefix = $key === '' ? '' : $key.'/';
            $autoload = $this->manifest($file)['autoload'] ?? [];
            $values = is_array($autoload) ? ($autoload['files'] ?? []) : [];
            if (! is_array($values)) {
                continue;
            }
            $files = [];
            foreach ($values as $value) {
                if (! is_string($value) || $value === '' || str_starts_with($value, '/') || str_contains($value, '..')) {
                    continue;
                }
                $normalized = ltrim($value, './');
                $files[] = trim($prefix.$normalized, '/');
            }
            $byManifest[$key] = $files;
        }

        return $byManifest;
    }

    public function usesExternalCi(): bool
    {
        $manifest = $this->manifest();
        $extra = $manifest['extra'] ?? [];
        $dune = is_array($extra) ? ($extra['dune'] ?? []) : null;
        $mode = is_array($dune) ? ($dune['ci'] ?? 'managed') : null;
        if (! in_array($mode, ['managed', 'external'], true)) {
            throw new RuntimeException('Composer extra.dune.ci must be managed or external.');
        }

        return $mode === 'external';
    }

    /** @return list<string> */
    public function developmentDependencyErrors(): array
    {
        $manifests = $this->manifestPaths();
        $errors = [];
        foreach ($manifests as $path) {
            $require = $this->manifest($path)['require'] ?? [];
            if (is_array($require) && isset($require['aiarmada/dune'])) {
                $errors[] = $path.' [development-only] Move aiarmada/dune from require to require-dev.';
            }
        }

        foreach ($manifests as $path) {
            $lock = substr($path, 0, -strlen('composer.json')).'composer.lock';
            if (! is_file($this->root.'/'.$lock) && ! $this->hasSymlink($lock)) {
                continue;
            }
            $packages = $this->manifest($lock)['packages'] ?? [];
            if (is_array($packages)) {
                foreach ($packages as $package) {
                    if (is_array($package) && ($package['name'] ?? null) === 'aiarmada/dune') {
                        $errors[] = $lock.' [development-only] Dune appears in the resolved production dependency graph.';
                    }
                }
            }
        }

        return $errors;
    }

    /** @return list<array{namespace: string, path: string, application: bool}> */
    public function sources(): array
    {
        $manifests = $this->manifestPaths();
        $members = array_map(dirname(...), $manifests);
        $application = $this->applicationDirectory();
        $sources = [];
        $entries = [];
        $databaseMappings = [];
        $testMappings = [];
        foreach ($manifests as $file) {
            $manifest = $this->manifest($file);
            $prefix = $file === 'composer.json' ? '' : dirname($file).'/';
            $autoload = $manifest['autoload'] ?? [];
            if (! is_array($autoload) || ! empty($autoload['psr-0'])) {
                throw new RuntimeException('Production autoload must use PSR-4: '.$file);
            }
            foreach (['files', 'classmap'] as $kind) {
                $values = $autoload[$kind] ?? [];
                if (! is_array($values) || ! array_is_list($values)) {
                    throw new RuntimeException('Invalid production autoload '.$kind.': '.$file);
                }
                foreach ($values as $value) {
                    if (! is_string($value) || $value === '' || str_starts_with($value, '/') || str_contains($value, '//') || str_contains($value, '\\') || str_contains($value, '..') || preg_match('~(^|/)(vendor|node_modules|\.|\.git)(/|$)|[*?]~', $value) === 1) {
                        throw new RuntimeException('Unsafe production autoload '.$kind.': '.$file);
                    }
                    $entries[] = ['kind' => $kind, 'path' => trim($prefix.$value, '/')];
                }
            }
            $mappings = $autoload['psr-4'] ?? [];
            if (! is_array($mappings)) {
                throw new RuntimeException('Invalid PSR-4 mappings: '.$file);
            }
            foreach ($mappings as $namespace => $paths) {
                if (! is_string($namespace) || $namespace === '' || preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+$/D', $namespace) !== 1) {
                    throw new RuntimeException('Dune requires a nonempty canonical PSR-4 namespace: '.$file);
                }
                if (in_array($namespace, ['Database\\Factories\\', 'Database\\Seeders\\'], true)) {
                    $expected = $namespace === 'Database\\Factories\\' ? 'database/factories' : 'database/seeders';
                    $allowed = [$expected, $expected.'/'];
                    if ($file === 'composer.json' && $application !== null && $application !== '') {
                        array_push($allowed, $application.'/'.$expected, $application.'/'.$expected.'/');
                    }
                    if (! is_string($paths) || ! in_array($paths, $allowed, true) || $this->hasSymlink($prefix.rtrim($paths, '/'))) {
                        throw new RuntimeException('Noncanonical Laravel database namespace mapping: '.$namespace);
                    }

                    continue;
                }
                foreach (is_array($paths) ? $paths : [$paths] as $path) {
                    if (! is_string($path) || $path === '' || str_starts_with($path, '/') || str_contains($path, '//') || str_contains($path, '..')) {
                        throw new RuntimeException('Unsafe PSR-4 source path: '.$file);
                    }
                    $relative = trim($prefix.$path, '/');
                    if (preg_match('~(^|/)(vendor|node_modules|\.|\.git)(/|$)~', $relative) === 1 || str_contains($relative, '\\')) {
                        throw new RuntimeException('Excluded or noncanonical PSR-4 source path: '.$relative);
                    }
                    if (preg_match('~^tests(?:/|$)~i', self::memberRelativePath($relative, $members))) {
                        $testMappings[] = 'Move test namespace '.$namespace.' to autoload-dev: '.$file.' ('.$relative.').';

                        continue;
                    }
                    if (preg_match('~^(.+)\\\\Database\\\\(Factories|Seeders)\\\\$~D', $namespace, $databaseMatch) === 1) {
                        $directory = 'database/'.strtolower($databaseMatch[2]);
                        if (self::memberRelativePath($relative, $members) !== $directory || $this->hasSymlink($relative)) {
                            throw new RuntimeException('Noncanonical package database namespace mapping: '.$namespace);
                        }
                        $member = self::memberForPath($relative, $members);
                        $package = $member === '.' ? '' : $member.'/';
                        if (! is_file($this->root.'/'.$package.'composer.json') || $this->hasSymlink($package.'composer.json')) {
                            throw new RuntimeException('Database namespace has no local package manifest: '.$namespace);
                        }
                        $databaseMappings[] = ['namespace' => $databaseMatch[1], 'package' => $package];

                        continue;
                    }
                    if ($this->hasSymlink($relative)) {
                        throw new RuntimeException('Symlinked PSR-4 source path: '.$relative);
                    }
                    if (is_dir($this->root.'/'.$relative)) {
                        $real = realpath($this->root.'/'.$relative);
                        if ($real === false || str_replace('\\', '/', $real) !== $this->root.'/'.$relative) {
                            throw new RuntimeException('Source path escapes project: '.$relative);
                        }
                        $sources[] = ['namespace' => trim($namespace, '\\'), 'path' => $relative, 'application' => $namespace === 'App\\'];
                    }
                }
            }
        }
        if ($testMappings !== []) {
            sort($testMappings);

            throw new RuntimeException(implode(PHP_EOL, $testMappings));
        }
        if ($sources === []) {
            throw new RuntimeException('No PSR-4 production source directories found.');
        }

        $sources = array_values(array_unique($sources, SORT_REGULAR));
        foreach ($databaseMappings as $mapping) {
            $covered = array_any($sources, static fn (array $source): bool => $source['namespace'] === $mapping['namespace'] && (self::memberForPath($source['path'], $members) === ($mapping['package'] === '' ? '.' : rtrim($mapping['package'], '/'))));
            if (! $covered) {
                throw new RuntimeException('Database namespace has no matching capability source: '.$mapping['namespace']);
            }
        }
        $namespaces = [];
        foreach ($sources as $source) {
            $path = $source['path'];
            if (isset($namespaces[$path]) && $namespaces[$path] !== $source['namespace']) {
                throw new RuntimeException('Conflicting PSR-4 namespaces for source path: '.$path);
            }
            $namespaces[$path] = $source['namespace'];
        }
        foreach ($namespaces as $path => $namespace) {
            foreach ($namespaces as $otherPath => $otherNamespace) {
                if ($path === $otherPath) {
                    continue;
                }
                if (str_starts_with($path, $otherPath.'/')) {
                    throw new RuntimeException('Overlapping PSR-4 source roots: '.$otherPath.' and '.$path);
                }
                if (strcasecmp($namespace, $otherNamespace) === 0) {
                    throw new RuntimeException('Ambiguous PSR-4 namespace across source roots: '.$namespace);
                }
            }
        }
        $applicationSource = $application === null ? null : ltrim($application.'/app', '/');
        if ($applicationSource !== null && ($namespaces[$applicationSource] ?? null) !== 'App') {
            throw new RuntimeException('Laravel applications require the App namespace mapped to app/.');
        }
        foreach ($entries as $entry) {
            $path = $entry['path'];
            if (preg_match('~(^|/)(vendor|node_modules|\.|\.git)(/|$)~', $path) === 1 || preg_match('~^bootstrap/cache(?:/|$)~', self::memberRelativePath($path, $members)) === 1) {
                throw new RuntimeException('Excluded directory in production autoload '.$entry['kind'].': '.$path);
            }
            $covered = array_any($sources, static fn (array $source): bool => $path === $source['path'] || str_starts_with($path, $source['path'].'/'));
            if (! $covered || $this->hasSymlink($path) || str_ends_with($path, '.blade.php') || ($entry['kind'] === 'files' && (! is_file($this->root.'/'.$path) || ! str_ends_with($path, '.php'))) || ($entry['kind'] === 'classmap' && ! is_dir($this->root.'/'.$path) && (! is_file($this->root.'/'.$path) || ! str_ends_with($path, '.php')))) {
                throw new RuntimeException('Production autoload '.$entry['kind'].' entry must be inside a scanned PSR-4 source root: '.$path);
            }
            if ($entry['kind'] === 'classmap' && is_dir($this->root.'/'.$path)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root.'/'.$path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
                    if (! $item instanceof SplFileInfo) {
                        continue;
                    }
                    $itemPath = substr(str_replace('\\', '/', $item->getPathname()), strlen($this->root) + 1);
                    if ($item->isLink()) {
                        throw new RuntimeException('Symlinked entry in production autoload classmap: '.$itemPath);
                    }
                    if ($item->isDir() && (in_array($item->getFilename(), ['vendor', 'node_modules', '.git'], true) || preg_match('~^bootstrap/cache$~D', self::memberRelativePath($itemPath, $members)) === 1)) {
                        throw new RuntimeException('Excluded directory in production autoload classmap: '.$itemPath);
                    }
                    if ($item->isFile() && (in_array(strtolower($item->getExtension()), ['inc', 'hh'], true) || str_ends_with(strtolower($item->getFilename()), '.blade.php'))) {
                        throw new RuntimeException('Unsupported Composer classmap file extension outside Dune gates: '.$itemPath);
                    }
                }
            }
        }
        usort($sources, static fn (array $left, array $right): int => strlen($right['path']) <=> strlen($left['path']));

        return $sources;
    }

    /** @return list<string> */
    public function paths(): array
    {
        $paths = array_column($this->sources(), 'path');
        foreach (['config', 'routes', 'database', 'bootstrap', 'tests'] as $path) {
            if ($this->hasSymlink($path)) {
                throw new RuntimeException('Symlinked auxiliary directory: '.$path);
            }
            if (is_dir($this->root.'/'.$path)) {
                $paths[] = $path;
            }
        }

        foreach ($this->manifestPaths() as $manifest) {
            if ($manifest === 'composer.json') {
                continue;
            }
            $package = dirname($manifest);
            foreach (['config', 'routes', 'database', 'bootstrap', 'tests'] as $directory) {
                $path = $package.'/'.$directory;
                if ($this->hasSymlink($path)) {
                    throw new RuntimeException('Symlinked auxiliary directory: '.$path);
                }
                if (is_dir($this->root.'/'.$path)) {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /** @return list<string> */
    public function qualityPaths(): array
    {
        $paths = $this->paths();
        if (($this->manifest()['name'] ?? null) === 'aiarmada/dune') {
            foreach (['tools/evaluation', 'bin'] as $path) {
                if ($this->hasSymlink($path)) {
                    throw new RuntimeException('Symlinked tooling directory: '.$path);
                }
                if (is_dir($this->root.'/'.$path)) {
                    $paths[] = $path;
                }
            }
            if ($this->hasSymlink('bin/dune')) {
                throw new RuntimeException('Symlinked Dune executable.');
            }
            if (is_file($this->root.'/bin/dune')) {
                $paths[] = 'bin/dune';
            }
        }

        return $paths;
    }

    public function hasSymlink(string $path): bool
    {
        $current = $this->root;
        foreach (explode('/', $path) as $segment) {
            $current .= '/'.$segment;
            if (is_link($current)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function phpFiles(string $path): array
    {
        if ($this->hasSymlink($path)) {
            throw new RuntimeException('Symlinked source directory: '.$path);
        }
        $files = [];
        $directory = new RecursiveDirectoryIterator($this->root.'/'.$path, RecursiveDirectoryIterator::SKIP_DOTS);
        $members = $this->memberDirectories();
        $filter = new RecursiveCallbackFilterIterator($directory, function (SplFileInfo $file) use ($members): bool {
            $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($this->root) + 1);
            $local = self::memberRelativePath($relative, $members);
            if (preg_match('~^(?:vendor|node_modules|bootstrap/cache)$~D', $local) === 1) {
                return false;
            }
            if ($file->isLink()) {
                throw new RuntimeException('Symlinked source entry: '.$relative);
            }

            return true;
        });
        $iterator = new RecursiveIteratorIterator($filter);
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($this->root) + 1);
            }
        }
        sort($files);

        return $files;
    }
}
