<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final readonly class WorkspaceContexts
{
    /** @var array<string, list<string>> */
    public array $observed;

    /** @var array<string, list<string>> */
    public array $possible;

    /** @var array<string, ?string> */
    public array $autoloads;

    /**
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  array<string, array{directory: string, manifest: string, package: ?string, application: bool}>  $coordinates
     */
    public function __construct(Project $project, array $sources, array $coordinates)
    {
        $members = array_keys($coordinates);
        $declared = $project->declaredLocalDependencies($coordinates);
        $installations = ComposerInstallation::contexts($project, $coordinates);
        $observed = [];
        $possible = [];
        $autoloads = [];
        foreach ($coordinates as $member => $coordinate) {
            $manifest = $project->manifest($coordinate['manifest']);
            $prefix = $member === '.' ? '' : $member.'/';
            $mapped = [$member];
            $mappedRoots = [];
            $mappings = $manifest['autoload']['psr-4'] ?? [];
            if (is_array($mappings)) {
                foreach ($mappings as $namespace => $paths) {
                    if (! is_string($namespace)) {
                        continue;
                    }
                    foreach (is_array($paths) ? $paths : [$paths] as $path) {
                        if (! is_string($path)) {
                            continue;
                        }
                        foreach ($sources as $source) {
                            if ($source['namespace'] === rtrim($namespace, '\\') && $source['path'] === trim($prefix.$path, '/')) {
                                $mappedRoots[$source['path']] = true;
                            }
                        }
                    }
                }
            }
            foreach ($members as $candidate) {
                if ($candidate === $member) {
                    continue;
                }
                $roots = array_values(array_filter($sources, static fn (array $source): bool => Project::memberForPath($source['path'], $members) === $candidate));
                if ($roots !== [] && array_all($roots, static fn (array $source): bool => isset($mappedRoots[$source['path']]))) {
                    $mapped[] = $candidate;
                }
            }
            foreach ($installations[$member]['packages'] as $package) {
                if ($package['member'] !== null) {
                    $mapped[] = $package['member'];
                }
            }
            $observed[$member] = self::sorted($mapped);
            $vendor = ComposerInstallation::vendorDirectory($manifest);
            $autoload = $vendor === null ? false : realpath($project->root.'/'.$prefix.$vendor.'/autoload.php');
            $autoloads[$member] = $autoload !== false && is_file($autoload) ? str_replace('\\', '/', $autoload) : null;

            $visible = $observed[$member];
            for ($index = 0; $index < count($visible); $index++) {
                foreach ($declared[$visible[$index]] as $requirement => $dependency) {
                    $matches = array_values(array_filter($installations[$member]['packages'], static fn (array $package): bool => $package['package'] === $requirement || isset($package['aliases'][$requirement])));
                    $candidates = $matches === [] ? $dependency['candidates'] : array_values(array_filter(array_column($matches, 'member'), is_string(...)));
                    foreach ($candidates as $candidate) {
                        if (! in_array($candidate, $visible, true)) {
                            $visible[] = $candidate;
                        }
                    }
                }
            }
            $possible[$member] = self::sorted($visible);
        }
        $this->observed = $observed;
        $this->possible = $possible;
        $this->autoloads = $autoloads;
    }

    /**
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  list<string>  $members
     */
    public function assertUnambiguous(array $sources, array $members): void
    {
        foreach ($this->possible as $context => $visible) {
            $namespaces = [];
            foreach ($sources as $source) {
                if (! in_array(Project::memberForPath($source['path'], $members), $visible, true)) {
                    continue;
                }
                $namespace = strtolower($source['namespace']);
                if (isset($namespaces[$namespace]) && $namespaces[$namespace] !== $source['path']) {
                    throw new RuntimeException('Ambiguous PSR-4 namespace across source roots: '.$source['namespace'].' in dependency context '.$context.' ('.$namespaces[$namespace].' and '.$source['path'].').');
                }
                $namespaces[$namespace] = $source['path'];
            }
        }
    }

    /**
     * @param  list<string>  $paths
     * @return array{contexts: array<string, array{members: list<string>, paths: list<string>}>, missing: list<string>}
     */
    public function analysisPlan(Project $project, array $paths): array
    {
        $members = array_keys($this->observed);
        $contexts = [];
        $covered = [];
        foreach ($this->autoloads as $member => $autoload) {
            if ($autoload === null) {
                continue;
            }
            $directory = $member === '.' ? $project->root : $project->root.'/'.$member;
            if (! str_starts_with($autoload, $directory.'/') || Project::memberForPath(substr($autoload, strlen($project->root) + 1), $members) !== $member) {
                continue;
            }
            $visible = $this->observed[$member];
            $selected = [];
            foreach ($paths as $path) {
                if (in_array(Project::memberForPath($path, $members), $visible, true)) {
                    $selected[] = $path;
                    $covered[$path] = true;
                }
            }
            if ($selected !== []) {
                $contexts[$member] = ['members' => $visible, 'paths' => self::sorted($selected)];
            }
        }

        return ['contexts' => $contexts, 'missing' => self::sorted(array_values(array_diff($paths, array_keys($covered))))];
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

        return $values;
    }
}
