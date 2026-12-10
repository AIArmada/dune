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

    /** @var array<string, array<string, array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string, writers: list<string>}>> */
    private array $owners;

    public function __construct(Project $project)
    {
        $sources = $project->sources();
        $this->members = $project->memberDirectories();
        $this->coordinates = $project->memberCoordinates($this->members);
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
            $writersByResource = [];
            foreach ($catalog->writers as $writer => $resources) {
                foreach ($resources as $resource) {
                    $writersByResource[$resource][] = $writer;
                }
            }
            foreach ($catalog->owners as $resource => $feature) {
                $writers = $writersByResource[$resource] ?? [];
                sort($writers, SORT_STRING);
                $record = [
                    'resource' => $resource,
                    'path' => $source['path'],
                    'feature' => $source['namespace'].'\\Features\\'.$feature,
                    'feature_id' => $source['path'].'/Features/'.$feature,
                    'member' => $member,
                    'package' => $this->coordinates[$member]['package'],
                    'manifest' => $source['path'].'/Features/'.$feature.'/feature.json',
                    'writers' => $writers,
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
     * @return array<string, array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string, writers: list<string>}|null>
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
     * @return array{resource: string, path: string, feature: string, feature_id: string, member: string, package: ?string, manifest: string, writers: list<string>}|null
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

        return $owner === false ? null : $owner;
    }
}
