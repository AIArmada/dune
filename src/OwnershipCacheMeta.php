<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use ReflectionClass;
use RuntimeException;

final readonly class OwnershipCacheMeta implements ResultCacheMetaExtension
{
    /** @param list<string>|null $contextMembers */
    public function __construct(private string $projectRoot, private ?array $contextMembers = null) {}

    public function getKey(): string
    {
        return 'dune.ownership';
    }

    public function getHash(): string
    {
        $project = new Project($this->projectRoot);
        $catalogs = new CatalogSet($project);
        $state = [$catalogs->coordinates, $catalogs->domains, $catalogs->installedDependencies, $this->contextMembers];
        foreach ($catalogs->catalogs as $catalog) {
            $state[] = [$catalog->source, $catalog->features, $catalog->owners, $catalog->rootFeature, $catalog->exports];
        }

        foreach ([self::class, OwnershipRule::class, CatalogSet::class, Catalog::class, Project::class, WorkspaceContexts::class, ComposerInstallation::class, SqlSafety::class] as $implementation) {
            $file = new ReflectionClass($implementation)->getFileName();
            if ($file === false || ($hash = hash_file('sha256', $file)) === false) {
                throw new RuntimeException('Cannot hash Dune ownership implementation: '.$implementation);
            }
            $state[] = $hash;
        }

        return hash('sha256', serialize($state));
    }
}
