<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** @implements Rule<Node\Expr> */
final class OwnershipRule implements Rule
{
    /** @var list<Catalog> */
    private array $catalogs = [];

    /** @var array<string, string|null> */
    private array $tables = [];

    public function __construct(private readonly ReflectionProvider $reflectionProvider, private readonly string $projectRoot)
    {
        $project = new Project($projectRoot);
        foreach ($project->sources() as $source) {
            $this->catalogs[] = new Catalog($project, $source);
        }
    }

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ((! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall && ! $node instanceof Node\Expr\StaticCall) || ! $node->name instanceof Node\Identifier) {
            return [];
        }
        $method = strtolower($node->name->toString());
        $dbMethods = ['save', 'savequietly', 'saveorfail', 'push', 'pushquietly', 'create', 'createquietly', 'forcecreate', 'forcecreatequietly', 'update', 'updatequietly', 'updateorcreate', 'firstorcreate', 'createorfirst', 'delete', 'deletequietly', 'destroy', 'forcedelete', 'forcedestroy', 'restore', 'restoreorcreate', 'createorrestore', 'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'touch', 'touchquietly', 'insert', 'insertgetid', 'insertorignore', 'insertusing', 'upsert', 'truncate', 'attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot', 'savemany', 'createmany', 'updatefrom', 'statement', 'unprepared', 'affectingstatement', 'incrementeach', 'decrementeach'];
        $storeMethods = ['put', 'putfile', 'putfileas', 'set', 'setex', 'setnx', 'mset', 'hset', 'hmset', 'hdel', 'del', 'rpush', 'lpush', 'lpop', 'rpop', 'sadd', 'srem', 'zadd', 'zrem', 'write', 'writestream', 'delete', 'deletedirectory', 'makedirectory', 'copy', 'move', 'append', 'prepend', 'forget', 'flush', 'forever', 'remember', 'rememberforever', 'add', 'increment', 'decrement', 'pull'];
        $type = $node instanceof Node\Expr\StaticCall
            ? ($node->class instanceof Node\Name ? new ObjectType($scope->resolveName($node->class)) : $scope->getType($node->class))
            : $scope->getType($node->var);
        $database = in_array($method, $dbMethods, true) && $this->isA($type, [Model::class, EloquentBuilder::class, Relation::class, QueryBuilder::class, ConnectionInterface::class, DB::class]);
        $store = in_array($method, $storeMethods, true) && $this->isA($type, [Repository::class, Store::class, Filesystem::class, 'Illuminate\Redis\Connections\Connection', Cache::class, Storage::class, Redis::class]);
        if (! $database && ! $store) {
            return [];
        }
        $file = str_replace('\\', '/', $scope->getFile());
        $relative = substr($file, strlen($this->projectRoot) + 1);
        if (preg_match('~(^|/)(Database/Migrations|database/migrations)/~', $relative)) {
            return [];
        }
        $resource = $this->resource($node, $database);
        if ($database && $resource === null) {
            $models = $type->getObjectClassNames();
            array_push($models, ...$type->getTemplateType(EloquentBuilder::class, 'TModel')->getObjectClassNames());
            array_push($models, ...$type->getTemplateType(Relation::class, 'TRelatedModel')->getObjectClassNames());
            foreach ($models as $model) {
                if ($this->isA(new ObjectType($model), [Model::class])) {
                    $resource ??= $this->modelTable($model);
                }
            }
        }
        $class = $scope->getClassReflection()?->getName() ?? '';
        foreach ($this->catalogs as $catalog) {
            $path = $catalog->source['path'].'/';
            if (! str_starts_with($relative, $path)) {
                continue;
            }
            $local = substr($relative, strlen($path));
            $feature = $catalog->feature($local);
            if (! $catalog->modular() && $feature === null && preg_match('~^(Actions|Persistence|Drivers)/~', $local)) {
                return [];
            }
            $declared = $catalog->writers[$class] ?? [];
            if ($resource !== null && in_array($resource, $declared, true)) {
                return [];
            }
            if ($resource === null && ! $database && count(array_filter($declared, static fn (string $value): bool => str_starts_with($value, 'store:'))) === 1) {
                return [];
            }

            return [RuleErrorBuilder::message('Unregistered durable mutation'.($resource === null ? ' of an unresolved resource' : ' of '.$resource).'. Use a provable resource target in a declared owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }

        return [];
    }

    /** @param list<string> $bases */
    private function isA(Type $type, array $bases): bool
    {
        foreach ($type->getObjectClassNames() as $class) {
            foreach ($bases as $base) {
                if (new ObjectType($base)->isSuperTypeOf(new ObjectType($class))->yes()) {
                    return true;
                }
            }
        }

        return false;
    }

    private function resource(Node\Expr $node, bool $database): ?string
    {
        while ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            $arg = $node->args[0] ?? null;
            if ($node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), $database ? ['table', 'from'] : ['disk', 'store', 'connection'], true) && $arg instanceof Node\Arg && $arg->value instanceof Node\Scalar\String_) {
                return ($database ? 'table:' : 'store:').$arg->value->value;
            }
            if ($node instanceof Node\Expr\StaticCall) {
                break;
            }
            $node = $node->var;
        }

        return null;
    }

    private function modelTable(string $model): ?string
    {
        if (array_key_exists($model, $this->tables)) {
            return $this->tables[$model];
        }
        $this->tables[$model] = null;
        if (! $this->reflectionProvider->hasClass($model)) {
            return null;
        }
        $file = $this->reflectionProvider->getClass($model)->getFileName();
        if ($file === null || ! is_file($file)) {
            return null;
        }
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($file)) ?? [];
        $short = substr($model, (int) strrpos($model, '\\') + 1);
        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if ($class->name?->toString() !== $short) {
                continue;
            }
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    if ($prop->name->toString() === 'table' && $prop->default instanceof Node\Scalar\String_) {
                        return $this->tables[$model] = 'table:'.$prop->default->value;
                    }
                }
            }
        }

        return null;
    }
}
