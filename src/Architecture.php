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
        'manifest' => 'Validate feature identity, unique ownership, writer and extension locations.',
        'feature-private' => 'Cross-feature dependencies must target the owning feature public Api or explicit export.',
        'package-host' => 'Packages cannot import host application classes.',
        'namespace-path' => 'Production declarations follow the PSR-4 source layout.',
        'no-suppression' => 'Reject inline static-analysis and test suppressions.',
        'architecture.schemaMutation' => 'Schema mutations belong in migrations.',
        'architecture.rawSql' => 'Raw SQL templates must be statically known; bind dynamic values.',
        'architecture.writeOwner' => 'PHPStan resolves durable write calls and verifies declared writers.',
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
        $exports = [];
        foreach ($catalogs->catalogs as $catalog) {
            $exports += $catalog->exports;
        }
        usort($sources, static fn (array $left, array $right): int => strlen($right['namespace']) <=> strlen($left['namespace']));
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
            array_push($errors, ...$this->inspect($file, $code, $ast, $target['catalog'], $sources, $exports, $catalogs->members));
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<Node>  $ast
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  array<string, true>  $exports
     * @param  list<string>  $members
     * @return list<string>
     */
    private function inspect(string $file, string $code, array $ast, ?Catalog $catalog, array $sources, array $exports, array $members): array
    {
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
            $targetNamespace = null;
            $exported = isset($exports[$target]);
            foreach ($sources as $other) {
                if (! str_starts_with($target, $other['namespace'].'\\')) {
                    continue;
                }
                $targetNamespace = $other['namespace'];
                if ($targetNamespace === $namespace) {
                    break;
                }
                $otherLocal = substr($target, strlen($targetNamespace) + 1);
                if ($source === null) {
                    if (preg_match('~^(?:routes|bootstrap|config)/~', $auxiliary) && preg_match('/^Features\\\\[^\\\\]+\\\\(.+)$/D', $otherLocal, $match) && ! str_starts_with($match[1], 'Api\\') && ! $exported) {
                        $report('feature-private', $line, 'Use the feature public Api or explicit export instead of '.$target);
                    }

                    break;
                }
                if (preg_match('/^Features\\\\[^\\\\]+\\\\(.+)$/D', $otherLocal, $match) === 1 && ! str_starts_with($match[1], 'Api\\') && ! $exported) {
                    $report('feature-private', $line, 'Cross-package feature access must use the public Api or explicit export: '.$target);
                }
                break;
            }
            if ($runtime && $namespace !== 'AIArmada\\Dune' && str_starts_with($target, 'AIArmada\\Dune\\')) {
                $report('development-only', $line, 'Consumer runtime code must not depend on Dune development tooling.');
            }
            if ($packageRuntime && str_starts_with($target, 'App\\')) {
                $report('package-host', $line, 'Package cannot import '.$target);
            }
            if ($namespace !== '' && $targetNamespace === $namespace) {
                $local = substr($target, strlen($namespace) + 1);
                if (preg_match('/^Features\\\\([^\\\\]+)\\\\(.+)$/D', $local, $match) === 1) {
                    if ($catalog !== null && ! in_array($match[1], $catalog->features, true)) {
                        $report('manifest', $line, 'Referenced feature has no valid manifest: '.$match[1]);
                    }
                    if ($feature !== $match[1] && ! str_starts_with($match[2], 'Api\\') && ! $exported) {
                        $report('feature-private', $line, 'Use the owning feature public Api or explicit export instead of '.$target);
                    }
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
