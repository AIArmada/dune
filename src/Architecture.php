<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use ArrayObject;
use Carbon\Carbon;
use DateTime;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Override;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SplObjectStorage;
use stdClass;
use WeakMap;

final readonly class Architecture
{
    public const array RULES = [
        'development-only' => 'Dune must remain a development dependency and must not be imported by consumer runtime source.',
        'strict-types' => 'Require strict scalar types in production PHP files.',
        'feature-map' => 'Validate the four required user-facing verification map sections.',
        'route-group' => 'Feature HTTP routes must declare explicit middleware, prefix and name groups.',
        'manifest' => 'Validate feature identity, unique ownership, writer and extension locations.',
        'feature-private' => 'Cross-feature dependencies must target the owning feature Api.',
        'layer-direction' => 'Platform, Host, Drivers and shared contracts must not depend on features.',
        'package-host' => 'Packages cannot import App or mutate Laravel host globals.',
        'api-shape' => 'Public feature APIs and shared contracts must be immutable.',
        'api-leak' => 'Public boundaries cannot reference Laravel runtime or private feature types.',
        'action-shape' => 'Concrete feature actions must be final readonly.',
        'model-table' => 'Concrete feature models need a literal owned logical table; modular package models may use a finite fail-closed match over declared tables.',
        'namespace-path' => 'Production declarations follow the PSR-4 source layout.',
        'banned-footgun' => 'Reject sleep, env outside config, global unguard, and service location in actions.',
        'no-suppression' => 'Reject inline static-analysis and test suppressions.',
        'comment-hygiene' => 'Reject narrative comments except explicit legal, contract and external-constraint forms.',
        'architecture.transactionOwner' => 'Transactions belong in Actions or a declared, same-model native lifecycle boundary.',
        'architecture.schemaMutation' => 'Schema mutations belong in migrations.',
        'architecture.rawSql' => 'Raw SQL templates must be statically known; bind dynamic values.',
        'architecture.writeOwner' => 'PHPStan resolves durable write calls and verifies declared writers.',
    ];

    private const array ELOQUENT_BASES = [
        Model::class,
        User::class,
        Pivot::class,
        MorphPivot::class,
    ];

    private const array NON_MODEL_BASES = [
        Builder::class,
        \Illuminate\Database\Query\Builder::class,
        \Illuminate\Database\Eloquent\Collection::class,
        Collection::class,
        CastsAttributes::class,
        CastsInboundAttributes::class,
        Factory::class,
    ];

    private const array GLOBAL_CLASS_ALIASES = [
        'http' => Http::class,
        'process' => Process::class,
        'file' => File::class,
        'date' => Date::class,
        'eloquent' => Model::class,
        'app' => App::class,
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
        $targets = [];
        $application = $this->project->applicationDirectory();
        $catalogs = new CatalogSet($this->project);
        $sources = array_map(static fn (Catalog $catalog): array => $catalog->source, $catalogs->catalogs);
        usort($sources, static fn (array $left, array $right): int => strlen($right['namespace']) <=> strlen($left['namespace']));
        foreach ($catalogs->catalogs as $catalog) {
            foreach ($this->project->phpFiles($catalog->source['path']) as $file) {
                if (isset($visited[$file])) {
                    continue;
                }
                $visited[$file] = true;
                $targets[] = ['file' => $file, 'catalog' => $catalog];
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

        $classes = [];
        /** @var array<string, list<string>> $classTraitUses */
        $classTraitUses = [];
        /** @var list<array{0: string, 1: list<string>}> $anonymousModelTraits */
        $anonymousModelTraits = [];
        /** @var array<string, list<string>> $traitUses */
        $traitUses = [];
        /** @var array<string, true> $traitHasUsers */
        $traitHasUsers = [];
        /** @var array<string, true> $modelTraits */
        $modelTraits = [];
        /** @var array<string, array<string, true>> $alwaysLoadedByPrefix */
        $alwaysLoadedByPrefix = [];
        $manifestAutoloads = $this->project->autoloadFilesByManifest();
        $manifestPrefixes = array_keys($manifestAutoloads);
        /** @var array<string, list<string>> $autoloadPrefixesByFile */
        $autoloadPrefixesByFile = [];
        foreach ($manifestAutoloads as $prefix => $autoloadFiles) {
            foreach ($autoloadFiles as $autoloadFile) {
                $autoloadPrefixesByFile[$autoloadFile][] = $prefix;
            }
        }
        $nameTraverser = new NodeTraverser(new NameResolver);
        $finder = new NodeFinder;
        foreach ($targets as $target) {
            $file = $target['file'];
            $code = file_get_contents($this->project->root.'/'.$file);
            if ($code === false) {
                throw new RuntimeException('Cannot read '.$file);
            }
            $ast = $this->parser->parse($code) ?? [];
            $ast = $nameTraverser->traverse($ast);
            $source = $target['catalog']?->source;
            $relative = $source === null ? $file : substr($file, strlen($source['path']) + 1);
            foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $classLike) {
                $usedTraits = self::directUsedTraits($classLike);
                if ($classLike instanceof Node\Stmt\Class_) {
                    if ($classLike->name !== null) {
                        $declared = isset($classLike->namespacedName) ? $classLike->namespacedName->toString() : $classLike->name->toString();
                        $classes[$declared] = ['parent' => $classLike->extends?->toString(), 'relative' => $relative];
                        if ($usedTraits !== []) {
                            $classTraitUses[$declared] = $usedTraits;
                        }
                    } elseif ($classLike->extends !== null && $usedTraits !== []) {
                        $anonymousModelTraits[] = [$classLike->extends->toString(), $usedTraits];
                    }
                    foreach ($usedTraits as $traitName) {
                        $traitHasUsers[$traitName] = true;
                    }
                } elseif ($classLike instanceof Node\Stmt\Trait_ && $classLike->name !== null) {
                    $declaredTrait = isset($classLike->namespacedName) ? $classLike->namespacedName->toString() : $classLike->name->toString();
                    foreach ($usedTraits as $traitName) {
                        $traitUses[$declaredTrait][] = $traitName;
                    }
                } elseif ($classLike instanceof Node\Stmt\Enum_) {
                    foreach ($usedTraits as $traitName) {
                        $traitHasUsers[$traitName] = true;
                    }
                }
            }
            if (isset($autoloadPrefixesByFile[$file])) {
                $topLevelFunctions = self::topLevelFunctions($ast);
                foreach ($autoloadPrefixesByFile[$file] as $prefix) {
                    foreach ($topLevelFunctions as $functionName) {
                        $alwaysLoadedByPrefix[$prefix][$functionName] = true;
                    }
                }
            }
            unset($ast, $code);
        }
        foreach ($classTraitUses as $className => $usedTraits) {
            if (self::isEloquentModel($className, $classes)) {
                foreach ($usedTraits as $traitName) {
                    $modelTraits[$traitName] = true;
                }
            }
        }
        foreach ($anonymousModelTraits as [$parent, $usedTraits]) {
            if (self::isEloquentModel($parent, $classes)) {
                foreach ($usedTraits as $traitName) {
                    $modelTraits[$traitName] = true;
                }
            }
        }
        do {
            $changed = false;
            foreach (array_keys($modelTraits) as $modelTrait) {
                foreach ($traitUses[$modelTrait] ?? [] as $nestedTrait) {
                    if (! isset($modelTraits[$nestedTrait])) {
                        $modelTraits[$nestedTrait] = true;
                        $changed = true;
                    }
                }
            }
        } while ($changed);
        do {
            $changed = false;
            foreach (array_keys($traitHasUsers) as $usedTrait) {
                foreach ($traitUses[$usedTrait] ?? [] as $nestedTrait) {
                    if (! isset($traitHasUsers[$nestedTrait])) {
                        $traitHasUsers[$nestedTrait] = true;
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        $parentTraverser = new NodeTraverser(new NameResolver, new ParentConnectingVisitor);
        $detachParentTraverser = new NodeTraverser(new class extends NodeVisitorAbstract
        {
            #[Override]
            public function enterNode(Node $node): null
            {
                $node->setAttribute('parent', null);

                return null;
            }
        });

        foreach ($targets as $target) {
            $file = $target['file'];
            $code = file_get_contents($this->project->root.'/'.$file);
            if ($code === false) {
                throw new RuntimeException('Cannot read '.$file);
            }
            $ast = $this->parser->parse($code) ?? [];
            $ast = $parentTraverser->traverse($ast);
            $localFunctions = [];
            foreach (self::topLevelFunctions($ast) as $functionName) {
                $localFunctions[$functionName] = true;
            }
            $manifestPrefix = self::manifestPrefixForFile($file, $manifestPrefixes);
            foreach ($alwaysLoadedByPrefix[$manifestPrefix] ?? [] as $functionName => $present) {
                $localFunctions[$functionName] = $present;
            }
            array_push($errors, ...$this->inspect($file, $code, $ast, $target['catalog'], $sources, $application, $classes, $localFunctions, $modelTraits, $traitHasUsers));
            $detachParentTraverser->traverse($ast);
            unset($ast, $code);
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<Node>  $ast
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @param  array<string, array{parent: ?string, relative: string}>  $classes
     * @param  array<string, true>  $functions
     * @param  array<string, true>  $modelTraits
     * @param  array<string, true>  $traitHasUsers
     * @return list<string>
     */
    private function inspect(string $file, string $code, array $ast, ?Catalog $catalog, array $sources, ?string $application, array $classes, array $functions, array $modelTraits, array $traitHasUsers): array
    {
        $errors = [];
        $report = static function (string $rule, int $line, string $detail) use (&$errors, $file): void {
            $errors[] = $file.':'.$line.' ['.$rule.'] '.$detail;
        };
        $finder = new NodeFinder;
        $source = $catalog?->source;
        $relative = $source === null ? $file : substr($file, strlen($source['path']) + 1);
        $auxiliary = $application !== null && $application !== '' && str_starts_with($file, $application.'/') ? substr($file, strlen($application) + 1) : $file;
        $namespace = $source['namespace'] ?? '';
        $feature = $catalog?->feature($relative);
        $public = preg_match('~^(Features/[^/]+/Api|Shared/Contracts|Contracts|Data)/~', $relative) === 1;
        $action = preg_match('~^(Features/[^/]+/)?Actions/~', $relative) === 1;
        $configuration = ($source === null && preg_match('~^(?:packages/[^/]+/)?config/~', $auxiliary) === 1) || ($feature !== null && in_array($feature, $catalog->features, true) && preg_match('~^Features/[^/]+/Config/~', $relative) === 1);
        $runtime = $source !== null || preg_match('~^(?:packages/[^/]+/)?(?:routes|bootstrap|config|database)/~', $auxiliary) === 1;
        $packageRuntime = $source !== null ? ! $source['application'] : $runtime && (str_starts_with($file, 'packages/') || ($auxiliary === $file && $application !== '' && ! array_any($sources, static fn (array $candidate): bool => $candidate['application'] && $candidate['path'] === 'app')));
        $externalBoundary = $source !== null && ($source['application'] ? str_starts_with($relative, 'Host/') : preg_match('~^(Host|Drivers)/~', $relative) === 1);
        $canonicalProvider = preg_match('~^(?:Providers/)?[A-Za-z_][A-Za-z0-9_]*ServiceProvider\.php$~D', $relative) === 1;
        if ($feature !== null) {
            $insideRoutes = preg_match('~^Features/[^/]+/Routes/.+\.php$~D', $relative) === 1;
            foreach (RouteGroupCheck::violations($ast, $insideRoutes) as $line) {
                $report('route-group', $line, $insideRoutes ? 'Place the HTTP route inside closure-based Route middleware, prefix and name groups in the same file.' : 'Register feature HTTP routes in the owning feature Routes directory.');
            }
        }
        $inModelScope = $feature !== null || ($source !== null && ! $source['application']);
        if ($runtime) {
            $strict = $finder->findFirst($ast, static fn (Node $node): bool => $node instanceof Node\Stmt\Declare_ && array_any($node->declares, static fn (Node\DeclareItem $item): bool => $item->key->toString() === 'strict_types' && $item->value instanceof Node\Scalar\Int_ && $item->value->value === 1));
            if ($strict === null) {
                $report('strict-types', 1, 'Add declare(strict_types=1) to the production file.');
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
            if ($class->name === null) {
                continue;
            }
            $declared = isset($class->namespacedName) ? $class->namespacedName->toString() : $class->name->toString();
            if ($source !== null && $declared !== $namespace.'\\'.str_replace('/', '\\', substr($relative, 0, -4))) {
                $report('namespace-path', $class->getStartLine(), 'Declaration must match its PSR-4 path: '.$declared);
            }
            if ($class instanceof Node\Stmt\Class_) {
                if ($feature !== null && $source !== null) {
                    $module = $source['application'] ? 'FeatureServiceProvider' : 'FeatureModule';
                    if ($relative === 'Features/'.$feature.'/'.$module.'.php') {
                        $base = $namespace.'\\Platform\\FeatureModule';
                        $interfaces = array_map(static fn (Node\Name $name): string => $name->toString(), $class->implements);
                        if ($source['application'] ? $class->extends?->toString() !== $base : ! in_array($base, $interfaces, true)) {
                            $report('manifest', $class->getStartLine(), 'Feature module must '.($source['application'] ? 'extend ' : 'implement ').$base);
                        }
                        $boot = $class->getMethod('boot');
                        if ($source['application'] && $boot !== null) {
                            $first = $boot->stmts[0] ?? null;
                            $call = $first instanceof Node\Stmt\Expression ? $first->expr : null;
                            if (! $call instanceof Node\Expr\StaticCall || ! $call->class instanceof Node\Name || strtolower($call->class->toString()) !== 'parent' || ! $call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'boot') {
                                $report('manifest', $boot->getStartLine(), 'Overridden feature boot must begin with parent::boot().');
                            }
                        }
                    }
                }
                if ($public && (! $class->isFinal() || ! $class->isReadonly())) {
                    $report('api-shape', $class->getStartLine(), 'Use a final readonly boundary DTO, interface or enum.');
                }
                if ($action && ! $class->isAbstract() && (! $class->isFinal() || ! $class->isReadonly())) {
                    $report('action-shape', $class->getStartLine(), 'Use a concrete final readonly action.');
                }
                $isEloquentModel = self::isEloquentModel($declared, $classes);
                if ($source !== null && $source['application'] && $isEloquentModel) {
                    foreach ($class->getProperties() as $property) {
                        foreach ($property->props as $prop) {
                            if ($prop->name->toString() === 'guarded' && $prop->default instanceof Node\Expr\Array_ && $prop->default->items === []) {
                                $report('banned-footgun', $prop->getStartLine(), 'Do not disable application model mass-assignment protection with an empty guarded array.');
                            }
                        }
                    }
                }
                if ($inModelScope && $isEloquentModel && ! $class->isAbstract()) {
                    $table = null;
                    foreach ($class->getProperties() as $property) {
                        foreach ($property->props as $prop) {
                            if ($prop->name->toString() === 'table' && $property->isProtected() && $prop->default instanceof Node\Scalar\String_) {
                                $table = $prop->default->value;
                            }
                        }
                    }
                    if ($source !== null && ! $source['application']) {
                        $getter = $class->getMethod('getTable');
                        if ($feature !== null && $getter !== null) {
                            $resources = ConfiguredTable::resources($getter);
                            if ($resources === [] || $class->getMethod('setTable') !== null || array_any($resources, static fn (string $resource): bool => ($catalog->owners[$resource] ?? null) !== $feature)) {
                                $report('model-table', $class->getStartLine(), 'Configurable feature models must return only declared owned table names from a fail-closed config match.');
                            }
                        } elseif ($table === null && $getter === null) {
                            $report('model-table', $class->getStartLine(), 'Package models must declare a literal protected table or override getTable() using package configuration.');
                        } elseif ($table !== null && $feature !== null && ($class->getMethod('setTable') !== null || ($catalog->owners['table:'.$table] ?? null) !== $feature)) {
                            $report('model-table', $class->getStartLine(), 'Register the literal table with the owning feature without overriding setTable().');
                        }
                    } elseif ($table === null || ($catalog->owners['table:'.$table] ?? null) !== $feature || $class->getMethod('getTable') !== null || $class->getMethod('setTable') !== null) {
                        $report('model-table', $class->getStartLine(), 'Declare a protected literal table owned by this feature.');
                    }
                }
            } elseif ($public && $class instanceof Node\Stmt\Trait_) {
                $report('api-shape', $class->getStartLine(), 'Traits are not public boundary contracts.');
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
            if ($action && in_array($target, [Container::class, ContainerContract::class, Application::class, ApplicationContract::class, ContainerInterface::class], true)) {
                $report('banned-footgun', $line, 'Actions must inject their actual dependencies, not a service container: '.$target);
            }
            $targetNamespace = null;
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
                    if (preg_match('~^(?:packages/[^/]+/)?(?:routes|bootstrap|config)/~', $auxiliary) && preg_match('/^Features\\\\[^\\\\]+\\\\(.+)$/D', $otherLocal, $match) && ! str_starts_with($match[1], 'Api\\')) {
                        $report('feature-private', $line, 'Use the feature public Api instead of '.$target);
                    }

                    break;
                }
                if (! $other['application'] && ! $canonicalProvider && preg_match('/^(Host|Drivers)\\\\/', $otherLocal)) {
                    $report('layer-direction', $line, 'Depend on another package public contract, not its concrete adapter: '.$target);
                }
                if ($public && ! preg_match('/^(Features\\\\[^\\\\]+\\\\Api|Shared\\\\Contracts|Contracts|Data)(\\\\|$)/', $otherLocal)) {
                    $report('api-leak', $line, 'Public contracts cannot expose another source root internal type: '.$target);
                }
                if (preg_match('/^Features\\\\[^\\\\]+\\\\(.+)$/D', $otherLocal, $match) === 1) {
                    if (preg_match('~^(Platform|Host|Drivers|Shared)/~', $relative) === 1) {
                        $report('layer-direction', $line, 'Core or external boundary cannot depend on another package feature: '.$target);
                    } elseif (! str_starts_with($match[1], 'Api\\')) {
                        $report('feature-private', $line, 'Cross-package feature access must use the public Api: '.$target);
                    }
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
                    if (preg_match('~^(Platform|Host|Drivers|Shared|Contracts|Data)/~', $relative) === 1) {
                        $report('layer-direction', $line, 'Core or external boundary cannot depend on '.$target);
                    } elseif ($feature !== $match[1] && ! str_starts_with($match[2], 'Api\\')) {
                        $report('feature-private', $line, 'Use the owning feature public Api instead of '.$target);
                    } elseif ($public && ! str_starts_with($match[2], 'Api\\')) {
                        $report('api-leak', $line, 'Public contracts cannot expose '.$target);
                    }
                }
                if (str_starts_with($relative, 'Platform/') && (str_starts_with($local, 'Host\\') || str_starts_with($local, 'Drivers\\'))) {
                    $report('layer-direction', $line, 'Platform must not depend on '.$target);
                }
                if (($feature !== null || str_starts_with($relative, 'Shared/')) && (str_starts_with($local, 'Host\\') || str_starts_with($local, 'Drivers\\'))) {
                    $report('layer-direction', $line, 'Depend on a shared contract, not '.$target);
                }
                if ($source !== null && ! $source['application'] && str_starts_with($local, 'Drivers\\') && ! str_starts_with($relative, 'Drivers/') && ! $canonicalProvider) {
                    $report('layer-direction', $line, 'Inject the driver contract instead of '.$target);
                }
                if ($feature !== null && $source !== null && $source['application'] && ! preg_match('/^(Features|Platform|Shared|Host)\\\\/', $local)) {
                    $report('feature-private', $line, 'Move legacy application dependencies into their owning feature or a shared contract: '.$target);
                }
                if ($public && ! preg_match('/^(Features\\\\[^\\\\]+\\\\Api|Shared\\\\Contracts|Contracts|Data)(\\\\|$)/', $local)) {
                    $report('api-leak', $line, 'Public contract references an internal type: '.$target);
                }
            }
            $external = self::externalRuntime($target);
            if ($source !== null && ! $externalBoundary && $external) {
                $report('layer-direction', $line, 'Move SDK or OS process dependencies into Host or Drivers behind a pure contract: '.$target);
            }
            if ($public && in_array($target, [DateTime::class, DateTimeInterface::class, Carbon::class, ArrayObject::class, SplObjectStorage::class, stdClass::class, WeakMap::class], true)) {
                $report('api-leak', $line, 'Use an immutable boundary value instead of '.$target);
            }
            if ($public && ($external || str_starts_with($target, 'Illuminate\\') || str_starts_with($target, 'Psr\\Http\\Message\\') || str_starts_with($target, 'Symfony\\Component\\HttpFoundation\\'))) {
                $report('api-leak', $line, 'Do not expose framework runtime types: '.$target);
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\ShellExec::class) as $exec) {
            if ($source !== null && ! $externalBoundary) {
                $report('layer-direction', $exec->getStartLine(), 'Move native process or network execution into Host or Drivers.');
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\FuncCall::class) as $call) {
            $name = null;
            if ($call->name instanceof Node\Name && count($call->name->getParts()) === 1) {
                if (! $call->name instanceof Node\Name\FullyQualified) {
                    $resolved = $call->name->getAttribute('namespacedName');
                    if ($resolved instanceof Node\Name && count($resolved->getParts()) > 1 && isset($functions[strtolower($resolved->toString())])) {
                        continue;
                    }
                }
                $name = strtolower($call->name->getLast());
            } elseif ($call->name instanceof Node\Scalar\String_) {
                $literal = ltrim($call->name->value, '\\');
                if (! str_contains($literal, '\\')) {
                    $name = strtolower($literal);
                }
            }
            if ($name === null) {
                continue;
            }
            if ($source !== null && ! $externalBoundary && in_array($name, ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'curl_exec', 'curl_multi_exec'], true)) {
                $report('layer-direction', $call->getStartLine(), 'Move native process or network execution into Host or Drivers.');
            }
            if (($runtime && in_array($name, ['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until', 'dd', 'dump', 'ray', 'var_dump', 'class_alias'], true)) || ($name === 'env' && ! $configuration) || ($action && in_array($name, ['app', 'resolve'], true))) {
                $report('banned-footgun', $call->getStartLine(), 'Replace '.$name.'() with an explicit dependency or supported runtime mechanism.');
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\StaticCall::class) as $call) {
            $this->checkStaticCall($call, $source, $action, $externalBoundary, $packageRuntime, $classes, $modelTraits, $traitHasUsers, $report);
        }
        foreach (token_get_all($code) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $comment = $token[1];
            if (preg_match('/@phpstan-ignore|@psalm-suppress|phpcs:(?:disable|ignore)|@(?:skip|incomplete)\b/i', $comment)) {
                $report('no-suppression', $token[2], 'Fix the diagnostic instead of suppressing it.');
            } elseif ($source !== null && ! preg_match('/@(?:license|copyright|param|return|var|template|implements|extends|property|method|throws|mixin|use|deprecated|inheritDoc|internal|phpstan-(?:type|import-type|assert(?:-if-(?:true|false))?|param|return|var|template(?:-covariant|-contravariant)?|pure|impure|immutable|sealed|consistent-constructor|require-extends|require-implements))\b|SPDX-License-Identifier|prettier-ignore|https:\/\/(?:github\.com|[^ ]+\/rfc)/i', $comment) && ! ($public && $token[0] === T_DOC_COMMENT)) {
                $report('comment-hygiene', $token[2], 'Replace narrative comments with types, tests or explicit external references.');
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
     * @param  array{namespace: string, path: string, application: bool}|null  $source
     * @param  array<string, array{parent: ?string, relative: string}>  $classes
     * @param  array<string, true>  $modelTraits
     * @param  array<string, true>  $traitHasUsers
     * @param  callable(string, int, string): void  $report
     */
    private function checkStaticCall(
        Node\Expr\StaticCall $call,
        ?array $source,
        bool $action,
        bool $externalBoundary,
        bool $packageRuntime,
        array $classes,
        array $modelTraits,
        array $traitHasUsers,
        callable $report,
    ): void {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            return;
        }
        $enclosingClass = self::enclosingClass($call);
        $rawClass = $call->class->toString();
        $lowerClass = strtolower($rawClass);
        $method = strtolower($call->name->toString());
        $enclosingName = $enclosingClass !== null && $enclosingClass->name !== null
            ? (isset($enclosingClass->namespacedName) ? $enclosingClass->namespacedName->toString() : $enclosingClass->name->toString())
            : null;
        if (in_array($lowerClass, ['self', 'static'], true)) {
            $class = $enclosingName ?? $rawClass;
            $anonymousModel = $enclosingClass instanceof Node\Stmt\Class_ && $enclosingClass->name === null && $enclosingClass->extends !== null
                ? self::isEloquentModel($enclosingClass->extends->toString(), $classes)
                : false;
            $traitSelfCall = $enclosingClass instanceof Node\Stmt\Trait_
                && ! self::traitDeclaresMethod($enclosingClass, $method)
                && (($enclosingName !== null && isset($modelTraits[$enclosingName]))
                    || ($enclosingName !== null && ! isset($traitHasUsers[$enclosingName])));
        } elseif ($lowerClass === 'parent') {
            $class = ($enclosingClass instanceof Node\Stmt\Class_ ? $enclosingClass->extends?->toString() : null) ?? $rawClass;
            $anonymousModel = false;
            $traitSelfCall = $enclosingClass instanceof Node\Stmt\Trait_
                && (($enclosingName !== null && isset($modelTraits[$enclosingName]))
                    || ($enclosingName !== null && ! isset($traitHasUsers[$enclosingName])));
        } else {
            $class = self::GLOBAL_CLASS_ALIASES[$lowerClass] ?? $rawClass;
            $anonymousModel = false;
            $traitSelfCall = false;
        }
        if ($action && in_array($class, [App::class, Container::class], true) && in_array($method, ['make', 'makewith', 'resolve', 'get', 'getinstance', 'call'], true)) {
            $report('banned-footgun', $call->getStartLine(), 'Inject action dependencies rather than resolving them from the container.');
        }
        $isModelReceiver = $anonymousModel || $traitSelfCall || $class === Model::class || self::isEloquentModel($class, $classes);
        if ($source !== null && (($isModelReceiver && in_array($method, ['unguard', 'unguarded'], true)) || ($class === Sleep::class && in_array($method, ['for', 'sleep', 'usleep'], true)))) {
            $report('banned-footgun', $call->getStartLine(), 'Global unguard or imperative sleep is prohibited.');
        }
        if ($packageRuntime && (in_array($method, ['shouldbestrict', 'preventlazyloading', 'preventsilentlydiscardingattributes', 'preventaccessingmissingattributes', 'prohibitdestructivecommands'], true) || ($isModelReceiver && in_array($method, ['unguard', 'unguarded'], true)) || ($class === Date::class && $method === 'use'))) {
            $report('package-host', $call->getStartLine(), 'Package must not mutate host global settings.');
        }
        if ($source !== null && ! $externalBoundary && in_array($class, [Http::class, Process::class, File::class], true)) {
            $report('layer-direction', $call->getStartLine(), 'Move external integration into Host or Drivers and depend on its contract.');
        }
    }

    /** @return list<string> */
    private static function directUsedTraits(Node\Stmt\ClassLike $classLike): array
    {
        $traits = [];
        foreach ($classLike->stmts as $stmt) {
            if (! $stmt instanceof Node\Stmt\TraitUse) {
                continue;
            }
            foreach ($stmt->traits as $trait) {
                $traits[] = $trait->toString();
            }
        }

        return $traits;
    }

    private static function traitDeclaresMethod(Node\Stmt\Trait_ $trait, string $lowerMethod): bool
    {
        return array_any($trait->getMethods(), static fn (Node\Stmt\ClassMethod $method): bool => strtolower($method->name->toString()) === $lowerMethod);
    }

    private static function enclosingClass(Node $node): ?Node\Stmt\ClassLike
    {
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node) {
            if ($parent instanceof Node\Stmt\ClassLike) {
                return $parent;
            }
            $parent = $parent->getAttribute('parent');
        }

        return null;
    }

    /** @param array<string, array{parent: ?string, relative: string}> $classes */
    private static function isEloquentModel(string $class, array $classes): bool
    {
        $cursor = $class;
        $seen = [];
        while (true) {
            if (in_array($cursor, self::ELOQUENT_BASES, true)) {
                return true;
            }
            if (in_array($cursor, self::NON_MODEL_BASES, true) || isset($seen[$cursor])) {
                return false;
            }
            $seen[$cursor] = true;
            if (! array_key_exists($cursor, $classes)) {
                if ($cursor === $class) {
                    return false;
                }
                $relative = $classes[$class]['relative'] ?? '';

                return preg_match('~^(?:Features/[^/]+/)?Models/[^/]+\.php$~D', $relative) === 1;
            }
            $parent = $classes[$cursor]['parent'];
            if ($parent === null) {
                return false;
            }
            $cursor = $parent;
        }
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

    /** @param list<string> $manifestPrefixes */
    private static function manifestPrefixForFile(string $file, array $manifestPrefixes): string
    {
        $best = '';
        foreach ($manifestPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($file, $prefix.'/') && strlen($prefix) > strlen($best)) {
                $best = $prefix;
            }
        }

        return $best;
    }

    /**
     * @param  array<Node>  $ast
     * @return list<string>
     */
    private static function topLevelFunctions(array $ast): array
    {
        $names = [];
        foreach ($ast as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                foreach ($stmt->stmts as $inner) {
                    if ($inner instanceof Node\Stmt\Function_ && isset($inner->namespacedName) && count($inner->namespacedName->getParts()) > 1) {
                        $names[] = strtolower($inner->namespacedName->toString());
                    }
                }
            } elseif ($stmt instanceof Node\Stmt\Function_ && isset($stmt->namespacedName) && count($stmt->namespacedName->getParts()) > 1) {
                $names[] = strtolower($stmt->namespacedName->toString());
            }
        }

        return $names;
    }

    private static function externalRuntime(string $target): bool
    {
        if ($target === 'Illuminate\\Filesystem\\'.'Filesystem') {
            return true;
        }

        return array_any([
            'GuzzleHttp\\',
            'Stripe\\',
            'Psr\\Http\\Client\\',
            'Illuminate\\Http\\Client\\',
            'Illuminate\\Process\\',
            'Symfony\\Component\\Process\\',
            'Symfony\\Component\\HttpClient\\',
            'Symfony\\Contracts\\HttpClient\\',
            'Symfony\\Component\\Filesystem\\',
            'Symfony\\Component\\Mailer\\',
        ], static fn (string $prefix): bool => str_starts_with($target, $prefix));
    }
}
