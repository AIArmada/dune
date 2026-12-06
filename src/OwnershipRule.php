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
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PDO;
use PDOStatement;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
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
    private readonly CatalogSet $catalogs;

    private readonly string $projectRoot;

    private readonly ?string $applicationDirectory;

    /** @var array<string, list<string>> */
    private array $tables = [];

    public function __construct(private readonly ReflectionProvider $reflectionProvider, string $projectRoot)
    {
        $project = new Project($projectRoot);
        $this->projectRoot = $project->root;
        $this->applicationDirectory = $project->applicationDirectory();
        $this->catalogs = new CatalogSet($project);
    }

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall && ! $node instanceof Node\Expr\StaticCall) {
            return [];
        }
        $method = $this->methodName($node, $scope);
        $dbMethods = ['save', 'savequietly', 'saveorfail', 'push', 'pushquietly', 'create', 'createquietly', 'forcecreate', 'forcecreatequietly', 'update', 'updatequietly', 'updateorcreate', 'firstorcreate', 'createorfirst', 'incrementorcreate', 'delete', 'deletequietly', 'destroy', 'forcedelete', 'forcedestroy', 'restore', 'restoreorcreate', 'createorrestore', 'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'touch', 'touchquietly', 'touchowners', 'insert', 'insertgetid', 'insertorignore', 'insertusing', 'insertorignoreusing', 'updateorinsert', 'upsert', 'truncate', 'attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot', 'savemany', 'savemanyquietly', 'createmany', 'createmanyquietly', 'updatefrom', 'settable', 'statement', 'unprepared', 'affectingstatement', 'incrementeach', 'decrementeach', 'updateorfail', 'deleteorfail'];
        $storeMethods = ['put', 'putfile', 'putfileas', 'set', 'setex', 'setnx', 'mset', 'hset', 'hmset', 'hdel', 'del', 'rpush', 'lpush', 'lpop', 'rpop', 'sadd', 'srem', 'zadd', 'zrem', 'write', 'writestream', 'delete', 'deletedirectory', 'makedirectory', 'copy', 'move', 'append', 'prepend', 'forget', 'flush', 'forever', 'remember', 'rememberforever', 'add', 'increment', 'decrement', 'pull', 'putmany', 'setmultiple', 'deletemultiple', 'clear', 'persist', 'expire', 'expireat', 'pexpire', 'pexpireat', 'unlink', 'getdel', 'getset', 'hincrby', 'incr', 'decr', 'incrby', 'decrby', 'flushdb', 'flushall', 'rename', 'renamenx', 'restore', 'eval', 'evalsha', 'command', 'pipeline', 'transaction'];
        $schemaMethods = ['create', 'table', 'drop', 'dropifexists', 'dropalltables', 'dropallviews', 'dropalltypes', 'createdatabase', 'dropdatabaseifexists', 'rename', 'enableforeignkeyconstraints', 'disableforeignkeyconstraints', 'withoutforeignkeyconstraints'];
        $sqlReads = ['select', 'selectone', 'selectfromwriteconnection', 'selectresultsets', 'scalar', 'cursor'];
        $sqlWrites = ['insert', 'update', 'delete', 'statement', 'unprepared', 'affectingstatement'];
        $sqlFragments = ['raw' => 'value', 'selectraw' => 'expression', 'fromraw' => 'expression', 'whereraw' => 'sql', 'orwhereraw' => 'sql', 'havingraw' => 'sql', 'orhavingraw' => 'sql', 'orderbyraw' => 'sql', 'groupbyraw' => 'sql'];
        if ($method !== null && ! in_array($method, $sqlReads, true) && ! isset($sqlFragments[$method]) && ! in_array($method, $dbMethods, true) && ! in_array($method, $storeMethods, true) && ! in_array($method, $schemaMethods, true) && ! in_array($method, ['exec', 'query', 'prepare', 'execute', 'begintransaction', 'commit', 'rollback'], true)) {
            return [];
        }
        $type = $node instanceof Node\Expr\StaticCall
            ? ($node->class instanceof Node\Name ? new ObjectType($scope->resolveName($node->class)) : $scope->getType($node->class)->getObjectTypeOrClassStringObjectType())
            : $scope->getType($node->var);
        $file = str_replace('\\', '/', realpath($scope->getFile()) ?: $scope->getFile());
        if (! str_starts_with($file, $this->projectRoot.'/')) {
            return [];
        }
        $relative = substr($file, strlen($this->projectRoot) + 1);
        $application = $this->applicationDirectory;
        $auxiliary = $application !== null && $application !== '' && str_starts_with($relative, $application.'/') ? substr($relative, strlen($application) + 1) : $relative;
        if (preg_match('~^(?:packages/[^/]+/)?database/migrations/~', $auxiliary)) {
            return [];
        }
        foreach ($this->catalogs->catalogs as $catalog) {
            if (str_starts_with($relative, $catalog->source['path'].'/')) {
                $local = substr($relative, strlen($catalog->source['path']) + 1);
                if (preg_match('~^(?:Features/[^/]+/)?Database/Migrations/~', $local)) {
                    return [];
                }
                break;
            }
        }
        $dbReceiver = $this->isA($type, [Model::class, EloquentBuilder::class, Relation::class, QueryBuilder::class, ConnectionInterface::class, DB::class]);
        $storeReceiver = $this->isA($type, [Repository::class, Store::class, Filesystem::class, 'Illuminate\Redis\Connections\Connection', Cache::class, Storage::class, Redis::class]);
        $schemaReceiver = $this->isA($type, [SchemaBuilder::class, Schema::class]);
        $nativeReceiver = $this->isA($type, [PDO::class, PDOStatement::class]);
        $inRuntime = preg_match('~^(?:packages/[^/]+/)?(?:routes|config|bootstrap|database)/~', $auxiliary) === 1;
        foreach ($this->catalogs->catalogs as $catalog) {
            if (str_starts_with($relative, $catalog->source['path'].'/')) {
                $inRuntime = true;
                break;
            }
        }
        if ($inRuntime && $nativeReceiver && ($method === null || in_array($method, ['exec', 'query', 'prepare', 'execute', 'begintransaction', 'commit', 'rollback'], true))) {
            return [RuleErrorBuilder::message('Direct PDO execution cannot prove Dune ownership. Use an owned Laravel query/action instead.')->identifier('architecture.writeOwner')->build()];
        }
        if ($method === null) {
            if ($inRuntime && ($dbReceiver || $storeReceiver || $schemaReceiver)) {
                return [RuleErrorBuilder::message('Unresolved dynamic method on a durable resource receiver. Use an explicit method so ownership can be verified.')->identifier('architecture.writeOwner')->build()];
            }

            return [];
        }
        $connection = $this->isA($type, [ConnectionInterface::class, DB::class]);
        if ($inRuntime && $node->isFirstClassCallable() && (($dbReceiver && (in_array($method, $dbMethods, true) || isset($sqlFragments[$method]) || ($connection && (in_array($method, $sqlReads, true) || in_array($method, ['transaction', 'begintransaction', 'commit', 'rollback'], true))))) || $storeReceiver && in_array($method, $storeMethods, true) || $schemaReceiver)) {
            return [RuleErrorBuilder::message('Do not capture durable mutation or raw SQL methods as first-class callables. Invoke the method explicitly in its owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }
        if ($inRuntime && $dbReceiver) {
            $read = $connection && in_array($method, $sqlReads, true);
            $parameter = $connection && ($read || in_array($method, $sqlWrites, true)) ? 'query' : ($sqlFragments[$method] ?? null);
            if ($parameter !== null) {
                $argument = $this->targetArgument($node, $parameter);
                $sql = $argument === null ? null : $this->constantString($scope->getType($argument->value));
                if ($sql === null) {
                    return [RuleErrorBuilder::message('Raw SQL '.$method.'() must use a statically known template; pass values as bindings.')->identifier('architecture.rawSql')->build()];
                }
                $leadingSql = preg_replace('~^\s*(?:(?:--[^\r\n]*(?:\R|$)|/\*.*?\*/)\s*)*~s', '', $sql) ?? $sql;
                if ($connection && preg_match('~^(?:alter|drop|create|comment\s+on)\b~i', $leadingSql)) {
                    return [RuleErrorBuilder::message('Raw SQL schema mutations belong in migrations, not runtime or auxiliary database files.')->identifier('architecture.schemaMutation')->build()];
                }
                if ($read && preg_match('~^(?:insert|update|delete|merge|truncate|call|do|copy|grant|revoke)\b~i', $leadingSql)) {
                    return [RuleErrorBuilder::message('Do not disguise a SQL mutation as a read operation. Use a provable owned write instead.')->identifier('architecture.writeOwner')->build()];
                }
            }
        }
        $transaction = in_array($method, ['transaction', 'begintransaction', 'commit', 'rollback'], true) && $connection;
        $schema = in_array($method, $schemaMethods, true) && $schemaReceiver;
        if ($schema && preg_match('~^(?:packages/[^/]+/)?database/~', $auxiliary)) {
            return [RuleErrorBuilder::message('Schema mutations belong in migrations, not auxiliary database files.')->identifier('architecture.schemaMutation')->build()];
        }
        if ($transaction || $schema) {
            foreach ($this->catalogs->catalogs as $catalog) {
                $path = $catalog->source['path'].'/';
                if (! str_starts_with($relative, $path)) {
                    continue;
                }
                $local = substr($relative, strlen($path));
                if ($schema) {
                    return [RuleErrorBuilder::message('Schema mutations belong in migrations, not runtime source.')->identifier('architecture.schemaMutation')->build()];
                }
                if (! preg_match('~^(Features/[^/]+/)?Actions/~', $local)) {
                    return [RuleErrorBuilder::message('Database transaction boundaries belong in Actions.')->identifier('architecture.transactionOwner')->build()];
                }

                return [];
            }
            if (preg_match('~^(?:packages/[^/]+/)?database/~', $auxiliary) === 1) {
                return [RuleErrorBuilder::message('Auxiliary database files must delegate transaction boundaries to owning Actions.')->identifier('architecture.transactionOwner')->build()];
            }
            if (preg_match('~^(?:packages/[^/]+/)?(?:routes|config|bootstrap)/~', $auxiliary) === 1) {
                return [RuleErrorBuilder::message('Transaction and schema operations must not run in route, configuration or bootstrap files.')->identifier($schema ? 'architecture.schemaMutation' : 'architecture.transactionOwner')->build()];
            }

            return [];
        }
        $database = in_array($method, $dbMethods, true) && $dbReceiver;
        $store = in_array($method, $storeMethods, true) && $storeReceiver;
        if (! $database && ! $store) {
            return [];
        }
        $resource = $this->resource($node, $database, $scope);
        $ambiguous = $resource === '';
        $resources = $ambiguous || $resource === null ? [] : [$resource];
        if ($database && ! $ambiguous && $resources === []) {
            $models = $type->getObjectClassNames();
            array_push($models, ...$type->getTemplateType(EloquentBuilder::class, 'TModel')->getObjectClassNames());
            array_push($models, ...$type->getTemplateType(Relation::class, 'TRelatedModel')->getObjectClassNames());
            $targets = [];
            foreach (array_unique($models) as $model) {
                if ($this->isA(new ObjectType($model), [Model::class])) {
                    $targets[] = $this->modelTables($model);
                }
            }
            $targets = array_unique($targets, SORT_REGULAR);
            if (count($targets) === 1) {
                $resources = reset($targets);
            }
        }
        if ($store && in_array($method, ['eval', 'evalsha', 'command', 'pipeline', 'transaction'], true)) {
            $resources = [];
        }
        if ($database && in_array($method, ['attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot', 'touchowners', 'push', 'pushquietly', 'settable', 'statement', 'unprepared', 'affectingstatement'], true)) {
            $resources = [];
        }
        $class = $scope->getClassReflection()?->getName() ?? '';
        foreach ($this->catalogs->catalogs as $catalog) {
            $path = $catalog->source['path'].'/';
            if (! str_starts_with($relative, $path)) {
                continue;
            }
            $local = substr($relative, strlen($path));
            $feature = $catalog->feature($local);
            foreach ($resources as $resource) {
                $owner = $this->catalogs->owners[$resource] ?? null;
                if ($owner !== null && $owner['path'] !== $catalog->source['path']) {
                    return [RuleErrorBuilder::message('Durable resource '.$resource.' belongs to '.$owner['feature'].'. Delegate through its public API.')->identifier('architecture.writeOwner')->build()];
                }
            }
            if (! $catalog->modular() && $feature === null && preg_match('~^(Actions|Persistence|Drivers)/~', $local)) {
                return [];
            }
            $declared = $catalog->writers[$class] ?? [];
            $unowned = array_values(array_diff($resources, $declared));
            if ($resources !== [] && $unowned === []) {
                return [];
            }

            return [RuleErrorBuilder::message('Unregistered durable mutation'.($resources === [] ? ' of an unresolved resource' : ' of '.implode(', ', $unowned)).'. Use a provable resource target in a declared owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }

        if (preg_match('~^(?:packages/[^/]+/)?database/~', $auxiliary) === 1) {
            return [RuleErrorBuilder::message('Auxiliary database files must delegate durable mutations to their owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }
        if (preg_match('~^(?:packages/[^/]+/)?(?:routes|config|bootstrap)/~', $auxiliary) === 1) {
            return [RuleErrorBuilder::message('Durable mutations are not permitted in root route, configuration or bootstrap files. Delegate to the owning action.')->identifier('architecture.writeOwner')->build()];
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

    private function methodName(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?string
    {
        if ($node->name instanceof Node\Identifier) {
            return strtolower($node->name->toString());
        }
        $name = $this->constantString($scope->getType($node->name));

        return $name === null ? null : strtolower($name);
    }

    private function constantString(Type $type): ?string
    {
        $strings = $type->getConstantStrings();

        return count($strings) === 1 && $strings[0]->isSuperTypeOf($type)->yes() ? $strings[0]->getValue() : null;
    }

    private function resource(Node\Expr $node, bool $database, Scope $scope): ?string
    {
        while ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            $method = $this->methodName($node, $scope);
            if ($method === null) {
                return '';
            }
            if (in_array($method, $database ? ['table', 'from', 'fromraw', 'fromsub'] : ['disk', 'store', 'connection'], true)) {
                if (in_array($method, ['fromraw', 'fromsub'], true)) {
                    return '';
                }
                $arg = $this->targetArgument($node, $database ? 'table' : 'name');
                if ($arg === null) {
                    return '';
                }
                $target = $this->constantString($scope->getType($arg->value));
                if ($target === null || ! preg_match('/^[A-Za-z0-9_.:-]+$/D', $target)) {
                    return '';
                }

                return ($database ? 'table:' : 'store:').$target;
            }
            if ($node instanceof Node\Expr\StaticCall) {
                break;
            }
            $node = $node->var;
        }

        return null;
    }

    private function targetArgument(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, string $parameter): ?Node\Arg
    {
        $target = null;
        foreach ($node->args as $index => $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                return null;
            }
            if ($arg->name?->toString() === $parameter || ($index === 0 && $arg->name === null)) {
                if ($target !== null) {
                    return null;
                }
                $target = $arg;
            }
        }

        return $target;
    }

    /** @return list<string> */
    private function modelTables(string $model): array
    {
        if (array_key_exists($model, $this->tables)) {
            return $this->tables[$model];
        }
        $this->tables[$model] = [];
        if (! $this->reflectionProvider->hasClass($model)) {
            return [];
        }
        $reflection = $this->reflectionProvider->getClass($model);
        if (! $reflection->hasNativeMethod('getTable') || ! $reflection->hasNativeMethod('setTable') || $reflection->getNativeMethod('setTable')->getDeclaringClass()->getName() !== Model::class) {
            return [];
        }
        $getterOwner = $reflection->getNativeMethod('getTable')->getDeclaringClass()->getName();
        $file = $reflection->getFileName();
        if ($file === null || ! is_file($file)) {
            return [];
        }
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($file)) ?? [];
        $ast = new NodeTraverser(new NameResolver)->traverse($ast);
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if ($class->name === null || ! isset($class->namespacedName) || $class->namespacedName->toString() !== $model || $class->getMethod('setTable') !== null) {
                continue;
            }
            $getter = $class->getMethod('getTable');
            if ($getter !== null && $getterOwner === $model) {
                foreach ($this->catalogs->catalogs as $catalog) {
                    if ($catalog->source['application'] || ! str_starts_with($model, $catalog->source['namespace'].'\\')) {
                        continue;
                    }

                    return $this->tables[$model] = ConfiguredTable::resources($getter);
                }

                return [];
            }
            if ($getter !== null || $getterOwner !== Model::class) {
                return [];
            }
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    if ($property->isProtected() && $prop->name->toString() === 'table' && $prop->default instanceof Node\Scalar\String_) {
                        return $this->tables[$model] = ['table:'.$prop->default->value];
                    }
                }
            }
        }

        return [];
    }
}
