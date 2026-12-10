<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Redis\Connection as RedisConnection;
use Illuminate\Database\Capsule\Manager as CapsuleManager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Grammar;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Redis\Connections\Connection as RedisConnectionImplementation;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Traits\ForwardsCalls;
use PDO;
use PDOStatement;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use Psr\SimpleCache\CacheInterface;

/** @implements Rule<Node> */
final class OwnershipRule implements Rule
{
    private const array DB_RECEIVERS = [Model::class, EloquentBuilder::class, Relation::class, QueryBuilder::class, ConnectionInterface::class, DB::class, DatabaseManager::class, CapsuleManager::class, Factory::class];

    private const array STORE_RECEIVERS = [Repository::class, Store::class, Filesystem::class, RedisConnectionImplementation::class, RedisConnection::class, RedisManager::class, CacheManager::class, FilesystemManager::class, CacheInterface::class, Cache::class, Storage::class, Redis::class];

    private const array SCHEMA_RECEIVERS = [SchemaBuilder::class, Schema::class];

    private const array PDO_RECEIVERS = [PDO::class, PDOStatement::class];

    private const array CONNECTION_RECEIVERS = [ConnectionInterface::class, DB::class, DatabaseManager::class, CapsuleManager::class];

    private const array DB_METHODS = [
        'save', 'savequietly', 'saveorfail', 'saveorignore', 'performinsert', 'performupdate', 'performdeleteonmodel',
        'push', 'pushquietly',
        'create', 'createquietly', 'forcecreate', 'forcecreatequietly',
        'createone', 'createonequietly', 'createmany', 'createmanyquietly', 'forcecreatemany', 'forcecreatemanyquietly',
        'update', 'updatequietly', 'updateorfail', 'updatefrom', 'rawupdate',
        'updateorcreate', 'firstorcreate', 'createorfirst', 'incrementorcreate', 'restoreorcreate', 'createorrestore',
        'delete', 'deletequietly', 'deleteorfail', 'destroy', 'forcedelete', 'forcedeletequietly', 'forcedestroy',
        'restore', 'restorequietly',
        'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'incrementeach', 'decrementeach',
        'touch', 'touchquietly', 'touchowners', 'touchiftouching',
        'insert', 'insertgetid', 'insertorignore', 'insertorignorereturning', 'insertusing', 'insertorignoreusing',
        'fillandinsert', 'fillandinsertorignore', 'fillandinsertgetid',
        'updateorinsert', 'upsert', 'truncate',
        'attach', 'attachorfail', 'detach', 'detachorfail', 'sync', 'syncorfail',
        'syncwithoutdetaching', 'syncwithoutdetachingorfail', 'syncwithpivotvalues', 'syncwithpivotvaluesorfail',
        'toggle', 'toggleorfail', 'updateexistingpivot', 'updateexistingpivotorfail',
        'savemany', 'savemanyquietly',
        'settable', 'settouchedrelations', 'statement', 'unprepared', 'affectingstatement',
    ];

    private const array CONNECTION_RETARGETING_METHODS = ['settableprefix', 'withouttableprefix', 'setquerygrammar', 'setschemagrammar'];

    private const array FUNCTION_CALLBACK_POSITIONS = [
        'call_user_func' => 0,
        'call_user_func_array' => 0,
        'forward_static_call' => 0,
        'forward_static_call_array' => 0,
        'array_map' => 0,
        'array_filter' => 1,
        'array_any' => 1,
        'array_all' => 1,
        'array_find' => 1,
        'array_find_key' => 1,
        'array_walk' => 1,
        'array_walk_recursive' => 1,
        'array_reduce' => 1,
        'usort' => 1,
        'uasort' => 1,
        'uksort' => 1,
        'preg_replace_callback' => 1,
        'tap' => 1,
    ];

    private const array COLLECTION_CALLBACK_METHODS = ['each', 'eachspread', 'map', 'mapspread', 'mapwithkeys', 'flatmap', 'filter', 'reject', 'reduce', 'tap', 'transform', 'pipe', 'first', 'last'];

    private const array STORE_METHODS = [
        'put', 'putfile', 'putfileas', 'set', 'setex', 'setnx', 'mset', 'hset', 'hmset', 'hdel', 'del',
        'rpush', 'lpush', 'lpop', 'rpop', 'sadd', 'srem', 'zadd', 'zrem',
        'write', 'writestream', 'delete', 'deletedirectory', 'makedirectory', 'copy', 'move',
        'copytodisk', 'movetodisk', 'setvisibility',
        'append', 'prepend', 'forget', 'flush', 'flushlocks', 'forever',
        'remember', 'rememberforever', 'sear', 'flexible', 'touch',
        'add', 'increment', 'decrement', 'pull', 'putmany', 'setmultiple', 'deletemultiple', 'clear',
        'persist', 'expire', 'expireat', 'pexpire', 'pexpireat', 'unlink', 'getdel', 'getset',
        'hincrby', 'incr', 'decr', 'incrby', 'decrby', 'flushdb', 'flushall', 'rename', 'renamenx', 'restore',
        'eval', 'evalsha', 'command', 'pipeline', 'transaction',
    ];

    private const array SCHEMA_METHODS = [
        'create', 'table', 'drop', 'dropifexists', 'dropcolumns', 'dropalltables', 'dropallviews', 'dropalltypes',
        'createdatabase', 'dropdatabaseifexists', 'rename',
        'enableforeignkeyconstraints', 'disableforeignkeyconstraints', 'withoutforeignkeyconstraints',
    ];

    private const array SQL_READS = ['select', 'selectone', 'selectfromwriteconnection', 'selectresultsets', 'scalar', 'cursor'];

    private const array SQL_WRITES = ['insert', 'update', 'delete', 'statement', 'unprepared', 'affectingstatement'];

    private const array SQL_FRAGMENTS = [
        'raw' => 'value',
        'selectraw' => 'expression',
        'fromraw' => 'expression',
        'whereraw' => 'sql',
        'orwhereraw' => 'sql',
        'havingraw' => 'sql',
        'orhavingraw' => 'sql',
        'orderbyraw' => 'sql',
        'groupbyraw' => 'sql',
        'rawvalue' => 'expression',
        'selectexpression' => 'expression',
    ];

    private const array FAIL_CLOSED_STORE_METHODS = ['eval', 'evalsha', 'command', 'pipeline', 'transaction', 'flush', 'clear', 'flushlocks', 'flushdb', 'flushall'];

    private const array FAIL_CLOSED_DB_METHODS = [
        'attach', 'attachorfail', 'detach', 'detachorfail', 'sync', 'syncorfail',
        'syncwithoutdetaching', 'syncwithoutdetachingorfail', 'syncwithpivotvalues', 'syncwithpivotvaluesorfail',
        'toggle', 'toggleorfail', 'updateexistingpivot', 'updateexistingpivotorfail',
        'touchowners', 'push', 'pushquietly', 'settable', 'settouchedrelations', 'statement', 'unprepared', 'affectingstatement',
    ];

    private const array BELONGS_TO_MANY_PIVOT_WRITES = [
        'create', 'createquietly', 'forcecreate', 'forcecreatequietly',
        'createmany', 'createmanyquietly', 'forcecreatemany', 'forcecreatemanyquietly',
        'save', 'savequietly', 'savemany', 'savemanyquietly',
        'firstorcreate', 'createorfirst', 'updateorcreate', 'restoreorcreate', 'createorrestore', 'incrementorcreate',
        'touchiftouching',
    ];

    private const array RETARGETING_METHODS = ['from', 'fromraw', 'fromsub', 'setquery', 'setmodel', 'settable', 'settouchedrelations', 'withglobalscope', 'getquery', 'getbasequery', 'tobase'];

    private const array TRANSACTION_METHODS = ['transaction', 'begintransaction', 'commit', 'rollback'];

    private const array NATIVE_PDO_METHODS = ['exec', 'query', 'prepare', 'execute', 'begintransaction', 'commit', 'rollback'];

    private const array CONDITION_SAFE_METHODS = [
        'latest', 'oldest', 'reorder', 'limit', 'take', 'skip', 'offset', 'forpage', 'forpageafterid', 'forpagebeforeid',
        'lock', 'lockforupdate', 'lockfornokeyupdate', 'sharedlock', 'distinct', 'inrandomorder',
        'withoutscopes', 'withoutglobalscope', 'withoutglobalscopes',
        'withtrashed', 'onlytrashed', 'withouttrashed',
        'select', 'addselect', 'selectraw', 'selectexpression', 'selectsub',
        'with', 'withonly', 'withcount', 'withmax', 'withmin', 'withsum', 'withavg', 'withexists', 'withaggregate',
        'withcasts', 'withattributes', 'withwherehas', 'withwherehasmorph', 'without', 'withoutrelations',
        'has', 'orhas', 'doesnthave', 'ordoesnthave',
        'usewritepdo', 'usereadpdo',
    ];

    private readonly CatalogSet $catalogs;

    /** @var array<string, true>|null */
    private ?array $builderMacros = null;

    private readonly string $projectRoot;

    private readonly ?string $applicationDirectory;

    private readonly Parser $parser;

    /** @var array<string, list<string>> */
    private array $tables = [];

    public function __construct(private readonly ReflectionProvider $reflectionProvider, string $projectRoot)
    {
        $project = new Project($projectRoot);
        $this->projectRoot = $project->root;
        $this->applicationDirectory = $project->applicationDirectory();
        $this->catalogs = new CatalogSet($project);
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (
            ! $node instanceof Node\Expr\CallLike
            && ! $node instanceof Node\Expr\Assign
            && ! $node instanceof Node\Expr\AssignOp
            && ! $node instanceof Node\Expr\AssignRef
            && ! $node instanceof Node\Expr\PreInc
            && ! $node instanceof Node\Expr\PostInc
            && ! $node instanceof Node\Expr\PreDec
            && ! $node instanceof Node\Expr\PostDec
            && ! $node instanceof Node\Expr\Array_
            && ! $node instanceof Node\Expr\List_
            && ! $node instanceof Node\Expr\Yield_
            && ! $node instanceof Node\Expr\Closure
            && ! $node instanceof Node\Expr\ArrowFunction
            && ! $node instanceof Node\Stmt\Foreach_
            && ! $node instanceof Node\Stmt\Unset_
            && ! $node instanceof Node\Stmt\Return_
        ) {
            return [];
        }

        $file = str_replace('\\', '/', realpath($scope->getFile()) ?: $scope->getFile());
        if (! str_starts_with($file, $this->projectRoot.'/')) {
            return [];
        }
        $relative = substr($file, strlen($this->projectRoot) + 1);
        $application = $this->applicationDirectory;
        $auxiliary = $application !== null && $application !== '' && str_starts_with($relative, $application.'/') ? substr($relative, strlen($application) + 1) : $relative;
        if ($this->isExemptMigration($relative, $auxiliary, $scope)) {
            return [];
        }
        $inRuntime = $this->isInRuntime($relative, $auxiliary);
        $inModel = $inRuntime && $scope->isInClass() && $this->isA(new ObjectType($scope->getClassReflection()->getName()), [Model::class]);

        if ($inRuntime && $node instanceof Node\Expr\CallLike && $this->callPassesScopedPropertyByRef($node, $scope, false)) {
            return [RuleErrorBuilder::message('Mutating or aliasing Query\\Builder::$from directly invalidates Dune ownership proof. Use a chained literal DB::table() target instead.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inModel && $node instanceof Node\Expr\CallLike && $this->callPassesScopedPropertyByRef($node, $scope, true)) {
            return [RuleErrorBuilder::message('Mutating or aliasing Eloquent Model::$table or Model::$touches directly invalidates Dune ownership proof.')->identifier('architecture.writeOwner')->build()];
        }

        if ($node instanceof Node\Expr\New_) {
            return $this->checkNewExpression($node, $scope, $inRuntime);
        }

        if ($node instanceof Node\Expr\FuncCall) {
            return $this->checkDynamicFunctionCallable($node, $scope, $inRuntime);
        }

        if ($inRuntime && $this->mutatesOrAliasesScopedProperty($node, $scope, false)) {
            return [RuleErrorBuilder::message('Mutating or aliasing Query\\Builder::$from directly invalidates Dune ownership proof. Use a chained literal DB::table() target instead.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inModel && $this->mutatesOrAliasesScopedProperty($node, $scope, true)) {
            return [RuleErrorBuilder::message('Mutating or aliasing Eloquent Model::$table or Model::$touches directly invalidates Dune ownership proof.')->identifier('architecture.writeOwner')->build()];
        }

        if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall && ! $node instanceof Node\Expr\StaticCall) {
            return [];
        }

        $method = $this->methodName($node, $scope);
        if ($inRuntime && $node instanceof Node\Expr\StaticCall && $method === 'fromcallable' && $this->isA($this->receiverType($node, $scope), [Closure::class])) {
            $arg = $this->targetArgumentFromArgs($node->args, 'callback', allowExplicitUnpack: true);
            if ($arg !== null) {
                return $this->checkCallableTarget($arg->value, $scope);
            }
        }

        if ($inRuntime && $method !== null && in_array($method, self::COLLECTION_CALLBACK_METHODS, true) && $this->isA($this->receiverType($node, $scope), [Enumerable::class])) {
            $argument = $this->targetArgumentFromArgs($node->args, 'callback', allowExplicitUnpack: true);
            if ($argument !== null) {
                $errors = $this->checkCallableTarget($argument->value, $scope);
                if ($errors !== []) {
                    return $errors;
                }
            }
        }

        if ($method !== null && ! in_array($method, [...self::SQL_READS, 'fromquery', 'when', 'unless', 'tap', 'pipe'], true) && ! isset(self::SQL_FRAGMENTS[$method]) && ! in_array($method, self::DB_METHODS, true) && ! in_array($method, self::STORE_METHODS, true) && ! in_array($method, self::SCHEMA_METHODS, true) && ! in_array($method, [...self::NATIVE_PDO_METHODS, ...self::RETARGETING_METHODS, ...self::CONNECTION_RETARGETING_METHODS], true)) {
            return [];
        }

        $nativeLifecycle = $this->nativeLifecycleReceiver($node, $scope, $method);
        $type = $nativeLifecycle ?? $this->receiverType($node, $scope);
        $dbReceiver = $this->isA($type, self::DB_RECEIVERS);
        $storeReceiver = $this->isA($type, self::STORE_RECEIVERS);
        $schemaReceiver = $this->isA($type, self::SCHEMA_RECEIVERS);
        $nativeReceiver = $this->isA($type, self::PDO_RECEIVERS);

        if ($inRuntime && $nativeReceiver && ($method === null || in_array($method, self::NATIVE_PDO_METHODS, true))) {
            return [RuleErrorBuilder::message('Direct PDO execution cannot prove Dune ownership. Use an owned Laravel query/action instead.')->identifier('architecture.writeOwner')->build()];
        }
        if ($method === null) {
            if ($inRuntime && $node->name instanceof Node\Expr && array_any($scope->getType($node->name)->getConstantStrings(), fn ($name): bool => $this->isConnectionRetargeting(strtolower($name->getValue()), $type))) {
                return [RuleErrorBuilder::message('Dynamic method may retarget a live database connection or grammar. Configure resource identities at deployment.')->identifier('architecture.writeOwner')->build()];
            }
            if ($inRuntime && ($dbReceiver || $storeReceiver || $schemaReceiver || $this->isA($type, [Grammar::class]))) {
                return [RuleErrorBuilder::message('Unresolved dynamic method on a durable resource receiver. Use an explicit method so ownership can be verified.')->identifier('architecture.writeOwner')->build()];
            }

            return [];
        }

        $connection = $this->isA($type, self::CONNECTION_RECEIVERS);
        if ($inRuntime && $this->isConnectionRetargeting($method, $type)) {
            $message = $node->isFirstClassCallable()
                ? 'Do not capture live database connection or grammar retargeting methods as first-class callables. Configure table prefixes and grammars at deployment.'
                : 'Changing a live database connection table prefix or grammar invalidates logical resource ownership. Configure the prefix and grammar at deployment and verify physical table identities.';

            return [RuleErrorBuilder::message($message)->identifier('architecture.writeOwner')->build()];
        }
        if ($inRuntime && $node->isFirstClassCallable() && (($dbReceiver && (in_array($method, self::DB_METHODS, true) || isset(self::SQL_FRAGMENTS[$method]) || ($this->isA($type, [Model::class, EloquentBuilder::class]) && $method === 'fromquery') || ($connection && (in_array($method, self::SQL_READS, true) || in_array($method, self::TRANSACTION_METHODS, true))))) || ($storeReceiver && in_array($method, self::STORE_METHODS, true)) || $schemaReceiver)) {
            return [RuleErrorBuilder::message('Do not capture durable mutation or raw SQL methods as first-class callables. Invoke the method explicitly in its owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inRuntime && $this->isA($type, [Model::class, EloquentBuilder::class, Relation::class]) && in_array($method, self::RETARGETING_METHODS, true)) {
            return [RuleErrorBuilder::message('Retargeting an Eloquent model builder invalidates Dune ownership proof. Preserve model scopes and use a concrete owning model target.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inRuntime && $this->isA($type, [Model::class, EloquentBuilder::class, Relation::class]) && in_array($method, ['when', 'unless'], true) && ! $this->safeConditionalCall($node, $scope)) {
            return [RuleErrorBuilder::message('Conditional Eloquent builder calls must use statically provable target-preserving callbacks.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inRuntime && $this->isA($type, [Model::class, EloquentBuilder::class, Relation::class]) && in_array($method, ['tap', 'pipe'], true) && ! $this->safeSingleCallbackCall($node, $scope)) {
            return [RuleErrorBuilder::message('Eloquent builder tap() and pipe() calls must use statically provable target-preserving callbacks.')->identifier('architecture.writeOwner')->build()];
        }

        if ($inRuntime && $dbReceiver) {
            $eloquentFromQuery = $this->isA($type, [Model::class, EloquentBuilder::class]) && $method === 'fromquery';
            $read = ($connection && in_array($method, self::SQL_READS, true)) || $eloquentFromQuery;
            $parameter = ($read || ($connection && in_array($method, self::SQL_WRITES, true))) ? 'query' : (self::SQL_FRAGMENTS[$method] ?? null);
            if ($parameter !== null) {
                $argument = $this->targetArgument($node, $parameter);
                $sql = $argument === null ? null : $this->constantSqlTemplate($argument->value, $scope);
                if ($sql === null) {
                    return [RuleErrorBuilder::message('Raw SQL '.$method.'() must use a statically known template; pass values as bindings.')->identifier('architecture.rawSql')->build()];
                }
                if (($connection || $eloquentFromQuery) && SqlSafety::isSchemaMutation($sql)) {
                    return [RuleErrorBuilder::message('Raw SQL schema mutations belong in migrations, not runtime or auxiliary database files.')->identifier('architecture.schemaMutation')->build()];
                }
                if (isset(self::SQL_FRAGMENTS[$method]) && (! SqlSafety::isSafeRawFragment($sql) || ($method === 'raw' && ! $this->isTrustedRawReceiver($type)))) {
                    return [RuleErrorBuilder::message('Raw SQL '.$method.'() must use a trusted, safe SQL fragment.')->identifier('architecture.rawSql')->build()];
                }
                if ($read && ! SqlSafety::isProvablyReadOnly($sql)) {
                    return [RuleErrorBuilder::message('Do not disguise a SQL mutation as a read operation. Use a provable owned write instead.')->identifier('architecture.writeOwner')->build()];
                }
            }
        }

        $transaction = in_array($method, self::TRANSACTION_METHODS, true) && $connection;
        $schema = in_array($method, self::SCHEMA_METHODS, true) && $schemaReceiver;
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
                if (! preg_match('~^(Features/[^/]+/)?Actions/~', $local) && ! $this->nativeLifecycleTransaction($node, $scope, $catalog)) {
                    return [RuleErrorBuilder::message('Database transaction boundaries belong in Actions. Only an explicitly declared, same-model native lifecycle transaction also qualifies.')->identifier('architecture.transactionOwner')->build()];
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

        $database = in_array($method, self::DB_METHODS, true) && $dbReceiver;
        $store = in_array($method, self::STORE_METHODS, true) && $storeReceiver;
        if (! $database && ! $store) {
            return [];
        }

        $resources = $nativeLifecycle === null
            ? $this->resolveWriteResources($node, $method, $type, $database, $store, $connection, $scope)
            : $this->inferModelResources($nativeLifecycle);
        sort($resources, SORT_STRING);

        $class = $scope->getClassReflection()?->getName() ?? '';
        foreach ($this->catalogs->catalogs as $catalog) {
            $path = $catalog->source['path'].'/';
            if (! str_starts_with($relative, $path)) {
                continue;
            }
            $local = substr($relative, strlen($path));
            $feature = $catalog->feature($local);
            foreach ($resources as $resource) {
                foreach ($this->catalogs->resourcesForPath($resource, $relative) as $domain => $owner) {
                    if ($owner !== null && $owner['path'] !== $catalog->source['path']) {
                        return [RuleErrorBuilder::message('Durable resource '.$resource.' belongs to '.$owner['feature'].'. Delegate through its public API. Caller: '.($class === '' ? '<none>' : $class).'. '.$this->describeOwners([$resource], $relative).' Domain: '.$domain.'.')->identifier('architecture.writeOwner')->build()];
                    }
                }
            }
            if ($resources !== [] && ! $catalog->modular() && $feature === null && preg_match('~^(Actions|Persistence|Drivers)/~', $local)) {
                return [];
            }
            $declared = $catalog->writers[$class] ?? [];
            if (isset($catalog->nativeLifecycleWriters[$class]) && $nativeLifecycle === null) {
                return [RuleErrorBuilder::message('Declared model lifecycle writers may only invoke matching native parent save/delete lifecycle methods. Delegate other durable writes to owning Actions or Persistence classes.')->identifier('architecture.writeOwner')->build()];
            }
            $unowned = array_values(array_diff($resources, $declared));
            if ($resources !== [] && $unowned === []) {
                return [];
            }

            $message = 'Unregistered durable mutation'.($resources === [] ? ' of an unresolved resource' : ' of '.implode(', ', $unowned)).'. Use a provable resource target in a declared owning Action or Persistence class.';
            if ($unowned !== []) {
                $message .= ' Caller: '.($class === '' ? '<none>' : $class).'. '.$this->describeOwners($unowned, $relative);
                foreach ($unowned as $resource) {
                    $owner = $catalog->owners[$resource] ?? null;
                    if ($owner !== null && $owner !== $feature) {
                        $message .= ' Delegate '.$resource.' through the owning feature public API.';
                    }
                }
            }

            return [RuleErrorBuilder::message($message)->identifier('architecture.writeOwner')->build()];
        }

        if (preg_match('~^(?:packages/[^/]+/)?database/~', $auxiliary) === 1) {
            return [RuleErrorBuilder::message('Auxiliary database files must delegate durable mutations to their owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }
        if (preg_match('~^(?:packages/[^/]+/)?(?:routes|config|bootstrap)/~', $auxiliary) === 1) {
            return [RuleErrorBuilder::message('Durable mutations are not permitted in root route, configuration or bootstrap files. Delegate to the owning action.')->identifier('architecture.writeOwner')->build()];
        }

        return [];
    }

    /** @param list<string> $resources */
    private function describeOwners(array $resources, string $relative): string
    {
        sort($resources, SORT_STRING);
        $descriptions = [];
        foreach ($resources as $resource) {
            $owners = $this->catalogs->resourcesForPath($resource, $relative);
            foreach ($owners === [] ? ['unscoped' => null] : $owners as $domain => $owner) {
                if ($owner === null) {
                    $descriptions[] = $resource.': no declared owner. Domain: '.$domain.'.';

                    continue;
                }
                $descriptions[] = $resource.': owner '.$owner['feature'].'; authorized writers: '.implode(', ', $owner['writers']).'. Manifest: '.$owner['manifest'].'. Domain: '.$domain.'.';
            }
        }

        return implode(' ', $descriptions);
    }

    private function isExemptMigration(string $relative, string $auxiliary, Scope $scope): bool
    {
        $inMigrationPath = preg_match('~^(?:packages/[^/]+/)?database/migrations/~', $auxiliary) === 1;
        if (! $inMigrationPath) {
            foreach ($this->catalogs->catalogs as $catalog) {
                if (str_starts_with($relative, $catalog->source['path'].'/')) {
                    $local = substr($relative, strlen($catalog->source['path']) + 1);
                    if (preg_match('~^(?:Features/[^/]+/)?Database/Migrations/~', $local) === 1) {
                        $inMigrationPath = true;
                    }
                    break;
                }
            }
        }

        return $inMigrationPath && $scope->isInClass() && $scope->getClassReflection()->isSubclassOf(Migration::class);
    }

    private function isInRuntime(string $relative, string $auxiliary): bool
    {
        if (preg_match('~^(?:packages/[^/]+/)?(?:routes|config|bootstrap|database)/~', $auxiliary) === 1) {
            return true;
        }

        return array_any($this->catalogs->catalogs, fn ($catalog) => str_starts_with($relative, $catalog->source['path'].'/'));
    }

    /** @return list<IdentifierRuleError> */
    private function checkNewExpression(Node\Expr\New_ $node, Scope $scope, bool $inRuntime): array
    {
        if (! $inRuntime) {
            return [];
        }
        if (! $this->mayBeSqlExpression($node, $scope)) {
            return [];
        }
        $value = $this->newExpressionTemplate($node, $scope);
        if ($value === null || ! SqlSafety::isSafeRawFragment($value)) {
            return [RuleErrorBuilder::message('Raw SQL Expression must use a statically known template; pass values as bindings.')->identifier('architecture.rawSql')->build()];
        }

        return [];
    }

    /** @return list<IdentifierRuleError> */
    private function checkDynamicFunctionCallable(Node\Expr\FuncCall $node, Scope $scope, bool $inRuntime): array
    {
        if (! $inRuntime) {
            return [];
        }
        if ($node->name instanceof Node\Name) {
            if (! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                return [];
            }
            $functions = [strtolower(ltrim($this->reflectionProvider->getFunction($node->name, $scope)->getName(), '\\'))];
        } else {
            $errors = $this->checkCallableTarget($node->name, $scope);
            if ($errors !== []) {
                return $errors;
            }
            $functions = array_map(static fn ($name): string => strtolower(ltrim($name->getValue(), '\\')), $scope->getType($node->name)->getConstantStrings());
        }
        foreach ($functions as $function) {
            $position = self::FUNCTION_CALLBACK_POSITIONS[$function] ?? null;
            if ($position === null) {
                continue;
            }
            $argument = $this->targetArgumentFromArgs($node->args, 'callback', $position, allowExplicitUnpack: true);
            if ($argument !== null) {
                $errors = $this->checkCallableTarget($argument->value, $scope);
                if ($errors !== []) {
                    return $errors;
                }
            }
        }

        return [];
    }

    /** @return list<IdentifierRuleError> */
    private function checkCallableTarget(Node\Expr $expr, Scope $scope): array
    {
        if ($this->isSensitiveCallableType($scope->getType($expr))) {
            return [RuleErrorBuilder::message('Do not invoke or capture durable mutation or raw SQL methods through dynamic callables. Invoke the method explicitly in its owning Action or Persistence class.')->identifier('architecture.writeOwner')->build()];
        }

        return [];
    }

    private function isSensitiveCallableType(Type $type): bool
    {
        if ($type instanceof UnionType) {
            return array_any($type->getTypes(), $this->isSensitiveCallableType(...));
        }
        $receiverKey = new ConstantIntegerType(0);
        $methodKey = new ConstantIntegerType(1);
        foreach ($type->getConstantArrays() as $array) {
            if ($array->hasOffsetValueType($receiverKey)->no() || $array->hasOffsetValueType($methodKey)->no()) {
                continue;
            }
            foreach ($array->getKeyTypes() as $index => $key) {
                if (! $receiverKey->equals($key) && ! $methodKey->equals($key) && ! $array->isOptionalKey($index)) {
                    continue 2;
                }
            }
            $method = $array->getOffsetValueType($methodKey);
            $names = $method->getConstantStrings();
            foreach ($this->callableReceiverTypes($array->getOffsetValueType($receiverKey)) as $receiver) {
                foreach ($names as $name) {
                    if ($this->isSensitiveCallableTarget($receiver, strtolower($name->getValue()))) {
                        return true;
                    }
                }
                if ($this->isDurableReceiver($receiver) && ($names === [] || ! TypeCombinator::union(...$names)->isSuperTypeOf($method)->yes())) {
                    return true;
                }
            }
        }
        foreach ($type->getConstantStrings() as $constant) {
            $literal = $constant->getValue();
            if (! str_contains($literal, '::')) {
                continue;
            }
            [$class, $method] = explode('::', $literal, 2);
            $class = ltrim($class, '\\');
            if ($class !== '' && $method !== '' && $this->isSensitiveCallableTarget(new ObjectType($class), strtolower($method))) {
                return true;
            }
        }

        return false;
    }

    private function isSensitiveCallableTarget(Type $receiver, string $method): bool
    {
        return $this->isConnectionRetargeting($method, $receiver)
            || ($this->isDurableReceiver($receiver) && $this->isSensitiveCallableMethod($method, $receiver));
    }

    /** @return list<Type> */
    private function callableReceiverTypes(Type $type): array
    {
        if ($type instanceof UnionType) {
            return array_merge(...array_map($this->callableReceiverTypes(...), $type->getTypes()));
        }
        if ($type->isObject()->no() && $type->isString()->no()) {
            return [];
        }
        $class = $this->constantString($type);
        if ($class !== null) {
            return [new ObjectType(ltrim($class, '\\'))];
        }

        return [$type->isClassString()->yes() ? $type->getObjectTypeOrClassStringObjectType() : $type];
    }

    private function isConnectionRetargeting(string $method, Type $type): bool
    {
        return in_array($method, self::CONNECTION_RETARGETING_METHODS, true)
            && ($type->getObjectClassNames() === [] || $this->isA($type, [...self::DB_RECEIVERS, Grammar::class]));
    }

    private function isDurableReceiver(Type $type): bool
    {
        return $this->isA($type, [...self::DB_RECEIVERS, ...self::STORE_RECEIVERS, ...self::SCHEMA_RECEIVERS, ...self::PDO_RECEIVERS, Grammar::class]);
    }

    private function isSensitiveCallableMethod(string $method, Type $type): bool
    {
        return ($this->isA($type, self::DB_RECEIVERS) && (in_array($method, self::DB_METHODS, true) || isset(self::SQL_FRAGMENTS[$method])))
            || ($this->isA($type, self::STORE_RECEIVERS) && in_array($method, self::STORE_METHODS, true))
            || ($this->isA($type, self::SCHEMA_RECEIVERS) && in_array($method, self::SCHEMA_METHODS, true))
            || ($this->isA($type, self::PDO_RECEIVERS) && in_array($method, self::NATIVE_PDO_METHODS, true))
            || ($this->isA($type, [Model::class, EloquentBuilder::class, Relation::class]) && ($method === 'fromquery' || in_array($method, [...self::RETARGETING_METHODS, 'when', 'unless', 'tap', 'pipe'], true)))
            || ($this->isA($type, self::CONNECTION_RECEIVERS) && in_array($method, [...self::SQL_READS, ...self::TRANSACTION_METHODS], true));
    }

    /** @return list<string> */
    private function resolveWriteResources(
        Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        string $method,
        Type $type,
        bool $database,
        bool $store,
        bool $connection,
        Scope $scope,
    ): array {
        if ($store && in_array($method, self::FAIL_CLOSED_STORE_METHODS, true)) {
            return [];
        }
        if ($database && ($connection || in_array($method, self::FAIL_CLOSED_DB_METHODS, true))) {
            return [];
        }
        if ($database && $this->isA($type, [BelongsToMany::class]) && in_array($method, self::BELONGS_TO_MANY_PIVOT_WRITES, true)) {
            return [];
        }
        if ($store && in_array($method, ['copytodisk', 'movetodisk'], true)) {
            $diskArg = $this->targetArgument($node, 'disk');
            if ($diskArg === null) {
                return [];
            }
            $destination = $this->storeNameFromExpr($diskArg->value, $scope);
            if ($destination === null) {
                return [];
            }
            if ($method === 'copytodisk') {
                return [$destination];
            }
            $source = $this->resource($node, false, $scope);
            if ($source === null || $source === '') {
                return [];
            }

            return array_values(array_unique([$source, $destination]));
        }

        $resource = $this->resource($node, $database, $scope);
        $ambiguous = $resource === '';
        $resources = $ambiguous || $resource === null ? [] : [$resource];
        if ($database && ! $ambiguous && $resources === []) {
            $resources = $this->inferModelResources($type);
        }

        return $resources;
    }

    private function storeNameFromExpr(Node\Expr $expr, Scope $scope): ?string
    {
        $name = $this->constantString($scope->getType($expr));
        if ($name !== null && preg_match('/^[A-Za-z0-9_.:-]+$/D', $name) === 1) {
            return 'store:'.$name;
        }
        $resolved = $this->resource($expr, false, $scope);

        return $resolved !== null && $resolved !== '' ? $resolved : null;
    }

    /** @return list<string> */
    private function inferModelResources(Type $type): array
    {
        $clean = TypeCombinator::removeNull($type);
        $arms = $clean instanceof UnionType ? $clean->getTypes() : [$clean];
        $all = [];
        foreach ($arms as $arm) {
            $models = $this->extractArmModels($arm);
            if ($models === null || $models === []) {
                return [];
            }
            foreach ($models as $model) {
                if (! $this->isA(new ObjectType($model), [Model::class])) {
                    return [];
                }
                $tables = $this->modelTables($model);
                if ($tables === []) {
                    return [];
                }
                array_push($all, ...$tables);
            }
        }

        return $all === [] ? [] : array_values(array_unique($all));
    }

    /** @return list<string>|null */
    private function extractArmModels(Type $arm): ?array
    {
        $classes = $arm->getObjectClassNames();
        if ($classes === []) {
            return null;
        }
        $models = [];
        foreach ($classes as $class) {
            $object = new ObjectType($class);
            if ($this->isA($object, [Model::class])) {
                $models[] = $class;

                continue;
            }
            if ($this->isA($object, [EloquentBuilder::class])) {
                $inner = TypeCombinator::removeNull($arm->getTemplateType(EloquentBuilder::class, 'TModel'));
                $innerClasses = $inner->getObjectClassNames();
                if ($innerClasses === []) {
                    return null;
                }
                array_push($models, ...$innerClasses);

                continue;
            }
            if ($this->isA($object, [Relation::class])) {
                $inner = TypeCombinator::removeNull($arm->getTemplateType(Relation::class, 'TRelatedModel'));
                $innerClasses = $inner->getObjectClassNames();
                if ($innerClasses === []) {
                    return null;
                }
                array_push($models, ...$innerClasses);

                continue;
            }
            if ($this->isA($object, [Factory::class])) {
                $inner = TypeCombinator::removeNull($arm->getTemplateType(Factory::class, 'TModel'));
                $innerClasses = $inner->getObjectClassNames();
                if ($innerClasses === []) {
                    return null;
                }
                array_push($models, ...$innerClasses);

                continue;
            }

            return null;
        }

        return array_values(array_unique($models));
    }

    private function nativeLifecycleClass(Scope $scope): ?ClassReflection
    {
        $class = $scope->getClassReflection();
        if ($scope->isInTrait() || $class === null || ! $class->isFinal() || $class->getParentClass()?->getName() !== Model::class || ! array_any($this->catalogs->catalogs, static fn (Catalog $catalog): bool => isset($catalog->nativeLifecycleWriters[$class->getName()]))) {
            return null;
        }
        $file = $class->getFileName();
        $source = realpath($scope->getFile());

        return $file !== null && $source !== false && realpath($file) === $source ? $class : null;
    }

    private function usesNativeConnection(ClassReflection $class): bool
    {
        return array_all(['getConnection', 'resolveConnection'], static fn (string $method): bool => $class->hasNativeMethod($method) && $class->getNativeMethod($method)->getDeclaringClass()->getName() === Model::class);
    }

    private function nativeLifecycleReceiver(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope, ?string $method): ?ObjectType
    {
        if (! $node instanceof Node\Expr\StaticCall || $method === null || ! in_array($method, NativeLifecycle::METHODS, true) || ! NativeLifecycle::isParentCall($node, $method)) {
            return null;
        }
        $class = $this->nativeLifecycleClass($scope);
        if ($class === null) {
            return null;
        }
        if ($scope->isInAnonymousFunction()) {
            if (! $this->usesNativeConnection($class) || ! NativeLifecycle::inTransactionCallback($this->parser, $scope->getFile(), $node, $method, $class->getName())) {
                return null;
            }
        } else {
            $function = $scope->getFunction();
            if (! $function instanceof MethodReflection || $function->isStatic() || strtolower($function->getName()) !== $method) {
                return null;
            }
        }

        return new ObjectType($class->getName());
    }

    private function nativeLifecycleTransaction(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope, Catalog $catalog): bool
    {
        $class = $this->nativeLifecycleClass($scope);
        $function = $scope->getFunction();
        if (! $node instanceof Node\Expr\MethodCall || $scope->isInAnonymousFunction() || $class === null || ! isset($catalog->nativeLifecycleWriters[$class->getName()]) || ! $this->usesNativeConnection($class) || ! $function instanceof MethodReflection || $function->isStatic() || ! NativeLifecycle::isTransaction($node, strtolower($function->getName()))) {
            return false;
        }
        $tables = $this->modelTables($class->getName());

        return $tables !== [] && array_diff($tables, $catalog->writers[$class->getName()] ?? []) === [];
    }

    private function receiverType(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): Type
    {
        if (! $node instanceof Node\Expr\StaticCall) {
            return $scope->getType($node->var);
        }
        if ($node->class instanceof Node\Name) {
            return new ObjectType($scope->resolveName($node->class));
        }

        return $scope->getType($node->class)->getObjectTypeOrClassStringObjectType();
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

    private function mayBeSqlExpression(Node\Expr\New_ $node, Scope $scope): bool
    {
        if ($node->class instanceof Node\Name && ! in_array($node->class->toLowerString(), ['static', 'self', 'parent'], true)) {
            return $this->isA(new ObjectType($scope->resolveName($node->class)), [ExpressionContract::class]);
        }
        if ($this->isA($scope->getType($node), [ExpressionContract::class])) {
            return true;
        }
        if ($node->class instanceof Node\Stmt\Class_) {
            return array_any(array_filter([$node->class->extends, ...$node->class->implements]), fn (Node\Name $name): bool => $this->isA(new ObjectType($scope->resolveName($name)), [ExpressionContract::class]));
        }

        return $node->class instanceof Node\Expr && $this->isA($scope->getType($node->class)->getObjectTypeOrClassStringObjectType(), [ExpressionContract::class]);
    }

    private function newExpressionTemplate(Node\Expr\New_ $node, Scope $scope): ?string
    {
        if (! $this->mayBeSqlExpression($node, $scope) || ! $node->class instanceof Node\Name || strcasecmp($scope->resolveName($node->class), Expression::class) !== 0) {
            return null;
        }
        $argument = $this->targetArgumentFromArgs($node->args, 'value');

        return $argument === null ? null : $this->constantString($scope->getType($argument->value));
    }

    private function isTrustedRawReceiver(Type $type): bool
    {
        $classes = $type->getObjectClassNames();

        return $classes !== [] && array_all($classes, function (string $class): bool {
            if (in_array($class, [DB::class, DatabaseManager::class, CapsuleManager::class], true)) {
                return true;
            }
            if (! $this->reflectionProvider->hasClass($class)) {
                return false;
            }
            $reflection = $this->reflectionProvider->getClass($class);

            return $reflection->hasNativeMethod('raw') && $reflection->getNativeMethod('raw')->getDeclaringClass()->getName() === Connection::class;
        });
    }

    private function constantSqlTemplate(Node\Expr $expr, Scope $scope): ?string
    {
        $direct = $this->constantString($scope->getType($expr));
        if ($direct !== null) {
            return $direct;
        }
        if ($expr instanceof Node\Expr\New_) {
            return $this->newExpressionTemplate($expr, $scope);
        }
        if (($expr instanceof Node\Expr\StaticCall || $expr instanceof Node\Expr\MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall)
            && ! $expr->isFirstClassCallable()
            && $this->methodName($expr, $scope) === 'raw'
            && $this->isTrustedRawReceiver($this->receiverType($expr, $scope))) {
            $argument = $this->targetArgument($expr, 'value');

            return $argument === null ? null : $this->constantString($scope->getType($argument->value));
        }

        return null;
    }

    private function resource(Node\Expr $node, bool $database, Scope $scope): ?string
    {
        $step = 0;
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
            if ($step > 0) {
                if ($database && in_array($method, ['when', 'unless'], true)) {
                    if (! $this->safeConditionalCall($node, $scope)) {
                        return '';
                    }
                } elseif ($database && in_array($method, ['tap', 'pipe'], true)) {
                    if (! $this->safeSingleCallbackCall($node, $scope)) {
                        return '';
                    }
                } elseif ($database && in_array($method, ['newquery', 'getconnection', 'getquery', 'getbasequery', 'tobase', 'setquery', 'setmodel', 'settable', 'settouchedrelations', 'withglobalscope', 'has', 'hasattached', 'for', 'aftercreating', 'aftermaking'], true)) {
                    return '';
                } elseif (! $database && in_array($method, ['tap', 'pipe', 'getstore', 'getdisk'], true)) {
                    return '';
                } elseif ($database && in_array($method, self::DB_METHODS, true)) {
                    return '';
                } elseif ($database && $this->isA($this->receiverType($node, $scope), self::CONNECTION_RECEIVERS)) {
                    return null;
                } elseif (! $database && $this->isA($this->receiverType($node, $scope), [CacheManager::class, FilesystemManager::class, RedisManager::class, Cache::class, Storage::class, Redis::class])) {
                    return null;
                }
            }
            if ($node instanceof Node\Expr\StaticCall) {
                break;
            }
            $node = $node->var;
            $step++;
        }

        return null;
    }

    private function safeConditionalCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        $receiver = $this->receiverType($node, $scope);
        if (count($node->args) < 2) {
            return false;
        }
        $valueArg = $this->namedOrPositionalArg($node->args, 'value', 0);
        $callbackArg = $this->namedOrPositionalArg($node->args, 'callback', 1);
        $defaultArg = $this->namedOrPositionalArg($node->args, 'default', 2);
        if ($valueArg === null || $callbackArg === null) {
            return false;
        }
        foreach ($node->args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                return false;
            }
        }
        if ($valueArg->value instanceof Node\Expr\Closure || $valueArg->value instanceof Node\Expr\ArrowFunction) {
            if (! $this->safeBuilderCallback($valueArg->value, true, $receiver)) {
                return false;
            }
        } elseif (! new ObjectType(Closure::class)->isSuperTypeOf($scope->getType($valueArg->value))->no()) {
            return false;
        }

        if (! $callbackArg->value instanceof Node\Expr\Closure && ! $callbackArg->value instanceof Node\Expr\ArrowFunction) {
            return false;
        }
        if (! $this->safeBuilderCallback($callbackArg->value, false, $receiver)) {
            return false;
        }

        if ($defaultArg !== null) {
            $defaultExpr = $defaultArg->value;
            $isNullLiteral = $defaultExpr instanceof Node\Expr\ConstFetch && strtolower($defaultExpr->name->toString()) === 'null';
            if (! $isNullLiteral) {
                if (! $defaultExpr instanceof Node\Expr\Closure && ! $defaultExpr instanceof Node\Expr\ArrowFunction) {
                    return false;
                }
                if (! $this->safeBuilderCallback($defaultExpr, false, $receiver)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function safeSingleCallbackCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        if (count($node->args) !== 1) {
            return false;
        }
        $arg = $node->args[0];
        if (! $arg instanceof Node\Arg || $arg->unpack) {
            return false;
        }
        if ($arg->name !== null && $arg->name->toString() !== 'callback') {
            return false;
        }
        if (! $arg->value instanceof Node\Expr\Closure && ! $arg->value instanceof Node\Expr\ArrowFunction) {
            return false;
        }

        return $this->safeBuilderCallback($arg->value, false, $this->receiverType($node, $scope));
    }

    private function safeBuilderCallback(Node\Expr\Closure|Node\Expr\ArrowFunction $fn, bool $isCondition, Type $receiver): bool
    {
        $builderVar = null;
        if (isset($fn->params[0])) {
            if ($fn->params[0]->byRef || $fn->params[0]->variadic || ! $fn->params[0]->var instanceof Node\Expr\Variable || ! is_string($fn->params[0]->var->name)) {
                return false;
            }
            $builderVar = $fn->params[0]->var->name;
        }
        if ($fn instanceof Node\Expr\Closure && $builderVar !== null) {
            foreach ($fn->uses as $use) {
                if ($use->var->name === $builderVar) {
                    return false;
                }
            }
        }
        foreach ($fn->params as $index => $param) {
            if ($index > 0 && $param->default !== null && $this->nodeMayReferenceBuilder($param->default, $builderVar)) {
                return false;
            }
            if ($index > 0 && $builderVar !== null && $param->var instanceof Node\Expr\Variable && $param->var->name === $builderVar) {
                return false;
            }
        }

        if ($fn instanceof Node\Expr\ArrowFunction) {
            return $this->isSafeReturnExpr($fn->expr, $builderVar, $isCondition, $receiver);
        }

        return $this->areSafeBuilderStatements($fn->stmts, $builderVar, $isCondition, $receiver);
    }

    /** @param array<Node\Stmt> $stmts */
    private function areSafeBuilderStatements(array $stmts, ?string $builderVar, bool $isCondition, Type $receiver): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Nop) {
                continue;
            }
            if ($stmt instanceof Node\Stmt\Expression) {
                if (($builderVar !== null && $this->isSafeBuilderChain($stmt->expr, $builderVar, $receiver)) || ! $this->nodeMayReferenceBuilder($stmt->expr, $builderVar)) {
                    continue;
                }

                return false;
            }
            if ($stmt instanceof Node\Stmt\Return_) {
                if (! $this->isSafeReturnExpr($stmt->expr, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\If_) {
                if ($this->nodeMayReferenceBuilder($stmt->cond, $builderVar) || ! $this->areSafeBuilderStatements($stmt->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }
                foreach ($stmt->elseifs as $elseif) {
                    if ($this->nodeMayReferenceBuilder($elseif->cond, $builderVar) || ! $this->areSafeBuilderStatements($elseif->stmts, $builderVar, $isCondition, $receiver)) {
                        return false;
                    }
                }
                if ($stmt->else !== null && ! $this->areSafeBuilderStatements($stmt->else->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\Switch_) {
                if ($this->nodeMayReferenceBuilder($stmt->cond, $builderVar)) {
                    return false;
                }
                foreach ($stmt->cases as $case) {
                    if (($case->cond !== null && $this->nodeMayReferenceBuilder($case->cond, $builderVar)) || ! $this->areSafeBuilderStatements($case->stmts, $builderVar, $isCondition, $receiver)) {
                        return false;
                    }
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\Foreach_) {
                if ($this->nodeMayReferenceBuilder([$stmt->expr, $stmt->keyVar, $stmt->valueVar], $builderVar) || ! $this->areSafeBuilderStatements($stmt->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\For_) {
                if ($this->nodeMayReferenceBuilder([$stmt->init, $stmt->cond, $stmt->loop], $builderVar) || ! $this->areSafeBuilderStatements($stmt->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\While_ || $stmt instanceof Node\Stmt\Do_) {
                if ($this->nodeMayReferenceBuilder($stmt->cond, $builderVar) || ! $this->areSafeBuilderStatements($stmt->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\TryCatch) {
                if (! $this->areSafeBuilderStatements($stmt->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }
                foreach ($stmt->catches as $catch) {
                    if (($catch->var !== null && (! is_string($catch->var->name) || ($builderVar !== null && $catch->var->name === $builderVar))) || ! $this->areSafeBuilderStatements($catch->stmts, $builderVar, $isCondition, $receiver)) {
                        return false;
                    }
                }
                if ($stmt->finally !== null && ! $this->areSafeBuilderStatements($stmt->finally->stmts, $builderVar, $isCondition, $receiver)) {
                    return false;
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\Break_ || $stmt instanceof Node\Stmt\Continue_) {
                if ($stmt->num !== null && $this->nodeMayReferenceBuilder($stmt->num, $builderVar)) {
                    return false;
                }

                continue;
            }

            return false;
        }

        return true;
    }

    private function nodeMayReferenceBuilder(mixed $node, ?string $builderVar): bool
    {
        if ($node === null || is_scalar($node)) {
            return false;
        }
        if (is_array($node)) {
            return array_any($node, fn (mixed $item): bool => $this->nodeMayReferenceBuilder($item, $builderVar));
        }
        if (! $node instanceof Node || $node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\Function_) {
            return false;
        }
        if ($node instanceof Node\Expr\Variable) {
            return ! is_string($node->name) || ($builderVar !== null && $node->name === $builderVar);
        }
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && count($node->name->getParts()) === 1 && in_array($node->name->toLowerString(), ['func_get_arg', 'func_get_args', 'get_defined_vars', 'compact', 'extract'], true)) {
            return true;
        }
        if ($node instanceof Node\Expr\Eval_) {
            return true;
        }
        if ($node instanceof Node\Expr\Closure) {
            return array_any($node->uses, fn ($use) => ! is_string($use->var->name) || ($builderVar !== null && $use->var->name === $builderVar));
        }
        if ($node instanceof Node\Expr\ArrowFunction) {
            foreach ($node->params as $param) {
                if ($param->default !== null && $this->nodeMayReferenceBuilder($param->default, $builderVar)) {
                    return true;
                }
            }
            if ($builderVar !== null) {
                foreach ($node->params as $param) {
                    if ($param->var instanceof Node\Expr\Variable && $param->var->name === $builderVar) {
                        return false;
                    }
                }
            }

            return $this->nodeMayReferenceBuilder($node->expr, $builderVar);
        }

        return array_any($node->getSubNodeNames(), fn ($name) => $this->nodeMayReferenceBuilder($node->{$name}, $builderVar));
    }

    private function isSafeBuilderChain(Node\Expr $expr, string $builderVar, Type $receiver): bool
    {
        $methods = [];
        $current = $expr;
        while ($current instanceof Node\Expr\MethodCall || $current instanceof Node\Expr\NullsafeMethodCall) {
            if (! $current->name instanceof Node\Identifier || $current->isFirstClassCallable()) {
                return false;
            }
            $methods[] = strtolower($current->name->toString());
            foreach ($current->args as $arg) {
                if (! $arg instanceof Node\Arg || $this->nodeMayReferenceBuilder($arg->value, $builderVar)) {
                    return false;
                }
            }
            $current = $current->var;
        }

        if ($methods === [] || ! $current instanceof Node\Expr\Variable || $current->name !== $builderVar) {
            return false;
        }

        return array_all($methods, fn (string $method): bool => $this->isTargetPreservingMethod($method, $receiver));
    }

    private function isSafeReturnExpr(?Node\Expr $expr, ?string $builderVar, bool $isCondition, Type $receiver): bool
    {
        if ($expr === null) {
            return true;
        }
        if ($isCondition) {
            return ! $this->nodeMayReferenceBuilder($expr, $builderVar) || ($builderVar !== null && $this->isSafeBuilderChain($expr, $builderVar, $receiver));
        }
        if ($expr instanceof Node\Expr\ConstFetch && strtolower($expr->name->toString()) === 'null') {
            return true;
        }
        if ($builderVar !== null && $expr instanceof Node\Expr\Variable && $expr->name === $builderVar) {
            return true;
        }

        return $builderVar !== null && $this->isSafeBuilderChain($expr, $builderVar, $receiver);
    }

    private function isTargetPreservingMethod(string $method, Type $receiver): bool
    {
        if (! in_array($method, [
            'where', 'orwhere', 'wherein', 'orwherein', 'wherenotin', 'orwherenotin',
            'wherenull', 'orwherenull', 'wherenotnull', 'orwherenotnull',
            'wherebetween', 'orwherebetween', 'wherenotbetween', 'orwherenotbetween',
            'wherebetweencolumns', 'orwherebetweencolumns', 'wherenotbetweencolumns', 'orwherenotbetweencolumns',
            'wherecolumn', 'orwherecolumn', 'wheredate', 'orwheredate', 'wheretime', 'orwheretime',
            'whereday', 'orwhereday', 'wheremonth', 'orwheremonth', 'whereyear', 'orwhereyear',
            'whereintegerinraw', 'orwhereintegerinraw', 'whereintegernotinraw', 'orwhereintegernotinraw',
            'wherejsoncontains', 'orwherejsoncontains', 'wherejsondoesntcontain', 'orwherejsondoesntcontain',
            'wherejsoncontainskey', 'orwherejsoncontainskey', 'wherejsondoesntcontainkey', 'orwherejsondoesntcontainkey',
            'wherejsonlength', 'orwherejsonlength', 'wherelike', 'orwherelike', 'wherenotlike', 'orwherenotlike',
            'whereexists', 'orwhereexists', 'wherenotexists', 'orwherenotexists', 'whereraw', 'orwhereraw',
            'wherehas', 'orwherehas', 'wheredoesnthave', 'orwheredoesnthave',
            'wherehasmorph', 'orwherehasmorph', 'wheredoesnthavemorph', 'orwheredoesnthavemorph',
            'whererelation', 'orwhererelation', 'wherebelongsto', 'orwherebelongsto',
            'wherekey', 'wherekeynot', 'whereany', 'orwhereany', 'whereall', 'orwhereall', 'wherenone', 'orwherenone',
            'having', 'orhaving', 'havingraw', 'orhavingraw', 'havingbetween', 'havingnull', 'orhavingnull',
            'havingnotnull', 'orhavingnotnull', 'orderby', 'orderbydesc', 'orderbyraw', 'groupby', 'groupbyraw',
            ...self::CONDITION_SAFE_METHODS,
        ], true)) {
            return false;
        }
        $clean = TypeCombinator::removeNull($receiver);
        $arms = $clean instanceof UnionType ? $clean->getTypes() : [$clean];

        return array_all($arms, fn (Type $arm): bool => $this->isVerifiedBuilderMethod($method, $arm));
    }

    private function isVerifiedBuilderMethod(string $method, Type $receiver): bool
    {
        $classes = $receiver->getObjectClassNames();
        if ($classes === []) {
            return false;
        }
        foreach ($classes as $class) {
            if (! $this->reflectionProvider->hasClass($class)) {
                return false;
            }
            $reflection = $this->reflectionProvider->getClass($class);
            $isModel = $this->isA(new ObjectType($class), [Model::class]);
            $isEloquent = $this->isA(new ObjectType($class), [EloquentBuilder::class]);
            $isRelation = $this->isA(new ObjectType($class), [Relation::class]);
            if ($isModel) {
                if (! $reflection->hasNativeMethod('newEloquentBuilder')
                    || $reflection->getNativeMethod('newEloquentBuilder')->getDeclaringClass()->getName() !== Model::class
                    || ! $reflection->hasNativeMethod('newBaseQueryBuilder')
                    || $reflection->getNativeMethod('newBaseQueryBuilder')->getDeclaringClass()->getName() !== Model::class) {
                    return false;
                }
                $reflection = $this->reflectionProvider->getClass(EloquentBuilder::class);
                $isEloquent = true;
            }
            if ($reflection->hasNativeMethod($method)) {
                $owner = $reflection->getNativeMethod($method)->getDeclaringClass()->getName();
                if (in_array($owner, [QueryBuilder::class, EloquentBuilder::class, Relation::class], true)) {
                    continue;
                }

                return false;
            }
            if (! $isEloquent && ! $isRelation) {
                return false;
            }
            $expected = $isRelation ? Relation::class : EloquentBuilder::class;
            if (! $reflection->hasNativeMethod('__call') || $reflection->getNativeMethod('__call')->getDeclaringClass()->getName() !== $expected) {
                return false;
            }
            $forward = $isRelation ? 'forwardDecoratedCallTo' : 'forwardCallTo';
            if (! $reflection->hasNativeMethod($forward) || ! in_array($reflection->getNativeMethod($forward)->getDeclaringClass()->getName(), [$expected, ForwardsCalls::class], true)) {
                return false;
            }
            if ($isRelation && $reflection->hasNativeMethod('getQuery') && $reflection->getNativeMethod('getQuery')->getDeclaringClass()->getName() !== Relation::class) {
                return false;
            }
            $query = $this->reflectionProvider->getClass(QueryBuilder::class);
            $eloquent = $this->reflectionProvider->getClass(EloquentBuilder::class);
            if (! $query->hasNativeMethod($method) || $query->getNativeMethod($method)->getDeclaringClass()->getName() !== QueryBuilder::class) {
                if (! $isRelation || ! $eloquent->hasNativeMethod($method) || $eloquent->getNativeMethod($method)->getDeclaringClass()->getName() !== EloquentBuilder::class) {
                    return false;
                }
            }
            $models = $this->extractArmModels($receiver);
            if ($models === null || $models === []) {
                return false;
            }
            foreach ($models as $model) {
                if (! $this->reflectionProvider->hasClass($model)) {
                    return false;
                }
                $modelReflection = $this->reflectionProvider->getClass($model);
                if ($modelReflection->hasNativeMethod('scope'.$method) || $modelReflection->hasNativeMethod($method)) {
                    return false;
                }
                if (! $modelReflection->hasNativeMethod('newBaseQueryBuilder') || $modelReflection->getNativeMethod('newBaseQueryBuilder')->getDeclaringClass()->getName() !== Model::class) {
                    return false;
                }
            }
            $macros = $this->builderMacros ??= BuilderMacroInventory::names(new Project($this->projectRoot));
            if (isset($macros['*']) || isset($macros[$method])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args */
    private function namedOrPositionalArg(array $args, string $name, int $position): ?Node\Arg
    {
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->name?->toString() === $name || ($arg->name === null && $index === $position)) {
                return $arg;
            }
        }

        return null;
    }

    private function targetArgument(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, string $parameter): ?Node\Arg
    {
        return $this->targetArgumentFromArgs($node->args, $parameter);
    }

    /** @param array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args */
    private function targetArgumentFromArgs(array $args, string $parameter, int $position = 0, bool $allowExplicitUnpack = false): ?Node\Arg
    {
        $target = null;
        $seenUnpack = false;
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->unpack) {
                if ($allowExplicitUnpack) {
                    $seenUnpack = true;

                    continue;
                }

                return null;
            }
            if ($arg->name?->toString() === $parameter || (! $seenUnpack && $index === $position && $arg->name === null)) {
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
        if (! $reflection->isFinal()) {
            return [];
        }
        if (! $reflection->hasNativeMethod('getTable') || ! $reflection->hasNativeMethod('setTable') || $reflection->getNativeMethod('setTable')->getDeclaringClass()->getName() !== Model::class) {
            return [];
        }
        foreach (['getTouchedRelations', 'setTouchedRelations', 'touches', 'touchOwners'] as $touchMethod) {
            if ($reflection->hasNativeMethod($touchMethod) && $reflection->getNativeMethod($touchMethod)->getDeclaringClass()->getName() !== Model::class) {
                return [];
            }
        }
        $getterOwner = $reflection->getNativeMethod('getTable')->getDeclaringClass()->getName();
        $file = $reflection->getFileName();
        if ($file === null || ! is_file($file)) {
            return [];
        }
        if ($this->hasMutableModelTableOrTouches($reflection)) {
            return [];
        }

        $ast = $this->parser->parse((string) file_get_contents($file)) ?? [];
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

    private function hasMutableModelTableOrTouches(ClassReflection $reflection): bool
    {
        $targets = [$reflection];
        foreach ($reflection->getParents() as $parent) {
            if (str_starts_with($parent->getName(), 'Illuminate\\')) {
                break;
            }
            $targets[] = $parent;
        }
        foreach ($reflection->getTraits(true) as $trait) {
            if (str_starts_with($trait->getName(), 'Illuminate\\')) {
                continue;
            }
            $targets[] = $trait;
        }

        $finder = new NodeFinder;
        foreach ($targets as $target) {
            $file = $target->getFileName();
            if ($file === null || ! is_file($file)) {
                return true;
            }
            $ast = $this->parser->parse((string) file_get_contents($file)) ?? [];
            $ast = new NodeTraverser(new NameResolver)->traverse($ast);
            /** @var array<string, true> $localFunctions */
            $localFunctions = [];
            foreach ($finder->findInstanceOf($ast, Node\Stmt\Function_::class) as $fn) {
                if (isset($fn->namespacedName)) {
                    $localFunctions[strtolower($fn->namespacedName->toString())] = true;
                }
            }
            foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $node) {
                if ($node->name === null || ! isset($node->namespacedName) || $node->namespacedName->toString() !== $target->getName()) {
                    continue;
                }
                foreach ($node->getProperties() as $property) {
                    foreach ($property->props as $prop) {
                        $propName = $prop->name->toString();
                        if ($propName === 'touches' && $prop->default !== null && (! $prop->default instanceof Node\Expr\Array_ || $prop->default->items !== [])) {
                            return true;
                        }
                        if (in_array($propName, ['table', 'touches'], true) && ($property->isPublic() || $property->hooks !== [])) {
                            return true;
                        }
                    }
                }
                if ($this->stmtListMutatesOrAliasesThisTable($node->stmts, $reflection, $localFunctions, false)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, true> $localFunctions */
    private function stmtListMutatesOrAliasesThisTable(mixed $node, ClassReflection $reflection, array $localFunctions, bool $inByRefFunction): bool
    {
        if ($node === null || is_scalar($node)) {
            return false;
        }
        if (is_array($node)) {
            return array_any($node, fn (mixed $item): bool => $this->stmtListMutatesOrAliasesThisTable($item, $reflection, $localFunctions, $inByRefFunction));
        }
        if (! $node instanceof Node || $node instanceof Node\Stmt\ClassLike) {
            return false;
        }
        if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Expr\Closure || $node instanceof Node\Stmt\Function_) {
            return $this->stmtListMutatesOrAliasesThisTable($node->params, $reflection, $localFunctions, false)
                || $this->stmtListMutatesOrAliasesThisTable($node->getStmts() ?? [], $reflection, $localFunctions, $node->returnsByRef());
        }
        if ($node instanceof Node\Expr\ArrowFunction) {
            return $this->stmtListMutatesOrAliasesThisTable($node->params, $reflection, $localFunctions, false)
                || ($node->returnsByRef() && $this->isThisProtectedModelProperty($node->expr))
                || $this->stmtListMutatesOrAliasesThisTable($node->expr, $reflection, $localFunctions, $node->returnsByRef());
        }
        if (($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\AssignRef)
            && ($this->lvalueWritesThisTable($node->var)
                || ($node instanceof Node\Expr\AssignRef && $this->isThisProtectedModelProperty($node->expr))
                || ($node instanceof Node\Expr\Assign && $this->lvalueHasByRefBinding($node->var) && $this->isThisProtectedModelProperty($node->expr)))
        ) {
            return true;
        }
        if (($node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec)
            && $this->lvalueWritesThisTable($node->var)
        ) {
            return true;
        }
        if ($node instanceof Node\Stmt\Foreach_
            && (($node->keyVar !== null && $this->lvalueWritesThisTable($node->keyVar))
                || $this->lvalueWritesThisTable($node->valueVar)
                || (($node->byRef || $this->lvalueHasByRefBinding($node->valueVar)) && $this->isThisProtectedModelProperty($node->expr)))
        ) {
            return true;
        }
        if ($node instanceof Node\Stmt\Unset_ && array_any($node->vars, fn (Node\Expr $var): bool => $this->lvalueWritesThisTable($var))) {
            return true;
        }
        if ($node instanceof Node\ArrayItem && $node->byRef && $this->isThisProtectedModelProperty($node->value)) {
            return true;
        }
        if ($inByRefFunction && $node instanceof Node\Stmt\Return_ && $node->expr !== null && $this->isThisProtectedModelProperty($node->expr)) {
            return true;
        }
        if ($inByRefFunction && $node instanceof Node\Expr\Yield_ && $node->value !== null && $this->isThisProtectedModelProperty($node->value)) {
            return true;
        }
        if ($node instanceof Node\Expr\CallLike && ! $node->isFirstClassCallable() && $this->modelCallMayMutateThisTable($node, $reflection, $localFunctions)) {
            return true;
        }

        return array_any($node->getSubNodeNames(), fn (string $name): bool => $this->stmtListMutatesOrAliasesThisTable($node->{$name}, $reflection, $localFunctions, $inByRefFunction));
    }

    /** @param array<string, true> $localFunctions */
    private function modelCallMayMutateThisTable(Node\Expr\CallLike $call, ClassReflection $reflection, array $localFunctions): bool
    {
        $hasPriorUnpack = false;
        foreach ($call->getArgs() as $index => $arg) {
            if ($this->isThisProtectedModelProperty($arg->value)) {
                if ($arg->unpack || ($arg->name === null && $hasPriorUnpack)) {
                    return true;
                }
                $variants = $this->resolveModelCallVariants($call, $reflection, $localFunctions);
                if ($variants === null) {
                    continue;
                }
                if ($this->variantsMayPassArgumentByRef($variants, $arg, $index)) {
                    return true;
                }
            }
            if ($arg->unpack) {
                $hasPriorUnpack = true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $localFunctions
     * @return list<ParametersAcceptor>|null
     */
    private function resolveModelCallVariants(Node\Expr\CallLike $call, ClassReflection $reflection, array $localFunctions): ?array
    {
        if ($call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name) {
            if ($call->name instanceof Node\Name\FullyQualified) {
                return $this->reflectionProvider->hasFunction($call->name, null)
                    ? $this->reflectionProvider->getFunction($call->name, null)->getVariants()
                    : [];
            }
            $namespaced = $call->name->getAttribute('namespacedName');
            if ($namespaced instanceof Node\Name) {
                if ($this->reflectionProvider->hasFunction($namespaced, null)) {
                    return $this->reflectionProvider->getFunction($namespaced, null)->getVariants();
                }
                if (isset($localFunctions[strtolower($namespaced->toString())])) {
                    return [];
                }
            }

            return $this->reflectionProvider->hasFunction($call->name, null)
                ? $this->reflectionProvider->getFunction($call->name, null)->getVariants()
                : [];
        }
        if ($call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier) {
            $method = $call->name->toString();

            return $reflection->hasNativeMethod($method) ? $reflection->getNativeMethod($method)->getVariants() : [];
        }
        if ($call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier && $call->var instanceof Node\Expr\FuncCall) {
            $targetClass = $this->literalLaravelContainerContract($call->var, $reflection, $localFunctions);
            $method = $call->name->toString();
            if ($targetClass !== null && $targetClass->hasNativeMethod($method)) {
                $target = $targetClass->getNativeMethod($method);

                return $target->isPublic() ? $target->getVariants() : [];
            }
        }
        if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier) {
            $targetClass = $this->resolveStaticClassReflection($call->class, $reflection);
            $method = $call->name->toString();

            return $targetClass !== null && $targetClass->hasNativeMethod($method) ? $targetClass->getNativeMethod($method)->getVariants() : [];
        }
        if ($call instanceof Node\Expr\New_ && $call->class instanceof Node\Name) {
            $targetClass = $this->resolveStaticClassReflection($call->class, $reflection);
            if ($targetClass === null) {
                return [];
            }

            return $targetClass->hasConstructor() ? $targetClass->getConstructor()->getVariants() : null;
        }

        return [];
    }

    /** @param array<string, true> $localFunctions */
    private function literalLaravelContainerContract(Node\Expr\FuncCall $call, ClassReflection $reflection, array $localFunctions): ?ClassReflection
    {
        if (! $call->name instanceof Node\Name || strtolower($call->name->toString()) !== 'app' || count($call->args) !== 1) {
            return null;
        }
        if (! $call->name instanceof Node\Name\FullyQualified) {
            $namespaced = $call->name->getAttribute('namespacedName');
            if (! $namespaced instanceof Node\Name) {
                return null;
            }
            $name = strtolower($namespaced->toString());
            if ($name !== 'app' && (isset($localFunctions[$name]) || $this->reflectionProvider->hasFunction($namespaced, null))) {
                return null;
            }
        }
        $global = new Node\Name\FullyQualified('app');
        if (! $this->reflectionProvider->hasFunction($global, null) || ! $this->reflectionProvider->hasClass(Model::class)) {
            return null;
        }
        $helper = $this->reflectionProvider->getFunction($global, null)->getFileName();
        $model = $this->reflectionProvider->getClass(Model::class)->getFileName();
        if ($helper === null || $model === null) {
            return null;
        }
        $frameworkHelper = realpath(dirname($model, 3).'/Foundation/helpers.php');
        if ($frameworkHelper === false || realpath($helper) !== $frameworkHelper) {
            return null;
        }
        $argument = $call->args[0];
        if (! $argument instanceof Node\Arg || $argument->unpack || $argument->name !== null || ! $argument->value instanceof Node\Expr\ClassConstFetch || ! $argument->value->class instanceof Node\Name || ! $argument->value->name instanceof Node\Identifier || strtolower($argument->value->name->toString()) !== 'class') {
            return null;
        }

        return $this->resolveStaticClassReflection($argument->value->class, $reflection);
    }

    private function resolveStaticClassReflection(Node\Name $name, ClassReflection $reflection): ?ClassReflection
    {
        $raw = $name->toString();
        $lower = strtolower($raw);
        if ($lower === 'self' || $lower === 'static') {
            return $reflection;
        }
        if ($lower === 'parent') {
            return $reflection->getParentClass();
        }

        return $this->reflectionProvider->hasClass($raw) ? $this->reflectionProvider->getClass($raw) : null;
    }

    private function lvalueWritesThisTable(Node $expr): bool
    {
        if ($this->isThisProtectedModelProperty($expr)) {
            return true;
        }
        if ($expr instanceof Node\Expr\Array_ || $expr instanceof Node\Expr\List_) {
            foreach ($expr->items as $item) {
                if ($item !== null && $this->lvalueWritesThisTable($item->value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function lvalueHasByRefBinding(Node $expr): bool
    {
        if (! $expr instanceof Node\Expr\Array_ && ! $expr instanceof Node\Expr\List_) {
            return false;
        }

        return array_any($expr->items, fn ($item) => $item !== null && ($item->byRef || $this->lvalueHasByRefBinding($item->value)));
    }

    private function mutatesOrAliasesScopedProperty(Node $node, Scope $scope, bool $modelTarget): bool
    {
        if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\AssignRef) {
            return $this->containsScopedPropertyFetch($node->var, $scope, $modelTarget)
                || ($node instanceof Node\Expr\AssignRef && $this->isScopedPropertyFetch($node->expr, $scope, $modelTarget))
                || ($node instanceof Node\Expr\Assign && $this->lvalueHasByRefBinding($node->var) && $this->isScopedPropertyFetch($node->expr, $scope, $modelTarget));
        }
        if ($node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec) {
            return $this->isScopedPropertyFetch($node->var, $scope, $modelTarget);
        }
        if ($node instanceof Node\Expr\Array_ || $node instanceof Node\Expr\List_) {
            return array_any($node->items, fn (?Node\ArrayItem $item): bool => $item !== null && $item->byRef && $this->isScopedPropertyFetch($item->value, $scope, $modelTarget));
        }
        if ($node instanceof Node\Stmt\Foreach_) {
            return ($node->keyVar !== null && $this->containsScopedPropertyFetch($node->keyVar, $scope, $modelTarget))
                || $this->containsScopedPropertyFetch($node->valueVar, $scope, $modelTarget)
                || (($node->byRef || $this->lvalueHasByRefBinding($node->valueVar)) && $this->isScopedPropertyFetch($node->expr, $scope, $modelTarget));
        }
        if ($node instanceof Node\Stmt\Unset_) {
            return array_any($node->vars, fn (Node\Expr $var): bool => $this->isScopedPropertyFetch($var, $scope, $modelTarget));
        }
        if ($node instanceof Node\Stmt\Return_) {
            return ! $scope->isInAnonymousFunction()
                && $scope->getFunction() !== null
                && ! $scope->getFunction()->returnsByReference()->no()
                && $node->expr !== null
                && $this->isScopedPropertyFetch($node->expr, $scope, $modelTarget);
        }
        if ($node instanceof Node\Expr\Yield_) {
            return ! $scope->isInAnonymousFunction()
                && $scope->getFunction() !== null
                && ! $scope->getFunction()->returnsByReference()->no()
                && $node->value !== null
                && $this->isScopedPropertyFetch($node->value, $scope, $modelTarget);
        }
        if ($node instanceof Node\Expr\ArrowFunction) {
            return $node->byRef && $this->isPotentialScopedPropertyFetchInByRefClosure($node->expr, $node, $scope, $modelTarget);
        }
        if ($node instanceof Node\Expr\Closure) {
            return $node->byRef && $this->closureReturnsOrYieldsScopedProperty($node->getStmts(), $node, $scope, $modelTarget);
        }

        return false;
    }

    private function closureReturnsOrYieldsScopedProperty(mixed $node, Node\Expr\Closure $closure, Scope $scope, bool $modelTarget): bool
    {
        if ($node === null || is_scalar($node)) {
            return false;
        }
        if (is_array($node)) {
            return array_any($node, fn (mixed $item): bool => $this->closureReturnsOrYieldsScopedProperty($item, $closure, $scope, $modelTarget));
        }
        if (! $node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
            return false;
        }
        if ($node instanceof Node\Stmt\Return_ && $node->expr !== null && $this->isPotentialScopedPropertyFetchInByRefClosure($node->expr, $closure, $scope, $modelTarget)) {
            return true;
        }
        if ($node instanceof Node\Expr\Yield_ && $node->value !== null && $this->isPotentialScopedPropertyFetchInByRefClosure($node->value, $closure, $scope, $modelTarget)) {
            return true;
        }

        return array_any($node->getSubNodeNames(), fn (string $name): bool => $this->closureReturnsOrYieldsScopedProperty($node->{$name}, $closure, $scope, $modelTarget));
    }

    private function isPotentialScopedPropertyFetchInByRefClosure(Node\Expr $expr, Node\Expr\Closure|Node\Expr\ArrowFunction $closure, Scope $scope, bool $modelTarget): bool
    {
        while ($expr instanceof Node\Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        if (! $expr instanceof Node\Expr\PropertyFetch) {
            return false;
        }
        if ($expr->name instanceof Node\Identifier && ! $this->matchesScopedPropertyName($expr->name->toString(), $modelTarget)) {
            return false;
        }
        if ($expr->name instanceof Node\Scalar\String_ && ! $this->matchesScopedPropertyName($expr->name->value, $modelTarget)) {
            return false;
        }
        $targetClass = $modelTarget ? Model::class : QueryBuilder::class;
        if ($expr->var instanceof Node\Expr\Variable && is_string($expr->var->name)) {
            $varName = $expr->var->name;
            foreach ($closure->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && $param->var->name === $varName) {
                    return $this->closureParamTypeMayBeTarget($param->type, $scope, $targetClass);
                }
            }
            if ($closure instanceof Node\Expr\Closure) {
                $captured = array_any($closure->uses, static fn (Node\ClosureUse $use): bool => $use->var->name === $varName);
                if (! $captured) {
                    return true;
                }
            }
        }
        if ($scope->hasExpressionType($expr->var)->yes()) {
            $varType = $scope->getType($expr->var);
            if ($this->isA($varType, [$targetClass])) {
                return true;
            }
            if ($varType->getObjectClassNames() !== [] || $varType->isScalar()->yes()) {
                return false;
            }
        }

        return true;
    }

    private function closureParamTypeMayBeTarget(?Node $type, Scope $scope, string $targetClass): bool
    {
        if ($type === null) {
            return true;
        }
        if ($type instanceof Node\Identifier) {
            return in_array(strtolower($type->toString()), ['object', 'mixed'], true);
        }
        if ($type instanceof Node\NullableType) {
            return $this->closureParamTypeMayBeTarget($type->type, $scope, $targetClass);
        }
        if ($type instanceof Node\UnionType) {
            return array_any($type->types, fn (Node $item): bool => $this->closureParamTypeMayBeTarget($item, $scope, $targetClass));
        }
        if ($type instanceof Node\IntersectionType) {
            return array_all($type->types, fn (Node $item): bool => $this->closureParamTypeMayBeTarget($item, $scope, $targetClass));
        }
        if ($type instanceof Node\Name) {
            $resolved = $scope->resolveName($type);
            if (! $this->reflectionProvider->hasClass($resolved)) {
                return true;
            }

            return new ObjectType($targetClass)->isSuperTypeOf(new ObjectType($resolved))->yes()
                || new ObjectType($resolved)->isSuperTypeOf(new ObjectType($targetClass))->yes();
        }

        return true;
    }

    private function callPassesScopedPropertyByRef(Node\Expr\CallLike $call, Scope $scope, bool $modelTarget): bool
    {
        if ($call->isFirstClassCallable()) {
            return false;
        }
        $hasPriorUnpack = false;
        foreach ($call->getArgs() as $index => $arg) {
            if ($this->isScopedPropertyFetch($arg->value, $scope, $modelTarget)) {
                if ($arg->unpack || ($arg->name === null && $hasPriorUnpack)) {
                    return true;
                }
                $variants = $this->resolveCallVariants($call, $scope);
                if ($variants === null) {
                    continue;
                }
                if ($this->variantsMayPassArgumentByRef($variants, $arg, $index)) {
                    return true;
                }
            }
            if ($arg->unpack) {
                $hasPriorUnpack = true;
            }
        }

        return false;
    }

    /** @return list<ParametersAcceptor>|null */
    private function resolveCallVariants(Node\Expr\CallLike $call, Scope $scope): ?array
    {
        if ($call instanceof Node\Expr\FuncCall) {
            if ($call->name instanceof Node\Name) {
                return $this->reflectionProvider->hasFunction($call->name, $scope)
                    ? $this->reflectionProvider->getFunction($call->name, $scope)->getVariants()
                    : [];
            }
            $callableType = $scope->getType($call->name);

            return $callableType->isCallable()->yes() ? $callableType->getCallableParametersAcceptors($scope) : [];
        }
        if (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall) && $call->name instanceof Node\Identifier) {
            return $scope->getMethodReflection($scope->getType($call->var), $call->name->toString())?->getVariants() ?? [];
        }
        if ($call instanceof Node\Expr\StaticCall && $call->name instanceof Node\Identifier) {
            return $scope->getMethodReflection($this->receiverType($call, $scope), $call->name->toString())?->getVariants() ?? [];
        }
        if ($call instanceof Node\Expr\New_ && $call->class instanceof Node\Name) {
            $className = $scope->resolveName($call->class);
            if (! $this->reflectionProvider->hasClass($className)) {
                return [];
            }
            $classRef = $this->reflectionProvider->getClass($className);

            return $classRef->hasConstructor() ? $classRef->getConstructor()->getVariants() : null;
        }

        return [];
    }

    /** @param list<ParametersAcceptor> $variants */
    private function variantsMayPassArgumentByRef(array $variants, Node\Arg $arg, int $index): bool
    {
        if ($variants === []) {
            return true;
        }
        foreach ($variants as $variant) {
            $params = $variant->getParameters();
            $matched = null;
            if ($arg->name !== null) {
                $targetName = $arg->name->toString();
                foreach ($params as $param) {
                    if ($param->getName() === $targetName) {
                        $matched = $param;

                        break;
                    }
                }
                if ($matched === null && $params !== []) {
                    $last = array_last($params);
                    if ($last->isVariadic()) {
                        $matched = $last;
                    }
                }
            } elseif (isset($params[$index])) {
                $matched = $params[$index];
            } elseif ($params !== []) {
                $last = array_last($params);
                if ($last->isVariadic()) {
                    $matched = $last;
                }
            }
            if ($matched === null || ! $matched->passedByReference()->no()) {
                return true;
            }
        }

        return false;
    }

    private function isThisProtectedModelProperty(Node $expr): bool
    {
        return $this->isThisPropertyFetch($expr, 'table', true) || $this->isThisPropertyFetch($expr, 'touches', true);
    }

    private function isThisPropertyFetch(Node $expr, string $property, bool $matchDynamic = false): bool
    {
        while ($expr instanceof Node\Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        if (! $expr instanceof Node\Expr\PropertyFetch) {
            return false;
        }
        if ($expr->name instanceof Node\Identifier) {
            return $expr->name->toString() === $property;
        }
        if ($expr->name instanceof Node\Scalar\String_) {
            return $expr->name->value === $property;
        }

        return $matchDynamic;
    }

    private function containsScopedPropertyFetch(Node\Expr $expr, Scope $scope, bool $modelTarget): bool
    {
        if ($this->isScopedPropertyFetch($expr, $scope, $modelTarget)) {
            return true;
        }
        if ($expr instanceof Node\Expr\Array_ || $expr instanceof Node\Expr\List_) {
            foreach ($expr->items as $item) {
                if ($item !== null && $this->containsScopedPropertyFetch($item->value, $scope, $modelTarget)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isScopedPropertyFetch(Node\Expr $expr, Scope $scope, bool $modelTarget): bool
    {
        while ($expr instanceof Node\Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        $targetClass = $modelTarget ? Model::class : QueryBuilder::class;
        if (! $expr instanceof Node\Expr\PropertyFetch || ! $this->isA($scope->getType($expr->var), [$targetClass])) {
            return false;
        }
        if ($expr->name instanceof Node\Identifier) {
            return $this->matchesScopedPropertyName($expr->name->toString(), $modelTarget);
        }
        $name = $this->constantString($scope->getType($expr->name));

        return $name === null || $this->matchesScopedPropertyName($name, $modelTarget);
    }

    private function matchesScopedPropertyName(string $name, bool $modelTarget): bool
    {
        return $modelTarget
            ? in_array($name, ['table', 'touches'], true)
            : strtolower($name) === 'from';
    }
}
