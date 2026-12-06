<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

final readonly class OwnershipCacheMeta implements ResultCacheMetaExtension
{
    public function __construct(private string $projectRoot) {}

    public function getKey(): string
    {
        return 'dune.ownership';
    }

    public function getHash(): string
    {
        $project = new Project($this->projectRoot);
        $catalogs = new CatalogSet($project);
        $state = [];
        foreach ($catalogs->catalogs as $catalog) {
            $state[] = [$catalog->source, $catalog->features, $catalog->owners, $catalog->writers];
        }

        return hash('sha256', serialize($state));
    }
}
