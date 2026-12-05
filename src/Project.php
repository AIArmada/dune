<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class Project
{
    public function __construct(public string $root) {}

    /** @return array<string, mixed> */
    public function manifest(string $file = 'composer.json'): array
    {
        $value = json_decode((string) file_get_contents($this->root.'/'.$file), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('Expected JSON object: '.$file);
        }

        return $value;
    }

    /** @return list<string> */
    public function developmentDependencyErrors(): array
    {
        $manifests = ['composer.json'];
        foreach (glob($this->root.'/packages/*/composer.json') ?: [] as $path) {
            $manifests[] = substr($path, strlen($this->root) + 1);
        }
        $errors = [];
        foreach ($manifests as $path) {
            $require = $this->manifest($path)['require'] ?? [];
            if (is_array($require) && isset($require['aiarmada/dune'])) {
                $errors[] = $path.' [development-only] Move aiarmada/dune from require to require-dev.';
            }
        }

        return $errors;
    }

    /** @return list<array{namespace: string, path: string, application: bool}> */
    public function sources(): array
    {
        $manifests = ['composer.json'];
        foreach (glob($this->root.'/packages/*/composer.json') ?: [] as $file) {
            $manifests[] = substr($file, strlen($this->root) + 1);
        }
        $sources = [];
        foreach ($manifests as $file) {
            $manifest = $this->manifest($file);
            $prefix = $file === 'composer.json' ? '' : dirname($file).'/';
            $autoload = $manifest['autoload'] ?? [];
            $mappings = is_array($autoload) ? ($autoload['psr-4'] ?? []) : [];
            if (! is_array($mappings)) {
                throw new RuntimeException('Invalid PSR-4 mappings: '.$file);
            }
            foreach ($mappings as $namespace => $paths) {
                if (! is_string($namespace) || $namespace === '') {
                    throw new RuntimeException('Dune requires a nonempty PSR-4 namespace: '.$file);
                }
                if ($file === 'composer.json' && in_array($namespace, ['Database\\Factories\\', 'Database\\Seeders\\'], true)) {
                    continue;
                }
                foreach (is_array($paths) ? $paths : [$paths] as $path) {
                    if (! is_string($path) || $path === '' || str_starts_with($path, '/') || str_contains($path, '..')) {
                        throw new RuntimeException('Unsafe PSR-4 source path: '.$file);
                    }
                    $relative = trim($prefix.$path, '/');
                    if (is_dir($this->root.'/'.$relative)) {
                        $real = realpath($this->root.'/'.$relative);
                        if ($real === false || ! str_starts_with($real, $this->root.'/')) {
                            throw new RuntimeException('Source path escapes project: '.$relative);
                        }
                        $sources[] = ['namespace' => trim($namespace, '\\'), 'path' => $relative, 'application' => $namespace === 'App\\'];
                    }
                }
            }
        }
        if ($sources === []) {
            throw new RuntimeException('No PSR-4 production source directories found.');
        }

        return array_values(array_unique($sources, SORT_REGULAR));
    }

    /** @return list<string> */
    public function paths(): array
    {
        $paths = array_column($this->sources(), 'path');
        foreach (['config', 'routes', 'database', 'bootstrap', 'tests'] as $path) {
            if (is_dir($this->root.'/'.$path)) {
                $paths[] = $path;
            }
        }

        foreach (glob($this->root.'/packages/*/composer.json') ?: [] as $manifest) {
            $package = substr(dirname($manifest), strlen($this->root) + 1);
            foreach (['config', 'routes', 'database', 'tests'] as $directory) {
                $path = $package.'/'.$directory;
                if (is_dir($this->root.'/'.$path)) {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /** @return list<string> */
    public function phpFiles(string $path): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root.'/'.$path, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && ! $file->isLink() && $file->getExtension() === 'php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
                $relative = substr($file->getPathname(), strlen($this->root) + 1);
                if (! preg_match('~/(vendor|node_modules)/~', '/'.$relative) && ! str_starts_with($relative, 'bootstrap/cache/')) {
                    $files[] = $relative;
                }
            }
        }
        sort($files);

        return $files;
    }
}
