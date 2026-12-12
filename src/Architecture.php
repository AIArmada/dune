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
        $optionalDeclarations = [];
        foreach ($targets as $target) {
            $file = $target['file'];
            $code = file_get_contents($this->project->root.'/'.$file);
            if ($code === false) {
                throw new RuntimeException('Cannot read '.$file);
            }
            $ast = $traverser->traverse($this->parser->parse($code) ?? []);
            array_push($errors, ...$this->inspect($file, $code, $ast, $target['catalog'], $sources, $targetsByNamespace, $catalogs, $optionalDeclarations));
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<Node>  $ast
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  list<Catalog>  $targetsByNamespace
     * @param  array<string, string>  $optionalDeclarations
     * @return list<string>
     */
    private function inspect(string $file, string $code, array $ast, ?Catalog $catalog, array $sources, array $targetsByNamespace, CatalogSet $catalogs, array &$optionalDeclarations): array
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
        $proven = $this->guardedClassNames($ast, $finder);
        $dynamicConsumers = $this->hasDynamicClassConsumer($ast, $finder);
        foreach ($finder->findInstanceOf($ast, Node\Expr\Instanceof_::class) as $expression) {
            if ($expression->class instanceof Node\Name\FullyQualified) {
                $proven[spl_object_id($expression->class)] = 'instanceof';
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Catch_::class) as $catch) {
            foreach ($catch->types as $type) {
                if ($type instanceof Node\Name\FullyQualified) {
                    $proven[spl_object_id($type)] = 'catch';
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\FuncCall::class) as $call) {
            $guard = $this->literalExistenceOperand($call);
            if ($guard !== null) {
                $proven[spl_object_id($guard[0])] = $guard[1];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\Ternary::class) as $ternary) {
            if (! $ternary->cond instanceof Node\Expr\FuncCall || $ternary->if === null) {
                continue;
            }
            $guard = $this->literalExistenceOperand($ternary->cond);
            $positive = $this->literalClassNameNode($ternary->if);
            if (! $dynamicConsumers && $guard !== null && $positive !== null && $this->literalClassName($guard[0]) === $this->literalClassName($positive)) {
                $proven[spl_object_id($positive)] = $guard[1];
            }
        }
        foreach ([...$finder->findInstanceOf($ast, Node\Expr\BinaryOp\Identical::class), ...$finder->findInstanceOf($ast, Node\Expr\BinaryOp\NotIdentical::class)] as $comparison) {
            foreach ([$comparison->left, $comparison->right] as $operand) {
                $literal = $this->literalClassNameNode($operand);
                if (! $dynamicConsumers && $literal !== null) {
                    $proven[spl_object_id($literal)] = 'literal-comparison';
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\MatchArm::class) as $arm) {
            foreach ($arm->conds ?? [] as $condition) {
                $literal = $this->literalClassNameNode($condition);
                if (! $dynamicConsumers && $literal !== null) {
                    $proven[spl_object_id($literal)] = 'literal-comparison';
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\ArrayDimFetch::class) as $access) {
            if (! $access->var instanceof Node\Expr\Array_) {
                continue;
            }
            foreach ($access->var->items as $item) {
                if ($item->key === null || $item->unpack) {
                    continue;
                }
                $literal = $this->literalClassNameNode($item->key);
                if (! $dynamicConsumers && $literal !== null) {
                    $proven[spl_object_id($literal)] = 'literal-comparison';
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if ($class->name === null || ! $class->isFinal() || $class->extends !== null || $class->implements !== [] || $class->attrGroups !== [] || array_any($class->stmts, static fn (Node\Stmt $statement): bool => $statement instanceof Node\Stmt\TraitUse)) {
                continue;
            }
            foreach ($class->getMethods() as $method) {
                if (! $method->isPrivate() || str_starts_with($method->name->toLowerString(), '__') || $method->attrGroups !== []) {
                    continue;
                }
                $types = [$method->returnType];
                foreach ($method->params as $parameter) {
                    if ($parameter->attrGroups === []) {
                        $types[] = $parameter->type;
                    }
                }
                foreach ($types as $type) {
                    $name = $type instanceof Node\NullableType ? $type->type : $type;
                    if ($name instanceof Node\Name\FullyQualified) {
                        $proven[spl_object_id($name)] = 'private-signature';
                    }
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Use_::class) as $import) {
            foreach ($import->uses as $use) {
                $classImport = ($use->type === Node\Stmt\Use_::TYPE_UNKNOWN ? $import->type : $use->type) === Node\Stmt\Use_::TYPE_NORMAL;
                $dependencies[] = [$use->name->toString(), $use->getStartLine(), $classImport ? 'import' : null];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $use) {
                $classImport = ($use->type === Node\Stmt\Use_::TYPE_UNKNOWN ? $group->type : $use->type) === Node\Stmt\Use_::TYPE_NORMAL;
                $dependencies[] = [$group->prefix->toString().'\\'.$use->name->toString(), $use->getStartLine(), $classImport ? 'import' : null];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Name\FullyQualified::class) as $name) {
            $dependencies[] = [$name->toString(), $name->getStartLine(), $proven[spl_object_id($name)] ?? null];
        }
        foreach ($finder->findInstanceOf($ast, Node\Scalar\String_::class) as $literal) {
            if (preg_match('~^\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*$~D', $literal->value) === 1) {
                $dependencies[] = [ltrim($literal->value, '\\'), $literal->getStartLine(), $proven[spl_object_id($literal)] ?? null];
            }
        }
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_DOC_COMMENT && preg_match_all('~\\\\(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*~', $token[1], $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$target, $offset]) {
                    $dependencies[] = [ltrim($target, '\\'), $token[2] + substr_count(substr($token[1], 0, $offset), "\n"), null];
                }
            }
        }
        $optional = null;
        foreach ($dependencies as [$target, $line, $proof]) {
            if ($runtime && $namespace !== 'AIArmada\\Dune' && str_starts_with(strtolower($target), 'aiarmada\\dune\\')) {
                $report('development-only', $line, 'Consumer runtime code must not depend on Dune development tooling.');
            }
            $resolution = $catalogs->dependencyTargets($member, $target, $targetsByNamespace);
            if ($runtime && $resolution['ambiguous'] && $proof !== null) {
                if ($optional === null) {
                    $manifest = $this->project->manifest($catalogs->coordinates[$member]['manifest']);
                    $suggestions = $manifest['suggest'] ?? [];
                    $requirements = $manifest['require'] ?? [];
                    $optional = is_array($suggestions) && is_array($requirements) ? array_diff_key($suggestions, $requirements) : [];
                }
                $candidate = $this->optionalTarget($target, $member, $optional, $targetsByNamespace, $catalogs, $optionalDeclarations, $proof);
                if ($candidate !== null && array_all($resolution['targets'], static fn (Catalog $existing): bool => $existing === $candidate)) {
                    $resolution = ['targets' => [$candidate], 'ambiguous' => false, 'host_only' => false];
                }
            }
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
                if ($targetFeature === null || ! in_array($targetFeature, $targetCatalog->features, true)) {
                    if (preg_match('~^features/([^/]+)/~i', $targetRelative, $featureMatch) === 1) {
                        foreach ($targetCatalog->features as $knownFeature) {
                            if (strcasecmp($knownFeature, $featureMatch[1]) === 0) {
                                $targetFeature = $knownFeature;
                                break;
                            }
                        }
                    }
                }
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

    /**
     * @param  array<mixed>  $optional
     * @param  list<Catalog>  $ordered
     * @param  array<string, string>  $declarations
     */
    private function optionalTarget(string $class, string $member, array $optional, array $ordered, CatalogSet $catalogs, array &$declarations, string $proof): ?Catalog
    {
        $matches = array_values(array_filter($ordered, static fn (Catalog $catalog): bool => str_starts_with(strtolower($class), strtolower($catalog->source['namespace']).'\\')));
        if (count($matches) !== 1) {
            return null;
        }

        $candidate = $matches[0];
        $targetMember = Project::memberForPath($candidate->source['path'], $catalogs->members);
        $package = $catalogs->coordinates[$targetMember]['package'];
        if ($targetMember === $member || $candidate->source['application'] || $package === null || ! is_string($optional[$package] ?? null) || trim($optional[$package]) === '') {
            return null;
        }
        if (count(array_filter($catalogs->coordinates, static fn (array $coordinate): bool => $coordinate['package'] === $package)) !== 1) {
            return null;
        }

        $prefix = $candidate->source['namespace'].'\\';
        if (! str_starts_with($class, $prefix)) {
            return null;
        }

        $path = $candidate->source['path'].'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

        $key = $path.':'.$class;
        $declarations[$key] ??= $this->declarationKind($path, $class);
        $kind = $declarations[$key];
        $matchesProof = match ($proof) {
            'import', 'literal-comparison' => $kind !== '',
            'instanceof', 'private-signature' => in_array($kind, ['class', 'interface', 'enum'], true),
            'catch' => $kind === 'class',
            'class_exists' => in_array($kind, ['class', 'enum'], true),
            'interface_exists' => $kind === 'interface',
            'trait_exists' => $kind === 'trait',
            'enum_exists' => $kind === 'enum',
            default => false,
        };

        return $matchesProof ? $candidate : null;
    }

    private function declarationKind(string $path, string $class): string
    {
        $absolute = $this->project->root.'/'.$path;
        if (! is_file($absolute)) {
            return '';
        }

        $code = file_get_contents($absolute);
        if ($code === false) {
            return '';
        }

        $ast = new NodeTraverser(new NameResolver)->traverse($this->parser->parse($code) ?? []);
        $declarations = new NodeFinder()->findInstanceOf($ast, Node\Stmt\ClassLike::class);

        $matches = array_values(array_filter($declarations, static fn (Node\Stmt\ClassLike $declaration): bool => $declaration->name !== null && isset($declaration->namespacedName) && $declaration->namespacedName->toString() === $class));
        if (count($matches) !== 1) {
            return '';
        }

        return match (true) {
            $matches[0] instanceof Node\Stmt\Class_ => 'class',
            $matches[0] instanceof Node\Stmt\Interface_ => 'interface',
            $matches[0] instanceof Node\Stmt\Trait_ => 'trait',
            $matches[0] instanceof Node\Stmt\Enum_ => 'enum',
            default => '',
        };
    }

    /**
     * @param  array<Node>  $ast
     * @return array<int, string>
     */
    private function guardedClassNames(array $ast, NodeFinder $finder): array
    {
        if ($finder->findFirst($ast, static fn (Node $node): bool => $node instanceof Node\Stmt\Goto_ || $node instanceof Node\Stmt\Label) !== null) {
            return [];
        }

        $proven = [];
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
            $statements = $method->stmts ?? [];
            foreach ($statements as $index => $statement) {
                if (! $statement instanceof Node\Stmt\If_ || $statement->else !== null || $statement->elseifs !== [] || count($statement->stmts) !== 1 || ! $statement->stmts[0] instanceof Node\Stmt\Return_ || $statement->stmts[0]->expr !== null || ! $statement->cond instanceof Node\Expr\BooleanNot) {
                    continue;
                }

                $guard = $statement->cond->expr;
                if (! $guard instanceof Node\Expr\FuncCall || $guard->isFirstClassCallable() || count($guard->getArgs()) !== 1) {
                    continue;
                }

                $kind = $this->nativeExistenceCheck($guard);
                if ($kind === null) {
                    continue;
                }

                $name = $this->classLiteral($guard->getArgs()[0]);
                if ($name === null) {
                    continue;
                }

                $proven[spl_object_id($name)] = $kind;
                $next = $statements[$index + 1] ?? null;
                if (! $next instanceof Node\Stmt\Expression) {
                    continue;
                }

                $expression = $next->expr instanceof Node\Expr\Assign ? $next->expr->expr : $next->expr;
                if ((! $expression instanceof Node\Expr\MethodCall && ! $expression instanceof Node\Expr\StaticCall && ! $expression instanceof Node\Expr\FuncCall) || $expression->isFirstClassCallable()) {
                    continue;
                }

                foreach ($expression->getArgs() as $argument) {
                    $reference = $this->classLiteral($argument);
                    if ($reference !== null && $reference->toString() === $name->toString()) {
                        $proven[spl_object_id($reference)] = $kind;
                    }
                }
            }
        }

        return $proven;
    }

    /** @param array<Node> $ast */
    private function hasDynamicClassConsumer(array $ast, NodeFinder $finder): bool
    {
        $computed = fn (Node\Arg $arg): bool => $arg->unpack || ($this->literalClassNameNode($arg->value) === null && ! ($arg->value instanceof Node\Expr\ConstFetch && $arg->value->name->toLowerString() === 'null'));

        return $finder->findFirst($ast, static function (Node $node) use ($computed): bool {
            if ($node instanceof Node\Expr\New_) {
                if (! $node->class instanceof Node\Name) {
                    return ! $node->class instanceof Node\Stmt\Class_;
                }

                return in_array($node->class->toLowerString(), ['reflectionclass', 'reflectionmethod', 'reflectionproperty', 'reflectionclassconstant', 'reflectionenum'], true) && array_any($node->getArgs(), $computed);
            }
            if ($node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\StaticPropertyFetch || $node instanceof Node\Expr\ClassConstFetch) {
                if (! $node->class instanceof Node\Name) {
                    return true;
                }
            }
            if ($node instanceof Node\Expr\FuncCall) {
                if (! $node->name instanceof Node\Name) {
                    return true;
                }

                return in_array(strtolower($node->name->getLast()), ['app', 'resolve', 'class_alias', 'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'], true) && ! $node->isFirstClassCallable() && array_any($node->getArgs(), $computed);
            }
            if (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), ['make', 'makewith', 'resolve', 'build', 'fromcallable'], true) && ! $node->isFirstClassCallable()) {
                return array_any($node->getArgs(), $computed);
            }

            return false;
        }) !== null;
    }

    /** @return array{Node\Name\FullyQualified|Node\Scalar\String_, string}|null */
    private function literalExistenceOperand(Node\Expr\FuncCall $call): ?array
    {
        if ($call->isFirstClassCallable() || count($call->getArgs()) !== 1) {
            return null;
        }
        $kind = $this->nativeExistenceCheck($call);
        $argument = $call->getArgs()[0];
        if ($kind === null || $argument->unpack || $argument->byRef || $argument->name !== null) {
            return null;
        }
        $literal = $this->literalClassNameNode($argument->value);

        return $literal === null ? null : [$literal, $kind];
    }

    private function literalClassNameNode(Node\Expr $expression): Node\Name\FullyQualified|Node\Scalar\String_|null
    {
        if ($expression instanceof Node\Scalar\String_) {
            return $expression;
        }

        return $expression instanceof Node\Expr\ClassConstFetch && $expression->class instanceof Node\Name\FullyQualified && $expression->name instanceof Node\Identifier && strtolower($expression->name->toString()) === 'class' ? $expression->class : null;
    }

    private function literalClassName(Node\Name\FullyQualified|Node\Scalar\String_ $node): string
    {
        return $node instanceof Node\Name\FullyQualified ? $node->toString() : ltrim($node->value, '\\');
    }

    private function nativeExistenceCheck(Node\Expr\FuncCall $call): ?string
    {
        if (! $call->name instanceof Node\Name) {
            return null;
        }

        $resolved = $call->name instanceof Node\Name\FullyQualified ? $call->name : $call->name->getAttribute('namespacedName');
        if (! $resolved instanceof Node\Name) {
            return null;
        }

        $kind = strtolower($resolved->toString());

        return in_array($kind, ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'], true) ? $kind : null;
    }

    private function classLiteral(Node\Arg $argument): ?Node\Name\FullyQualified
    {
        $value = $argument->value;

        return ! $argument->unpack && ! $argument->byRef && $argument->name === null && $value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name\FullyQualified && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class' ? $value->class : null;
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
