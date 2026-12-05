<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final readonly class CatalogSet
{
    /** @var list<Catalog> */
    public array $catalogs;

    /** @var array<string, array{path: string, feature: string}> */
    public array $owners;

    public function __construct(Project $project)
    {
        $catalogs = [];
        $owners = [];
        foreach ($project->sources() as $source) {
            $catalog = new Catalog($project, $source);
            foreach ($catalog->owners as $resource => $feature) {
                if (isset($owners[$resource])) {
                    throw new RuntimeException('Duplicate resource across project source roots: '.$resource.' ('.$owners[$resource]['path'].' and '.$source['path'].').');
                }
                $owners[$resource] = ['path' => $source['path'], 'feature' => $source['namespace'].'\\Features\\'.$feature];
            }
            $catalogs[] = $catalog;
        }
        $this->catalogs = $catalogs;
        $this->owners = $owners;
    }
}
