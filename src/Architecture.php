<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use ArrayObject;
use Carbon\Carbon;
use DateTime;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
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
        'model-table' => 'Concrete feature models need a literal owned table.',
        'namespace-path' => 'Production declarations follow the PSR-4 source layout.',
        'banned-footgun' => 'Reject sleep, env outside config, global unguard, and service location in actions.',
        'no-suppression' => 'Reject inline static-analysis and test suppressions.',
        'comment-hygiene' => 'Reject narrative comments except explicit legal, contract and external-constraint forms.',
        'architecture.transactionOwner' => 'Database transaction boundaries belong in Actions.',
        'architecture.schemaMutation' => 'Schema mutations belong in migrations.',
        'architecture.rawSql' => 'Raw SQL templates must be statically known; bind dynamic values.',
        'architecture.writeOwner' => 'PHPStan resolves durable write calls and verifies declared writers.',
    ];

    public function __construct(private Project $project) {}

    /** @return list<string> */
    public function check(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        $visited = [];
        $application = $this->project->applicationDirectory();
        $catalogs = new CatalogSet($this->project);
        $sources = array_map(static fn (Catalog $catalog): array => $catalog->source, $catalogs->catalogs);
        usort($sources, static fn (array $left, array $right): int => strlen($right['namespace']) <=> strlen($left['namespace']));
        foreach ($catalogs->catalogs as $catalog) {
            $source = $catalog->source;
            foreach ($this->project->phpFiles($source['path']) as $file) {
                if (isset($visited[$file])) {
                    continue;
                }
                $visited[$file] = true;
                array_push($errors, ...$this->inspect($file, $catalog, $sources, $application));
            }
        }
        foreach ($this->project->paths() as $path) {
            if (! is_dir($this->project->root.'/'.$path)) {
                continue;
            }
            foreach ($this->project->phpFiles($path) as $file) {
                if (! isset($visited[$file])) {
                    $visited[$file] = true;
                    array_push($errors, ...$this->inspect($file, null, $sources, $application));
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  list<array{namespace: string, path: string, application: bool}>  $sources
     * @return list<string>
     */
    private function inspect(string $file, ?Catalog $catalog, array $sources, ?string $application): array
    {
        $code = file_get_contents($this->project->root.'/'.$file);
        if ($code === false) {
            throw new RuntimeException('Cannot read '.$file);
        }
        $errors = [];
        $report = static function (string $rule, int $line, string $detail) use (&$errors, $file): void {
            $errors[] = $file.':'.$line.' ['.$rule.'] '.$detail;
        };
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        $ast = new NodeTraverser(new NameResolver)->traverse($ast);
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
        if ($feature !== null) {
            $insideRoutes = preg_match('~^Features/[^/]+/Routes/.+\.php$~D', $relative) === 1;
            foreach (RouteGroupCheck::violations($ast, $insideRoutes) as $line) {
                $report('route-group', $line, $insideRoutes ? 'Place the HTTP route inside closure-based Route middleware, prefix and name groups in the same file.' : 'Register feature HTTP routes in the owning feature Routes directory.');
            }
        }
        $model = preg_match('~^(Features/[^/]+/)?Models/~', $relative) === 1 && ($feature !== null || ($source !== null && ! $source['application']));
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
                if ($source !== null && $source['application'] && ($model || preg_match('~^Models/~', $relative) || $class->extends?->toString() === Model::class)) {
                    foreach ($class->getProperties() as $property) {
                        foreach ($property->props as $prop) {
                            if ($prop->name->toString() === 'guarded' && $prop->default instanceof Node\Expr\Array_ && $prop->default->items === []) {
                                $report('banned-footgun', $prop->getStartLine(), 'Do not disable application model mass-assignment protection with an empty guarded array.');
                            }
                        }
                    }
                }
                if ($model && ! $class->isAbstract()) {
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
            if ($action && in_array($target, [Container::class, ContainerContract::class, 'Illuminate\Foundation\Application', ApplicationContract::class, ContainerInterface::class], true)) {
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
                if (($feature !== null || $action || preg_match('~^(Platform|Shared|Contracts|Data)/~', $relative)) && preg_match('/^(Host|Drivers)\\\\/', $otherLocal)) {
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
                if ($source !== null && ! $source['application'] && str_starts_with($local, 'Drivers\\') && ! str_starts_with($relative, 'Drivers/') && ! str_ends_with($relative, 'ServiceProvider.php')) {
                    $report('layer-direction', $line, 'Inject the driver contract instead of '.$target);
                }
                if ($feature !== null && $source !== null && $source['application'] && ! preg_match('/^(Features|Platform|Shared)\\\\/', $local)) {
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
        foreach ($finder->findInstanceOf($ast, Node\Expr\FuncCall::class) as $call) {
            if ($call->name instanceof Node\Name) {
                $name = strtolower($call->name->getLast());
            } elseif ($call->name instanceof Node\Scalar\String_) {
                $name = strtolower(ltrim($call->name->value, '\\'));
            } else {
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
            if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
                continue;
            }
            $class = $call->class->toString();
            $method = strtolower($call->name->toString());
            if ($action && in_array($class, [App::class, Container::class], true) && in_array($method, ['make', 'makewith', 'resolve', 'get', 'getinstance', 'call'], true)) {
                $report('banned-footgun', $call->getStartLine(), 'Inject action dependencies rather than resolving them from the container.');
            }
            if ($source !== null && (in_array($method, ['unguard', 'unguarded'], true) || ($class === Sleep::class && in_array($method, ['for', 'sleep', 'usleep'], true)))) {
                $report('banned-footgun', $call->getStartLine(), 'Global unguard or imperative sleep is prohibited.');
            }
            if ($packageRuntime && (in_array($method, ['shouldbestrict', 'preventlazyloading', 'preventsilentlydiscardingattributes', 'preventaccessingmissingattributes', 'prohibitdestructivecommands', 'unguard', 'unguarded'], true) || ($class === Date::class && $method === 'use'))) {
                $report('package-host', $call->getStartLine(), 'Package must not mutate host global settings.');
            }
            if ($source !== null && ! $externalBoundary && in_array($class, [Http::class, Process::class, File::class], true)) {
                $report('layer-direction', $call->getStartLine(), 'Move external integration into Host or Drivers and depend on its contract.');
            }
        }
        foreach (token_get_all($code) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $comment = $token[1];
            if (preg_match('/@phpstan-ignore|@psalm-suppress|phpcs:ignore|@(?:skip|incomplete)\b/i', $comment)) {
                $report('no-suppression', $token[2], 'Fix the diagnostic instead of suppressing it.');
            } elseif ($source !== null && ! preg_match('/@(?:license|copyright|param|return|var|template|implements|extends|property|method|throws|mixin|use|deprecated|phpstan-(?:type|import-type|assert(?:-if-(?:true|false))?|param|return|var|template(?:-covariant|-contravariant)?))\b|SPDX-License-Identifier|prettier-ignore|https:\/\/(?:github\.com|[^ ]+\/rfc)/i', $comment) && ! ($public && $token[0] === T_DOC_COMMENT)) {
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

    private static function externalRuntime(string $target): bool
    {
        return array_any([
            'GuzzleHttp\\',
            'Stripe\\',
            'Psr\\Http\\Client\\',
            'Illuminate\\Http\\Client\\',
            'Symfony\\Component\\Process\\',
            'Symfony\\Component\\HttpClient\\',
            'Symfony\\Contracts\\HttpClient\\',
            'Symfony\\Component\\Filesystem\\',
            'Symfony\\Component\\Mailer\\',
        ], static fn (string $prefix): bool => str_starts_with($target, $prefix));
    }
}
