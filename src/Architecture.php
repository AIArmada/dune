<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

final readonly class Architecture
{
    public const array RULES = [
        'development-only' => 'Dune must remain a development dependency and must not be imported by consumer runtime source.',
        'feature-map' => 'Validate the four required user-facing verification map sections.',
        'manifest' => 'Validate feature identity, unique resource ownership and public exports.',
        'feature-private' => 'Cross-feature dependencies must target the owning feature public Api or explicit export.',
        'architecture.dependency.unknown' => 'A local class reference cannot be assigned to an unambiguous Composer dependency context.',
        'package-host' => 'Packages cannot import host application classes.',
        'namespace-path' => 'Production declarations follow the PSR-4 source layout.',
        'no-suppression' => 'Reject inline static-analysis and test suppressions.',
        'architecture.schemaMutation' => 'Schema mutations belong in migrations.',
        'architecture.writeOwner' => 'Confirmed durable write to a resource owned by a different feature or member.',
        'architecture.writeOwner.unknown' => 'Durable resource, operation or caller association requires independent verification.',
    ];

    private Parser $parser;

    public function __construct(private Project $project)
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** @return list<string> */
    public function check(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        $visited = [];
        $catalogs = new CatalogSet($this->project);
        $sources = array_map(static fn (Catalog $catalog): array => $catalog->source, $catalogs->catalogs);
        $targetsByNamespace = $catalogs->catalogs;
        usort($targetsByNamespace, static fn (Catalog $left, Catalog $right): int => strlen($right->source['namespace']) <=> strlen($left->source['namespace']));
        $targets = [];
        foreach ($catalogs->catalogs as $catalog) {
            foreach ($this->project->phpFiles($catalog->source['path']) as $file) {
                if (! isset($visited[$file])) {
                    $visited[$file] = true;
                    $targets[] = ['file' => $file, 'catalog' => $catalog];
                }
            }
        }
        foreach ($this->project->paths() as $path) {
            if (! is_dir($this->project->root.'/'.$path)) {
                continue;
            }
            foreach ($this->project->phpFiles($path) as $file) {
                if (! isset($visited[$file])) {
                    $visited[$file] = true;
                    $targets[] = ['file' => $file, 'catalog' => null];
                }
            }
        }

        $traverser = new NodeTraverser(new NameResolver);
        foreach ($targets as $target) {
            $file = $target['file'];
            $code = file_get_contents($this->project->root.'/'.$file);
            if ($code === false) {
                throw new RuntimeException('Cannot read '.$file);
            }
            $ast = $traverser->traverse($this->parser->parse($code) ?? []);
            array_push($errors, ...$this->inspect($file, $code, $ast, $target['catalog'], $sources, $targetsByNamespace, $catalogs));
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<Node>  $ast
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  list<Catalog>  $targetsByNamespace
     * @return list<string>
     */
    private function inspect(string $file, string $code, array $ast, ?Catalog $catalog, array $sources, array $targetsByNamespace, CatalogSet $catalogs): array
    {
        $members = $catalogs->members;
        $errors = [];
        $report = static function (string $rule, int $line, string $detail) use (&$errors, $file): void {
            $errors[] = $file.':'.$line.' ['.$rule.'] '.$detail;
        };
        $finder = new NodeFinder;
        $source = $catalog?->source;
        $relative = $source === null ? $file : substr($file, strlen($source['path']) + 1);
        $auxiliary = Project::memberRelativePath($file, $members);
        $member = Project::memberForPath($file, $members);
        $namespace = $source['namespace'] ?? '';
        $feature = $catalog?->feature($relative);
        $runtime = $source !== null || preg_match('~^(?:routes|bootstrap|config|database)/~', $auxiliary) === 1;
        $packageRuntime = $source !== null ? ! $source['application'] : $runtime && ! array_any($sources, static fn (array $candidate): bool => $candidate['application'] && Project::memberForPath($candidate['path'], $members) === $member);
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
            if ($class->name === null) {
                continue;
            }
            $declared = isset($class->namespacedName) ? $class->namespacedName->toString() : $class->name->toString();
            if ($source !== null && $declared !== $namespace.'\\'.str_replace('/', '\\', substr($relative, 0, -4))) {
                $report('namespace-path', $class->getStartLine(), 'Declaration must match its PSR-4 path: '.$declared);
            }
        }
        $dependencies = [];
        foreach ($finder->findInstanceOf($ast, Node\Name\FullyQualified::class) as $name) {
            $dependencies[] = [$name->toString(), $name->getStartLine()];
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Use_::class) as $import) {
            foreach ($import->uses as $use) {
                $dependencies[] = [$use->name->toString(), $use->getStartLine()];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $use) {
                $dependencies[] = [$group->prefix->toString().'\\'.$use->name->toString(), $use->getStartLine()];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Scalar\String_::class) as $literal) {
            if (preg_match('~^\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*$~D', $literal->value) === 1) {
                $dependencies[] = [ltrim($literal->value, '\\'), $literal->getStartLine()];
            }
        }
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_DOC_COMMENT && preg_match_all('~\\\\(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*~', $token[1], $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$target, $offset]) {
                    $dependencies[] = [ltrim($target, '\\'), $token[2] + substr_count(substr($token[1], 0, $offset), "\n")];
                }
            }
        }
        foreach ($dependencies as [$target, $line]) {
            if ($runtime && $namespace !== 'AIArmada\\Dune' && str_starts_with($target, 'AIArmada\\Dune\\')) {
                $report('development-only', $line, 'Consumer runtime code must not depend on Dune development tooling.');
            }
            $resolution = $catalogs->dependencyTargets($member, $target, $targetsByNamespace);
            if ($runtime && $resolution['ambiguous']) {
                $report('architecture.dependency.unknown', $line, 'Cannot establish the local dependency context for '.$target.'. Verify the declared dependency and actual Composer installation.');
            }
            if ($packageRuntime && $resolution['host_only']) {
                $report('package-host', $line, 'Package cannot import '.$target);
            }
            foreach ($resolution['targets'] as $targetCatalog) {
                if ($packageRuntime && $targetCatalog->source['application']) {
                    $report('package-host', $line, 'Package cannot import '.$target);
                }
                $targetRelative = str_replace('\\', '/', substr($target, strlen($targetCatalog->source['namespace']) + 1)).'.php';
                $targetFeature = $targetCatalog->feature($targetRelative);
                if ($targetFeature === null) {
                    continue;
                }
                if (! in_array($targetFeature, $targetCatalog->features, true)) {
                    if ($catalog === $targetCatalog) {
                        $report('manifest', $line, 'Referenced feature has no valid manifest: '.$targetFeature);
                    }

                    continue;
                }
                $sameFeature = $catalog === $targetCatalog && $feature === $targetFeature;
                $publicPrefix = $targetCatalog->featureNamespace($targetFeature).'\\Api\\';
                if ($sameFeature || str_starts_with($target, $publicPrefix) || isset($targetCatalog->exports[$target])) {
                    continue;
                }
                if ($source !== null) {
                    $report('feature-private', $line, ($catalog === $targetCatalog ? 'Use the owning feature public Api or explicit export instead of ' : 'Cross-package feature access must use the public Api or explicit export: ').$target);
                } elseif (preg_match('~^(?:routes|bootstrap|config)/~', $auxiliary)) {
                    $report('feature-private', $line, 'Use the feature public Api or explicit export instead of '.$target);
                }
            }
        }
        foreach (token_get_all($code) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $comment = $token[1];
            if (preg_match('/@phpstan-ignore|@psalm-suppress|phpcs:(?:disable|ignore)|@(?:skip|incomplete)\b/i', $comment)) {
                $report('no-suppression', $token[2], 'Fix the diagnostic instead of suppressing it.');
            }
        }
        if (preg_match('~(^|/)tests/~', $file)) {
            foreach ($finder->find($ast, static fn (Node $node): bool => $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\FuncCall) as $call) {
                if (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall || $call instanceof Node\Expr\StaticCall || $call instanceof Node\Expr\FuncCall) && ($call->name instanceof Node\Identifier || $call->name instanceof Node\Name) && self::suppressedTest($call)) {
                    $report('no-suppression', $call->getStartLine(), 'Tests must not be skipped, incomplete or selectively focused: '.$call->name->toString().'().');
                }
            }
        }

        return $errors;
    }

    private static function suppressedTest(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall|Node\Expr\FuncCall $call): bool
    {
        if (! $call->name instanceof Node\Identifier && ! $call->name instanceof Node\Name) {
            return false;
        }
        $name = strtolower($call->name->toString());
        if (in_array($name, ['marktestskipped', 'marktestincomplete'], true)) {
            return true;
        }
        if ($call instanceof Node\Expr\FuncCall) {
            return $name === 'todo';
        }
        if (! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\NullsafeMethodCall) {
            return false;
        }
        if (! in_array($name, ['skip', 'skipif', 'skipunless', 'todo', 'only', 'skiponphp', 'skiponwindows', 'skiponmac', 'skiponlinux', 'skiponci', 'skiplocally', 'onlyonwindows', 'onlyonmac', 'onlyonlinux'], true)) {
            return false;
        }
        $receiver = $call->var;
        while ($receiver instanceof Node\Expr\MethodCall || $receiver instanceof Node\Expr\NullsafeMethodCall) {
            $receiver = $receiver->var;
        }

        return $receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && in_array(strtolower($receiver->name->toString()), ['it', 'test', 'describe', 'pest'], true);
    }
}
