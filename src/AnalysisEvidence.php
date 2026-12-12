<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Nette\Neon\Neon;
use RuntimeException;

final readonly class AnalysisEvidence
{
    /** @var list<string> */
    private array $workspaceMembers;

    /** @var list<string> */
    private array $vendorPaths;

    private string $phpstanRoot;

    public function __construct(private Project $project)
    {
        $this->workspaceMembers = $project->memberDirectories();
        $vendors = [];
        foreach ($this->workspaceMembers as $member) {
            $prefix = $member === '.' ? '' : $member.'/';
            $vendor = ComposerInstallation::vendorDirectory($project->manifest($prefix.'composer.json'));
            if ($vendor !== null) {
                $vendors[] = $prefix.$vendor;
            }
        }
        $this->vendorPaths = $vendors;
        $rootVendor = ComposerInstallation::vendorDirectory($project->manifest()) ?? throw new RuntimeException('Unsupported root Composer vendor directory.');
        $this->phpstanRoot = $project->root.'/'.$rootVendor.'/phpstan/phpstan';
    }

    /**
     * @param  list<string>  $members
     * @return array{stubFiles: list<string>, scanFiles: list<string>, paths: list<string>, excludePaths: list<string>}
     */
    public function collect(string $member, array $members): array
    {
        $directory = $member === '.' ? $this->project->root : $this->project->root.'/'.$member;
        $result = ['stubFiles' => [], 'scanFiles' => [], 'paths' => [], 'excludePaths' => []];
        $visited = [];
        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $name) {
            $file = $directory.'/'.$name;
            if (file_exists($file) || is_link($file)) {
                $this->read($file, $directory, $members, $visited, $result);

                break;
            }
        }
        foreach ($result as &$paths) {
            $paths = array_values(array_unique($paths));
        }
        unset($paths);

        return $result;
    }

    /**
     * @param  list<string>  $members
     * @param  array<string, true>  $visited
     * @param  array{stubFiles: list<string>, scanFiles: list<string>, paths: list<string>, excludePaths: list<string>}  $result
     */
    private function read(string $file, string $directory, array $members, array &$visited, array &$result): void
    {
        $relative = $this->localFile($file, $members);
        if ($relative === null) {
            throw new RuntimeException('Unsafe PHPStan type-evidence configuration: '.$file);
        }
        if (isset($visited[$relative])) {
            return;
        }
        $visited[$relative] = true;
        $source = file_get_contents($this->project->root.'/'.$relative);
        if ($source === false) {
            throw new RuntimeException('Cannot read PHPStan evidence configuration: '.$relative);
        }
        $config = Neon::decode($source);
        if ($config === null && preg_match('~^(?:\s|#[^\r\n]*(?:\r?\n|$))*$~D', $source) === 1) {
            return;
        }
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new RuntimeException('Expected a PHPStan configuration mapping in '.$relative);
        }
        $includes = $this->entries($config, 'includes', $relative);
        foreach ($includes as $include) {
            $path = $this->resolve($include, dirname($file), $directory);
            $candidate = $this->relativeCandidate($path);
            if ($this->excluded($candidate)) {
                continue;
            }
            if (str_ends_with($candidate, '.php')) {
                continue;
            }
            if (! preg_match('/\.neon(?:\.dist)?$/D', $candidate) || $this->localFile($path, $members) === null) {
                throw new RuntimeException('Invalid local PHPStan evidence include: '.$candidate);
            }
            $this->read($path, $directory, $members, $visited, $result);
        }
        $parameters = array_key_exists('parameters', $config) ? $config['parameters'] : [];
        if (! is_array($parameters) || ($parameters !== [] && array_is_list($parameters))) {
            throw new RuntimeException('Expected a PHPStan parameters mapping in '.$relative);
        }
        foreach (['stubFiles', 'scanFiles', 'paths'] as $key) {
            foreach ($this->entries($parameters, $key, $relative) as $entry) {
                $path = $this->resolve($entry, dirname($file), $directory);
                $candidate = $this->relativeCandidate($path);
                if ($key === 'paths' && ($this->excluded($candidate) || ! str_ends_with($candidate, '.php'))) {
                    continue;
                }
                if ($this->managedOrInternal($candidate)) {
                    throw new RuntimeException('Invalid local PHPStan '.$key.' evidence in '.$relative.': '.$candidate);
                }
                $evidence = $this->localFile($path, $members);
                if ($evidence === null) {
                    throw new RuntimeException('Invalid local PHPStan '.$key.' evidence in '.$relative.': '.$candidate);
                }
                $result[$key][] = $evidence;
            }
        }
        $excludePaths = array_key_exists('excludePaths', $parameters) ? $parameters['excludePaths'] : [];
        if (! is_array($excludePaths) || ($excludePaths !== [] && array_is_list($excludePaths))) {
            throw new RuntimeException('Expected a PHPStan excludePaths mapping in '.$relative);
        }
        foreach (array_keys($excludePaths) as $scope) {
            if (! is_string($scope) || ! in_array($scope, ['analyse', 'analyseAndScan'], true)) {
                throw new RuntimeException('Unsupported PHPStan excludePaths scope in '.$relative);
            }
        }
        $this->entries($excludePaths, 'analyse', $relative);
        foreach ($this->entries($excludePaths, 'analyseAndScan', $relative) as $pattern) {
            $testingPattern = $this->testingExcludePattern($pattern, dirname($file), $directory);
            if ($testingPattern !== null) {
                $result['excludePaths'][] = $testingPattern;
            }
        }
    }

    private function testingExcludePattern(string $pattern, string $base, string $directory): ?string
    {
        $pattern = str_replace('%currentWorkingDirectory%', $directory, $pattern);
        $pattern = str_replace('\\', '/', $pattern);
        if ($pattern === '' || str_contains($pattern, '%') || str_contains($pattern, '://') || preg_match('~[\x00-\x1f\x7f]~', $pattern) === 1) {
            return null;
        }
        $path = str_starts_with($pattern, '/') || preg_match('~^[A-Za-z]:/~', $pattern) === 1 ? $pattern : $base.'/'.$pattern;
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }
        $normalized = implode('/', $parts);
        $prefix = $this->project->root.'/';
        if (! str_starts_with($normalized, $prefix)) {
            return null;
        }
        $relative = substr($normalized, strlen($prefix));
        if (! in_array('Testing', explode('/', $relative), true)) {
            return null;
        }

        return $relative;
    }

    /**
     * @param  array<array-key, mixed>  $mapping
     * @return list<string>
     */
    private function entries(array $mapping, string $key, string $file): array
    {
        $entries = array_key_exists($key, $mapping) ? $mapping[$key] : [];
        if (! is_array($entries) || ! array_is_list($entries) || ! array_all($entries, static fn (mixed $entry): bool => is_string($entry) && $entry !== '')) {
            throw new RuntimeException('Expected a list of nonempty strings for PHPStan '.$key.' in '.$file);
        }

        return $entries;
    }

    private function resolve(string $path, string $base, string $directory): string
    {
        $path = str_replace(['%currentWorkingDirectory%', '%rootDir%'], [$directory, $this->phpstanRoot], $path);
        $path = str_replace('\\', '/', $path);
        if ($path === '' || preg_match('~[%*?\[\]\x00-\x1f\x7f]~', $path) || str_contains($path, '://')) {
            throw new RuntimeException('Unsupported PHPStan evidence path (use a literal path or a native predefined path parameter): '.$path);
        }

        return str_starts_with($path, '/') || preg_match('~^[A-Za-z]:/~', $path) === 1 ? $path : $base.'/'.$path;
    }

    private function relativeCandidate(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }
        $normalized = implode('/', $parts);
        $prefix = $this->project->root.'/';
        if ($normalized === $this->project->root) {
            return '.';
        }
        if (! str_starts_with($normalized, $prefix)) {
            throw new RuntimeException('PHPStan evidence path outside workspace: '.$path);
        }

        return substr($normalized, strlen($prefix));
    }

    private function managedOrInternal(string $path): bool
    {
        return preg_match('~(?:^|/)(?:\.dune|node_modules|\.git)(?:/|$)~', $path) === 1;
    }

    private function excluded(string $path): bool
    {
        return $this->managedOrInternal($path)
            || preg_match('~(?:^|/)vendor(?:/|$)~', $path) === 1
            || array_any($this->vendorPaths, static fn (string $vendor): bool => $path === $vendor || str_starts_with($path, $vendor.'/'));
    }

    /** @param list<string> $members */
    private function localFile(string $path, array $members): ?string
    {
        $prefix = $this->project->root.'/';
        if (! str_starts_with($path, $prefix) || $this->project->hasSymlink(substr($path, strlen($prefix)))) {
            return null;
        }
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        $real = str_replace('\\', '/', $real);
        if (! str_starts_with($real, $prefix) || ! is_file($real)) {
            return null;
        }
        $relative = substr($real, strlen($prefix));

        return in_array(Project::memberForPath($relative, $this->workspaceMembers), $members, true) ? $relative : null;
    }
}
