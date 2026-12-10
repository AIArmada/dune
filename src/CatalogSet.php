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

    /** @var array<string, array<string, array{path: string, feature: string}>> */
    private array $owners;

    public function __construct(Project $project)
    {
        $sources = $project->sources();
        $this->members = $project->memberDirectories();
        $this->domains = $project->workspaceDomains($sources);
        $catalogs = [];
        $owners = [];
        foreach (array_keys($this->domains) as $domain) {
            $owners[$domain] = [];
        }
        foreach ($sources as $source) {
            $catalog = new Catalog($project, $source);
            foreach ($this->domainsForPath($source['path']) as $domain) {
                foreach ($catalog->owners as $resource => $feature) {
                    if (isset($owners[$domain][$resource])) {
                        throw new RuntimeException('Duplicate resource across project source roots in deployment domain '.$domain.': '.$resource.' ('.$owners[$domain][$resource]['path'].' and '.$source['path'].').');
                    }
                    $owners[$domain][$resource] = ['path' => $source['path'], 'feature' => $source['namespace'].'\\Features\\'.$feature];
                }
            }
            $catalogs[] = $catalog;
        }
        $this->catalogs = $catalogs;
        $this->owners = $owners;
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
     * @return array<string, array{resource: string, path: string, feature: string, manifest: string, writers: list<string>}|null>
     */
    public function resourcesForPath(string $resource, string $path): array
    {
        $owners = [];
        foreach ($this->domainsForPath($path) as $domain) {
            $owners[$domain] = $this->resource($resource, $domain);
        }

        return $owners;
    }

    /**
     * @return array{resource: string, path: string, feature: string, manifest: string, writers: list<string>}|null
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
                $owners[$owner['path']] = $owner;
            }
        }
        if (count($owners) > 1) {
            throw new RuntimeException('Resource '.$resource.' has different owners across deployment domains; specify a domain.');
        }
        $owner = reset($owners);
        if ($owner === false) {
            return null;
        }
        foreach ($this->catalogs as $catalog) {
            if ($catalog->source['path'] !== $owner['path']) {
                continue;
            }
            $writers = [];
            foreach ($catalog->writers as $writer => $owned) {
                if (in_array($resource, $owned, true)) {
                    $writers[] = $writer;
                }
            }
            sort($writers, SORT_STRING);

            return [
                'resource' => $resource,
                ...$owner,
                'manifest' => $owner['path'].'/Features/'.$catalog->owners[$resource].'/feature.json',
                'writers' => $writers,
            ];
        }

        throw new RuntimeException('Missing catalog for declared resource: '.$resource);
    }
}
