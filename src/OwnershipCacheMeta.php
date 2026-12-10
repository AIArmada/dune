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
                $fileState[$file] = ['sig', hash('sha256', self::functionSignatures($tokens))];
            }
        }
        ksort($fileState, SORT_STRING);
        $state[] = $fileState;
        $state[] = BuilderMacroInventory::names($project, $this->contextMembers);

        return hash('sha256', serialize($state));
    }

    /** @param array<PhpToken> $tokens */
    private static function hasInheritanceOrTrait(array $tokens): bool
    {
        return array_any($tokens, static fn (PhpToken $token): bool => $token->is([T_EXTENDS, T_TRAIT]));
    }

    /** @param array<PhpToken> $tokens */
    private static function functionSignatures(array $tokens): string
    {
        $signatures = '';
        $inSignature = false;
        $startedParens = false;
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }
            if (! $inSignature) {
                if ($token->is(T_FUNCTION)) {
                    $inSignature = true;
                    $startedParens = false;
                    $depth = 0;
                    $signatures .= 'function ';
                }

                continue;
            }
            $signatures .= $token->text.' ';
            if ($token->text === '(') {
                $startedParens = true;
                $depth++;
            } elseif ($token->text === ')') {
                $depth--;
                if ($startedParens && $depth <= 0) {
                    $inSignature = false;
                    $signatures .= "\n";
                }
            } elseif (! $startedParens && ($token->text === ';' || $token->text === '{')) {
                $inSignature = false;
                $signatures .= "\n";
            }
        }

        return $signatures;
    }
}
