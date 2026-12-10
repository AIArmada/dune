<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final readonly class CatalogSet
{
    /** @var list<Catalog> */
    public array $catalogs;

    /** @var list<string> */
    public array $members;

    /** @var array<string, list<string>> */
    public array $domains;

    /** @var array<string, array{directory: string, manifest: string, package: ?string, application: bool}> */
    public array $coordinates;

    /** @var array<string, array<string, array{constraint: string, candidates: list<string>, status: string}>> */
    public array $declaredDependencies;

    /** @var array<string, array<string, mixed>> */
    public array $installedDependencies;

    /** @var array<string, array<string, array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string}>> */
    private array $owners;

    public WorkspaceContexts $contexts;

    public function __construct(Project $project)
    {
        $sources = $project->sources();
        $this->members = $project->memberDirectories();
        $this->coordinates = $project->memberCoordinates($this->members);
        $this->declaredDependencies = $project->declaredLocalDependencies($this->coordinates);
        $this->installedDependencies = ComposerInstallation::evidence($project, $this->coordinates, $this->declaredDependencies);
        $this->contexts = new WorkspaceContexts($project, $sources, $this->coordinates);
        $this->domains = $project->workspaceDomains($sources);
        $catalogs = [];
        $owners = [];
        foreach (array_keys($this->domains) as $domain) {
            $owners[$domain] = [];
        }
        foreach ($sources as $source) {
            $catalog = new Catalog($project, $source);
            $domains = $this->domainsForPath($source['path']);
            $member = Project::memberForPath($source['path'], $this->members);
            foreach ($catalog->owners as $resource => $feature) {
                $record = [
                    'resource' => $resource,
                    'path' => $source['path'],
                    'feature' => $catalog->featureNamespace($feature),
                    'feature_id' => $catalog->featurePath($feature),
                    'member' => $member,
                    'package' => $this->coordinates[$member]['package'],
                    'manifest' => $catalog->featurePath($feature).'/feature.json',
                ];
                foreach ($domains as $domain) {
                    if (isset($owners[$domain][$resource])) {
                        throw new RuntimeException('Duplicate resource across project source roots in deployment domain '.$domain.': '.$resource.' ('.$owners[$domain][$resource]['path'].' and '.$source['path'].').');
                    }
                    $owners[$domain][$resource] = $record;
                }
            }
            $catalogs[] = $catalog;
        }
        $this->catalogs = $catalogs;
        $this->owners = $owners;
    }

    /** @return array<string, mixed> */
    public function featureContext(Project $project, string $id): array
    {
        foreach ($this->catalogs as $catalog) {
            foreach ($catalog->features as $feature) {
                $path = $catalog->featurePath($feature);
                if ($id !== $path && ! str_starts_with($id, $path.'/')) {
                    continue;
                }
                $files = $project->phpFiles($path);
                if ($id !== $path && $id !== $path.'/feature.json' && ! in_array($id, $files, true)) {
                    continue;
                }
                $member = Project::memberForPath($path, $this->members);
                $namespace = $catalog->featureNamespace($feature);
                $resources = array_keys(array_filter($catalog->owners, static fn (string $owner): bool => $owner === $feature));
                sort($resources, SORT_STRING);
                $exports = array_values(array_filter(array_keys($catalog->exports), static fn (string $class): bool => str_starts_with($class, $namespace.'\\')));
                sort($exports, SORT_STRING);
                $public = array_values(array_filter($files, static fn (string $file): bool => str_starts_with($file, $path.'/Api/') || in_array($namespace.'\\'.str_replace('/', '\\', substr($file, strlen($path) + 1, -4)), $exports, true)));
                $tests = ($member === '.' ? '' : $member.'/').'tests';

                return [
                    'feature_id' => $path,
                    'feature' => $namespace,
                    'member' => $this->coordinates[$member],
                    'domains' => $this->domainsForPath($path),
                    'declared_local_dependencies' => $this->declaredDependencies[$member],
                    'installed_local_dependency_evidence' => $this->installedDependencies[$member],
                    'possible_composer_contexts' => $this->contextMembership($member, false),
                    'observed_composer_contexts' => $this->contextMembership($member, true),
                    'manifest' => $path.'/feature.json',
                    'owns' => $resources,
                    'exports' => $exports,
                    'php_files' => $files,
                    'public_files' => $public,
                    'member_test_root' => is_dir($project->root.'/'.$tests) ? $tests : null,
                ];
            }
        }

        throw new RuntimeException('Unknown feature ID: '.$id.'. Run inventory and use the exact repository-relative feature path, manifest or PHP file.');
    }

    /** @return list<string> */
    public function contextMembership(string $member, bool $observed): array
    {
        $contexts = $observed ? $this->contexts->observed : $this->contexts->possible;

        return array_keys(array_filter($contexts, static fn (array $members): bool => in_array($member, $members, true)));
    }

    /**
     * @param  list<Catalog>  $ordered
     * @return array{targets: list<Catalog>, ambiguous: bool, host_only: bool}
     */
    public function dependencyTargets(string $member, string $class, array $ordered): array
    {
        $matches = array_values(array_filter($ordered, static fn (Catalog $catalog): bool => str_starts_with($class, $catalog->source['namespace'].'\\')));
        if (count($matches) <= 1) {
            return ['targets' => $matches, 'ambiguous' => false, 'host_only' => false];
        }

        $targets = [];
        $ambiguous = false;
        foreach ($this->contexts->possible as $visible) {
            if (! in_array($member, $visible, true)) {
                continue;
            }
            $candidates = array_values(array_filter($matches, fn (Catalog $catalog): bool => in_array(Project::memberForPath($catalog->source['path'], $this->members), $visible, true)));
            if ($candidates === []) {
                $longest = strlen($matches[0]->source['namespace']);
                $candidates = array_values(array_filter($matches, static fn (Catalog $catalog): bool => strlen($catalog->source['namespace']) === $longest));
                if (count($candidates) !== 1) {
                    $ambiguous = true;

                    continue;
                }
            }
            $candidate = $candidates[0];
            $targets[$candidate->source['path']] = $candidate;
        }

        return [
            'targets' => array_values($targets),
            'ambiguous' => $ambiguous,
            'host_only' => $targets === [] && array_all($matches, static fn (Catalog $catalog): bool => $catalog->source['application']),
        ];
    }

    public function featureIdForPath(string $path): ?string
    {
        foreach ($this->catalogs as $catalog) {
            $prefix = $catalog->source['path'].'/';
            if (! str_starts_with($path, $prefix)) {
                continue;
            }
            $feature = $catalog->feature(substr($path, strlen($prefix)));

            return $feature !== null && in_array($feature, $catalog->features, true) ? $catalog->featurePath($feature) : null;
        }

        return null;
    }

    /** @return list<string> */
    public function domainsForPath(string $path): array
    {
        $member = Project::memberForPath($path, $this->members);
        $domains = [];
        foreach ($this->domains as $domain => $members) {
            if (in_array($member, $members, true)) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    /**
     * @return array<string, array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string}|null>
     */
    public function resourcesForPath(string $resource, string $path): array
    {
        $owners = [];
        foreach ($this->domainsForPath($path) as $domain) {
            $owners[$domain] = $this->owners[$domain][$resource] ?? null;
        }

        return $owners;
    }

    /**
     * @return array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string}|null
     */
    public function resource(string $resource, ?string $domain = null): ?array
    {
        if ($domain !== null && ! isset($this->domains[$domain])) {
            throw new RuntimeException('Unknown workspace deployment domain: '.$domain);
        }
        $owners = [];
        foreach ($domain === null ? array_keys($this->domains) : [$domain] as $scope) {
            $owner = $this->owners[$scope][$resource] ?? null;
            if ($owner !== null) {
                $owners[$owner['feature_id']] = $owner;
            }
        }
        if (count($owners) > 1) {
            throw new RuntimeException('Resource '.$resource.' has different owners across deployment domains; specify a domain.');
        }
        $owner = reset($owners);

        return $owner === false ? null : $owner;
    }
}
