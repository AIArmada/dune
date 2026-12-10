<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use PhpToken;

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
        $fileState = [];
        foreach ($project->sources() as $source) {
            foreach ($project->phpFiles($source['path']) as $file) {
                $contents = file_get_contents($project->root.'/'.$file);
                if ($contents === false) {
                    continue;
                }
                $tokens = PhpToken::tokenize($contents);
                if (self::hasInheritanceOrTrait($tokens)) {
                    $fileState[$file] = ['body', hash('sha256', $contents)];

                    continue;
                }
            }
        }
        ksort($fileState, SORT_STRING);
        $state[] = $fileState;

        return hash('sha256', serialize($state));
    }

    /** @param array<PhpToken> $tokens */
    private static function hasInheritanceOrTrait(array $tokens): bool
    {
        return array_any($tokens, static fn (PhpToken $token): bool => $token->is([T_EXTENDS, T_TRAIT]));
    }

}
