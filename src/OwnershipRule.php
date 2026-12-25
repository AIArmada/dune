<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Redis\Connection as RedisConnection;
use Illuminate\Database\Capsule\Manager as CapsuleManager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Redis\Connections\Connection as RedisConnectionImplementation;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use PDOStatement;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use Psr\SimpleCache\CacheInterface;

/** @implements Rule<Node> */
final class OwnershipRule implements Rule
{
    private const array DB_RECEIVERS = [Model::class, EloquentBuilder::class, Relation::class, QueryBuilder::class, ConnectionInterface::class, DB::class, DatabaseManager::class, CapsuleManager::class, Factory::class];

    private const array STORE_RECEIVERS = [Repository::class, Store::class, Filesystem::class, RedisConnectionImplementation::class, RedisConnection::class, RedisManager::class, CacheManager::class, FilesystemManager::class, CacheInterface::class, Cache::class, Storage::class, Redis::class];

    private const array REDIS_RECEIVERS = [RedisConnectionImplementation::class, RedisConnection::class, RedisManager::class, Redis::class];

    private const array REDIS_UNRESOLVED_METHODS = ['save', 'exec'];

    private const array SCHEMA_RECEIVERS = [SchemaBuilder::class, Schema::class];

    private const array CONNECTION_RECEIVERS = [ConnectionInterface::class, Connection::class, DB::class, DatabaseManager::class, CapsuleManager::class];

    private const array RETARGET_METHODS = ['settable', 'setconnection', 'setmodel', 'from', 'setquery'];

    private const array SAFE_BUILDER_MODIFIERS = ['where', 'orwhere', 'wherekey', 'wherekeynot', 'latest', 'oldest', 'withoutglobalscope', 'withoutglobalscopes'];

    private const array STATIC_BUILDER_METHODS = ['query', 'on', 'newquery', 'newmodelquery', 'newquerywithoutscopes', 'newquerywithoutrelationships'];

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
        'statement', 'unprepared', 'affectingstatement',
    ];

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
    ];

    private const array SQL_READS = ['select', 'selectone', 'selectfromwriteconnection', 'selectresultsets', 'scalar', 'cursor'];

    private const array SQL_WRITES = ['insert', 'update', 'delete', 'statement', 'unprepared', 'affectingstatement'];

    private const array UNRESOLVED_STORE_METHODS = ['eval', 'evalsha', 'command', 'pipeline', 'transaction', 'flush', 'clear', 'flushlocks', 'flushdb', 'flushall'];

    private const array UNRESOLVED_DB_METHODS = [
        'attach', 'attachorfail', 'detach', 'detachorfail', 'sync', 'syncorfail',
        'syncwithoutdetaching', 'syncwithoutdetachingorfail', 'syncwithpivotvalues', 'syncwithpivotvaluesorfail',
        'toggle', 'toggleorfail', 'updateexistingpivot', 'updateexistingpivotorfail',
        'touchowners', 'push', 'pushquietly', 'statement', 'unprepared', 'affectingstatement',
    ];

    private const array QUERY_MODIFIERS = ['where', 'orwhere', 'wherein', 'wherenotin', 'wherenull', 'wherenotnull'];

    private const array SQL_EXECUTION = ['exec', 'query', 'execute'];

    private readonly CatalogSet $catalogs;

    private readonly string $projectRoot;

    private readonly Parser $parser;

    /** @var array<string, array{table: ?string, exactModel: bool, tableExact: bool, nativeAccessor: bool, connection: bool}|null> */
    private array $tables = [];

    /** @var array<string, list<string>> */
    private array $tableConfigKeys = [];

    /** @var array<string, list<Node>> */
    private array $sourceNodes = [];

    /** @var array<string, true> */
    private array $reportedFirstClass = [];

    public function __construct(private readonly ReflectionProvider $reflectionProvider, string $projectRoot)
    {
        $project = new Project($projectRoot);
        $this->projectRoot = $project->root;
        $this->catalogs = new CatalogSet($project);
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @param  Scope&DependencyTracker  $scope
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $virtualCall = $this->virtualOriginalCall($node);
        if ($virtualCall !== null) {
            return $this->firstClassCallFindings($virtualCall, $scope);
        }
        if ($node instanceof Node\Expr\FuncCall) {
            return $this->indirectCallableFindings($node, $scope);
        }
        if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall && ! $node instanceof Node\Expr\StaticCall) {
            return [];
        }

        $method = $this->methodName($node, $scope);
        if ($method === null || ! in_array($method, [...self::DB_METHODS, ...self::STORE_METHODS, ...self::REDIS_UNRESOLVED_METHODS, ...self::SCHEMA_METHODS, ...self::SQL_READS, ...self::SQL_EXECUTION], true)) {
            return [];
        }
        $relative = $this->runtimeRelativePath($scope);
        if ($relative === null) {
            return [];
        }

        $type = $this->receiverType($node, $scope);
        if ($node->isFirstClassCallable()) {
            $redisFirstClass = in_array($method, self::REDIS_UNRESOLVED_METHODS, true) && ($this->isA($type, self::REDIS_RECEIVERS) || $this->isRedisPipelineCall($node, $scope));

            return $redisFirstClass && $this->markFirstClassReported($node, $scope, $method) ? $this->ownershipFindings([], $relative, $scope, unsupportedOperation: true) : [];
        }
        $connection = $this->isA($type, self::CONNECTION_RECEIVERS);
        $database = $this->isA($type, self::DB_RECEIVERS);
        $store = $this->isA($type, self::STORE_RECEIVERS);
        $schema = $this->isA($type, self::SCHEMA_RECEIVERS);
        if ($schema && in_array($method, self::SCHEMA_METHODS, true)) {
            return $this->schemaMutation();
        }
        if ($this->isA($type, [PDO::class, PDOStatement::class]) && in_array($method, self::SQL_EXECUTION, true)) {
            return $this->ownershipFindings([], $relative, $scope, true);
        }
        if ($connection && in_array($method, [...self::SQL_READS, ...self::SQL_WRITES], true)) {
            if (! $this->nativeReceiver($type, self::CONNECTION_RECEIVERS, $method)) {
                return $this->ownershipFindings([], $relative, $scope, true);
            }
            $argument = $this->targetArgument($node, 'query');
            $sql = $argument === null ? null : $this->constantString($scope->getNativeType($argument->value));
            if ($sql !== null && SqlSafety::isSchemaMutation($sql)) {
                return $this->schemaMutation();
            }
            if ($sql !== null && $method === 'statement' && $this->exactNativeSqlReceiver($node, $scope) && SqlSafety::isReadOnlyTransactionControl($sql)) {
                return [];
            }
            if ($sql !== null && in_array($method, self::SQL_READS, true) && $this->exactNativeSqlReceiver($node, $scope) && SqlSafety::hasReadShape($sql)) {
                return [];
            }
            $table = $sql === null ? null : SqlSafety::literalMutationTable($sql);

            return $this->ownershipFindings($table === null ? [] : ['table:'.$table], $relative, $scope, true, ! $this->requiresConnectionEvidence($node, $scope), in_array($method, ['statement', 'unprepared', 'affectingstatement'], true));
        }
        if ($database && in_array($method, self::DB_METHODS, true)) {
            $resource = null;
            $queryConfirmed = true;
            $model = null;
            $pivot = null;
            $unsupported = in_array($method, self::UNRESOLVED_DB_METHODS, true);
            if (! $unsupported && ! $this->isA($type, [Factory::class])) {
                if ($this->nativeReceiver($type, [QueryBuilder::class], $method)) {
                    $resource = $this->literalResource($node, true, $scope);
                    if ($resource !== null) {
                        $queryConfirmed = $this->hasDefaultQueryRoot($node, $scope);
                    } else {
                        $resource = $this->localQueryBuilderResource($node, $scope);
                    }
                }
                $model = $resource === null ? $this->modelResource($node, $scope) : null;
                $resource ??= $model['resource'] ?? null;
            } elseif ($this->isA($type, [BelongsToMany::class]) && in_array($method, ['attach', 'attachorfail', 'detach', 'detachorfail', 'sync', 'syncorfail', 'syncwithoutdetaching', 'syncwithoutdetachingorfail', 'syncwithpivotvalues', 'syncwithpivotvaluesorfail', 'toggle', 'toggleorfail', 'updateexistingpivot', 'updateexistingpivotorfail'], true)) {
                $pivot = $this->pivotEvidence($node, $scope);
                $resource = $pivot['table'] ?? null;
            }

            $unresolvedConnection = $this->requiresConnectionEvidence($node, $scope) || ($model['connection'] ?? false);

            return $this->ownershipFindings($resource === null ? [] : [$resource], $relative, $scope, $unresolvedConnection, $queryConfirmed && ($model['exact'] ?? true) && $pivot === null && ! $unresolvedConnection, $unsupported, $model['class'] ?? null, $model['configKeys'] ?? [], $pivot);
        }
        $isRedisMethod = in_array($method, self::REDIS_UNRESOLVED_METHODS, true);
        $redis = $isRedisMethod && $this->isA($type, self::REDIS_RECEIVERS);
        if (! $redis && $isRedisMethod && $this->isRedisPipelineCall($node, $scope)) {
            return $this->ownershipFindings([], $relative, $scope, unsupportedOperation: true);
        }
        if ($store && (in_array($method, self::STORE_METHODS, true) || $redis)) {
            $unsupported = in_array($method, self::UNRESOLVED_STORE_METHODS, true) || $redis;
            $resources = [];
            if (! $unsupported && $this->nativeReceiver($type, [...self::STORE_RECEIVERS, CacheRepository::class, FilesystemAdapter::class], $method)) {
                $source = $this->literalResource($node, false, $scope);
                if (in_array($method, ['copytodisk', 'movetodisk'], true)) {
                    $argument = $this->targetArgument($node, 'disk');
                    $destination = $argument === null ? null : $this->resourceName($argument->value, false, $scope);
                    if ($destination !== null && ($method === 'copytodisk' || $source !== null)) {
                        $resources = $method === 'copytodisk' ? [$destination] : array_values(array_unique([$source, $destination]));
                    }
                } elseif ($source !== null) {
                    $resources = [$source];
                }
            }

            return $this->ownershipFindings($resources, $relative, $scope, unsupportedOperation: $unsupported);
        }

        return [];
    }

    /** @return list<IdentifierRuleError> */
    private function schemaMutation(): array
    {
        return [RuleErrorBuilder::message('Direct schema mutations belong in canonical Laravel migrations.')->identifier('architecture.schemaMutation')->build()];
    }

    /**
     * @param  list<string>  $resources
     * @param  list<string>  $configKeys
     * @param  array{model: string, relation: string, table: ?string, config_keys: list<string>}|null  $pivot
     * @return list<IdentifierRuleError>
     */
    private function ownershipFindings(array $resources, string $relative, Scope $scope, bool $requiresRuntimeEvidence = false, bool $confirmedTarget = true, bool $unsupportedOperation = false, ?string $modelCandidate = null, array $configKeys = [], ?array $pivot = null): array
    {
        sort($resources, SORT_STRING);
        $class = $scope->getClassReflection()?->getName() ?? '<none>';
        $featureId = $this->catalogs->featureIdForPath($relative);
        $member = Project::memberForPath($relative, $this->catalogs->members);
        $domains = $this->catalogs->domainsForPath($relative);
        $unknown = $resources === [] || $domains === [] || $requiresRuntimeEvidence || ! $confirmedTarget;
        $undeclared = false;
        $unresolvedCaller = false;
        foreach ($domains as $domain) {
            foreach ($resources as $resource) {
                $owner = $this->catalogs->resourcesForPath($resource, $relative)[$domain] ?? null;
                if ($owner === null) {
                    $unknown = true;
                    $undeclared = true;

                    continue;
                }
                if ($featureId === $owner['feature_id']) {
                    continue;
                }
                if ($confirmedTarget && ($featureId !== null || $member !== $owner['member'])) {
                    return [RuleErrorBuilder::message('Durable resource '.$resource.' belongs to a different declared owner. Caller: '.$class.'. '.$this->describeOwners($resources, $relative).' Domain: '.$domain.'. Delegate confirmed foreign writes through the owning public API.')->identifier('architecture.writeOwner')->metadata(['resources' => $resources, 'reason' => 'confirmed_foreign_write'])->build()];
                }
                $unknown = true;
                $unresolvedCaller = true;
            }
        }
        if (! $unknown) {
            return [];
        }

        $reason = match (true) {
            $unsupportedOperation => 'unsupported_operation',
            $requiresRuntimeEvidence => 'unresolved_connection',
            $resources === [] && $modelCandidate !== null => 'unresolved_model_table',
            ! $confirmedTarget => 'unconfirmed_target',
            $resources === [] => 'unresolved_resource',
            $undeclared => 'undeclared_resource',
            $unresolvedCaller => 'unresolved_caller',
            default => 'unresolved_resource',
        };
        $message = 'Unresolved durable mutation'.($resources === [] ? ' of an unresolved resource' : ' of '.implode(', ', $resources)).'. Caller: '.$class.'.';
        if ($resources !== []) {
            $message .= ' '.$this->describeOwners($resources, $relative);
        }

        $metadata = ['resources' => $resources, 'reason' => $reason];
        if ($modelCandidate !== null) {
            $metadata['model_candidate'] = $modelCandidate;
        }
        if ($configKeys !== []) {
            $metadata['table_config_keys'] = $configKeys;
        }
        if ($pivot !== null) {
            $metadata['pivot_candidate'] = $pivot;
        }

        return [RuleErrorBuilder::message($message.' Verify the native operation with focused behavioral tests; do not rewrite it for static proof.')->identifier('architecture.writeOwner.unknown')->metadata($metadata)->build()];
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
                $descriptions[] = $resource.': owner '.$owner['feature'].'. Manifest: '.$owner['manifest'].'. Domain: '.$domain.'.';
            }
        }

        return implode(' ', $descriptions);
    }

    private function isExemptMigration(string $relative, string $auxiliary, Scope $scope): bool
    {
        $inMigrationPath = preg_match('~^database/migrations/~', $auxiliary) === 1;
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
        if (preg_match('~^(?:routes|config|bootstrap|database)/~', $auxiliary) === 1) {
            return true;
        }

        return array_any($this->catalogs->catalogs, fn ($catalog) => str_starts_with($relative, $catalog->source['path'].'/'));
    }

    private function requiresConnectionEvidence(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        while (true) {
            $method = $this->methodName($node, $scope);
            $type = $this->receiverType($node, $scope);
            $resolver = $method === 'connection' && $this->nativeReceiver($type, [DB::class, DatabaseManager::class, CapsuleManager::class, ConnectionResolverInterface::class], 'connection');
            $model = $method === 'on' && $node instanceof Node\Expr\StaticCall && $this->nativeReceiver($type, [Model::class], 'on');
            if ($resolver || $model) {
                if ($node->args !== []) {
                    $argument = $this->targetArgument($node, $model ? 'connection' : 'name');
                    if ($argument === null || ! $scope->getNativeType($argument->value)->isNull()->yes()) {
                        return true;
                    }
                }

                return $resolver && ! $this->isA($type, [DB::class, DatabaseManager::class, CapsuleManager::class]);
            }
            if ($node instanceof Node\Expr\StaticCall) {
                if ($method === 'table' && $node->class instanceof Node\Name && $scope->resolveName($node->class) === CapsuleManager::class) {
                    return $this->capsuleConnectionUnresolved($node, $scope);
                }

                return false;
            }
            if (! $node->var instanceof Node\Expr\MethodCall && ! $node->var instanceof Node\Expr\NullsafeMethodCall && ! $node->var instanceof Node\Expr\StaticCall) {
                return $this->isA($type, [ConnectionInterface::class]);
            }
            $node = $node->var;
        }
    }

    private function literalResource(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, bool $database, Scope $scope): ?string
    {
        if ($node instanceof Node\Expr\StaticCall) {
            return null;
        }
        $receiver = $node->var;
        while ($receiver instanceof Node\Expr\MethodCall || $receiver instanceof Node\Expr\NullsafeMethodCall || $receiver instanceof Node\Expr\StaticCall) {
            if ($receiver->isFirstClassCallable()) {
                return null;
            }
            $method = $this->methodName($receiver, $scope);
            $type = $this->receiverType($receiver, $scope);
            $selector = $database
                ? ($method === 'table' && $this->nativeReceiver($type, self::CONNECTION_RECEIVERS, 'table') || $method === 'from' && $this->nativeReceiver($type, [QueryBuilder::class], 'from'))
                : ($method === 'store' && $this->nativeReceiver($type, [Cache::class, CacheManager::class], 'store') || $method === 'disk' && $this->nativeReceiver($type, [Storage::class, FilesystemManager::class], 'disk') || $method === 'connection' && $this->nativeReceiver($type, [Redis::class, RedisManager::class], 'connection'));
            if ($selector) {
                $argument = $this->targetArgument($receiver, $database ? 'table' : 'name');

                return $argument === null ? null : $this->resourceName($argument->value, $database, $scope);
            }
            if (! $database || $receiver instanceof Node\Expr\StaticCall || ! $this->nativeQueryModifier($receiver, $scope)) {
                return null;
            }
            $receiver = $receiver->var;
        }

        return null;
    }

    private function hasDefaultQueryRoot(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        if ($node instanceof Node\Expr\StaticCall || $this->receiverType($node, $scope)->getObjectClassNames() !== [QueryBuilder::class]) {
            return false;
        }
        $expression = $node->var;
        while ($expression instanceof Node\Expr\MethodCall || $expression instanceof Node\Expr\NullsafeMethodCall) {
            if ($expression->isFirstClassCallable()) {
                return false;
            }
            $method = $this->methodName($expression, $scope);
            if ($method === 'table') {
                return $this->defaultConnectionRoot($expression->var, $scope) && $this->plainArguments($expression, $scope);
            }
            if ($method === 'from') {
                if (! $this->nativeReceiver($this->receiverType($expression, $scope), [QueryBuilder::class], 'from') || ! $this->plainArguments($expression, $scope)) {
                    return false;
                }
            } elseif (! $this->plainQueryModifier($expression, $scope)) {
                return false;
            }
            $expression = $expression->var;
        }

        return $expression instanceof Node\Expr\StaticCall && $this->defaultTableRoot($expression, $scope);
    }

    private function defaultTableRoot(Node\Expr\StaticCall $expression, Scope $scope): bool
    {
        if (! $expression->class instanceof Node\Name || $this->methodName($expression, $scope) !== 'table' || $expression->isFirstClassCallable() || ! $this->plainArguments($expression, $scope)) {
            return false;
        }
        $class = $scope->resolveName($expression->class);
        if ($class === DB::class) {
            return true;
        }
        if ($class !== CapsuleManager::class) {
            return false;
        }

        return ! $this->capsuleConnectionUnresolved($expression, $scope);
    }

    private function capsuleConnectionUnresolved(Node\Expr\StaticCall $node, Scope $scope): bool
    {
        foreach ($node->args as $index => $argument) {
            if (! $argument instanceof Node\Arg || $argument->unpack) {
                return true;
            }
            if (($argument->name?->toString() === 'connection' || ($argument->name === null && $index === 2)) && ! $scope->getNativeType($argument->value)->isNull()->yes()) {
                return true;
            }
        }

        return false;
    }

    private function defaultConnectionRoot(Node\Expr $expression, Scope $scope): bool
    {
        if (! $expression instanceof Node\Expr\StaticCall || ! $expression->class instanceof Node\Name || ! in_array($scope->resolveName($expression->class), [DB::class, CapsuleManager::class], true) || $this->methodName($expression, $scope) !== 'connection' || $expression->isFirstClassCallable()) {
            return false;
        }
        if ($expression->args === []) {
            return true;
        }
        $argument = $this->targetArgument($expression, 'name');

        return count($expression->args) === 1 && $argument !== null && $argument->value instanceof Node\Expr\ConstFetch && strtolower($argument->value->name->toString()) === 'null';
    }

    private function plainArguments(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        return array_all($node->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope));
    }

    private function localQueryBuilderResource(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?string
    {
        if ($node instanceof Node\Expr\StaticCall || $this->receiverType($node, $scope)->getObjectClassNames() !== [QueryBuilder::class] || ! array_all($node->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope))) {
            return null;
        }
        $local = $this->localReceiver($node, $scope);
        if ($local === null) {
            return null;
        }
        $expression = $local['root'];
        $steps = $local['steps'];
        while ($expression instanceof Node\Expr\MethodCall) {
            array_unshift($steps, $expression);
            $expression = $expression->var;
        }
        if (! $expression instanceof Node\Expr\StaticCall || ! $expression->class instanceof Node\Name || ! $this->defaultTableRoot($expression, $scope) || count($expression->args) !== 1) {
            return null;
        }
        $argument = $this->targetArgument($expression, 'table');
        if ($argument === null || ! $argument->value instanceof Node\Scalar\String_) {
            return null;
        }
        $resource = $this->resourceName($argument->value, true, $scope);
        foreach ($steps as $step) {
            if ($this->methodName($step, $scope) === 'from' && ! $step->isFirstClassCallable() && count($step->args) === 1 && $this->nativeOperation(QueryBuilder::class, 'from', [QueryBuilder::class])) {
                $argument = $this->targetArgument($step, 'table');
                if ($argument === null || ! $argument->value instanceof Node\Scalar\String_) {
                    return null;
                }
                $resource = $this->resourceName($argument->value, true, $scope);

                continue;
            }
            if ($step->isFirstClassCallable() || ! $this->plainQueryModifier($step, $scope)) {
                return null;
            }
        }

        return $resource;
    }

    private function nativeQueryModifier(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, Scope $scope): bool
    {
        $method = $this->methodName($node, $scope);

        return $method !== null && in_array($method, self::QUERY_MODIFIERS, true) && $this->nativeReceiver($this->receiverType($node, $scope), [QueryBuilder::class], $method);
    }

    private function plainQueryModifier(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, Scope $scope): bool
    {
        return $this->nativeQueryModifier($node, $scope) && array_all($node->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope));
    }

    private function plainArgument(Node\Expr $value, Scope $scope): bool
    {
        if ($value instanceof Node\Expr\Array_) {
            return array_all($value->items, fn (Node\ArrayItem $item): bool => ! $item->unpack && ! $item->byRef && ($item->key === null || $this->plainArgument($item->key, $scope)) && $this->plainArgument($item->value, $scope));
        }
        if ($value instanceof Node\Scalar || $value instanceof Node\Expr\ConstFetch || $value instanceof Node\Expr\ClassConstFetch || $value instanceof Node\Expr\Variable) {
            $type = $scope->getNativeType($value);

            return $type->isScalar()->yes() || $type->isNull()->yes();
        }

        return false;
    }

    /** @param list<string> $native */
    private function nativeReceiver(Type $type, array $native, string $method): bool
    {
        $names = $type->getObjectClassNames();
        if (count($names) !== 1) {
            return false;
        }
        $name = $names[0];
        if (in_array($name, $native, true)) {
            return true;
        }
        if (! $this->reflectionProvider->hasClass($name)) {
            return false;
        }
        $class = $this->reflectionProvider->getClass($name);
        if ($class->isInterface()) {
            return false;
        }
        $allowed = $native;
        if (in_array(ConnectionInterface::class, $native, true) || in_array(Connection::class, $native, true)) {
            $allowed[] = Connection::class;
        }

        return $class->hasNativeMethod($method) && in_array($class->getNativeMethod($method)->getDeclaringClass()->getName(), $allowed, true);
    }

    private function exactNativeSqlReceiver(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        if ($node instanceof Node\Expr\StaticCall || ! $node->var instanceof Node\Expr\New_ || ! $node->var->class instanceof Node\Name) {
            return false;
        }

        return in_array($scope->resolveName($node->var->class), [
            Connection::class,
            MariaDbConnection::class,
            MySqlConnection::class,
            PostgresConnection::class,
            SQLiteConnection::class,
            SqlServerConnection::class,
        ], true);
    }

    private function resourceName(Node\Expr $value, bool $database, Scope $scope): ?string
    {
        $name = $this->constantString($scope->getNativeType($value));

        return $name !== null && preg_match('/^[A-Za-z0-9_.:-]+$/D', $name) === 1 ? ($database ? 'table:' : 'store:').$name : null;
    }

    /**
     * @param  Scope&DependencyTracker  $scope
     * @return array{class: string, resource: ?string, exact: bool, connection: bool, configKeys: list<string>}|null
     */
    private function modelResource(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?array
    {
        $receiver = $this->receiverType($node, $scope);
        $class = null;
        $exact = false;
        $explicitTable = null;
        $staticRoot = ! $node instanceof Node\Expr\StaticCall && $receiver->getObjectClassNames() === [EloquentBuilder::class] ? $this->staticModelRoot($node, $scope) : null;
        if ($staticRoot !== null) {
            $class = $staticRoot['class'];
            $exact = $staticRoot['safe'];
        } elseif ($this->isA($receiver, [Relation::class])) {
            $class = $this->genericModelClass($receiver, Relation::class, 'TRelatedModel');
            if ($class === null) {
                return null;
            }
        } elseif ($this->isA($receiver, [Model::class])) {
            $classes = $receiver->getObjectClassNames();
            if (count($classes) !== 1) {
                return null;
            }
            $class = $classes[0];
            if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && in_array($node->class->toLowerString(), ['self', 'parent', 'static'], true)) {
                $class = $scope->getClassReflection()?->getName() ?? $class;
            }
            if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && ! in_array($node->class->toLowerString(), ['static', 'parent', 'self'], true)) {
                $exact = true;
            } elseif (! $node instanceof Node\Expr\StaticCall) {
                $fresh = $this->freshModelRoot($node->var, $scope) ?? $this->localFreshModelRoot($node, $scope);
                if ($fresh !== null && $fresh['class'] === $class) {
                    $exact = true;
                    $explicitTable = $fresh['table'];
                }
            }
        } elseif ($this->isA($receiver, [EloquentBuilder::class])) {
            $class = $this->genericModelClass($receiver, EloquentBuilder::class, 'TModel');
            if ($class === null) {
                return null;
            }
        } else {
            return null;
        }
        $scope->trackClassDependency($class);
        if ($class === Model::class || ! $this->isA(new ObjectType($class), [Model::class]) || ! $this->reflectionProvider->hasClass($class)) {
            return null;
        }
        $reflection = $this->reflectionProvider->getClass($class);
        foreach ([$reflection, ...$reflection->getParents(), ...$reflection->getTraits(true)] as $ancestor) {
            $file = $ancestor->getFileName();
            if ($file !== null) {
                $scope->trackFileDependency($file);
            }
        }
        if (! array_key_exists($class, $this->tables)) {
            $this->tables[$class] = $this->modelTableInfo($reflection);
            $this->tableConfigKeys[$class] = $this->modelTableConfigKeys($reflection);
        }
        $info = $this->tables[$class];
        $methodName = $this->methodName($node, $scope);
        $operationNative = $methodName !== null && ($staticRoot !== null
            ? $this->nativeOperation(EloquentBuilder::class, $methodName, [EloquentBuilder::class])
            : $this->nativeModelOperation($reflection, $methodName, $node instanceof Node\Expr\StaticCall));

        $table = $info['table'] ?? null;
        $tableExact = $info['tableExact'] ?? false;
        if ($explicitTable !== null && ($info['nativeAccessor'] ?? false)) {
            $table = $explicitTable;
            $tableExact = true;
            $exact = $this->nativeOperation($class, 'setTable', [Model::class]);
        }

        return ['class' => $class, 'resource' => $table, 'exact' => $exact && $table !== null && $tableExact && ($info['exactModel'] ?? false) && $operationNative, 'connection' => $info['connection'] ?? false, 'configKeys' => $this->tableConfigKeys[$class]];
    }

    private function nativeModelOperation(ClassReflection $model, string $method, bool $static): bool
    {
        if ($model->hasNativeMethod($method)) {
            $native = $model->getNativeMethod($method);

            return $native->getDeclaringClass()->getName() === Model::class && (! $static || $native->isStatic());
        }

        return $this->nativeOperation($model->getName(), '__call', [Model::class])
            && (! $static || $this->nativeOperation($model->getName(), '__callStatic', [Model::class]))
            && $this->nativeOperation(EloquentBuilder::class, $method, [EloquentBuilder::class]);
    }

    /** @param list<string> $declaring */
    private function nativeOperation(string $class, string $method, array $declaring): bool
    {
        if (! $this->reflectionProvider->hasClass($class)) {
            return false;
        }
        $reflection = $this->reflectionProvider->getClass($class);

        return $reflection->hasNativeMethod($method) && in_array($reflection->getNativeMethod($method)->getDeclaringClass()->getName(), $declaring, true);
    }

    private function genericModelClass(Type $type, string $ancestor, string $template): ?string
    {
        $reflections = $type->getObjectClassReflections();
        if (count($reflections) !== 1) {
            return null;
        }
        $ancestorReflection = $reflections[0]->getAncestorWithClassName($ancestor);
        if ($ancestorReflection === null) {
            return null;
        }
        $templateType = $ancestorReflection->getPossiblyIncompleteActiveTemplateTypeMap()->getType($template);
        if ($templateType === null) {
            return null;
        }
        $names = $templateType->getObjectClassNames();

        return count($names) === 1 ? $names[0] : null;
    }

    /** @return array{class: string, table: ?string}|null */
    private function freshModelRoot(Node\Expr $expression, Scope $scope): ?array
    {
        $table = null;
        if ($expression instanceof Node\Expr\MethodCall && $this->methodName($expression, $scope) === 'settable' && ! $expression->isFirstClassCallable() && count($expression->args) === 1) {
            $argument = $this->targetArgument($expression, 'table');
            $table = $argument === null || ! $argument->value instanceof Node\Scalar\String_ ? null : $this->resourceName($argument->value, true, $scope);
            if ($table === null) {
                return null;
            }
            $expression = $expression->var;
        }
        if (! $expression instanceof Node\Expr\New_ || ! $expression->class instanceof Node\Name || $expression->args !== [] || in_array($expression->class->toLowerString(), ['self', 'parent', 'static'], true)) {
            return null;
        }

        return ['class' => $scope->resolveName($expression->class), 'table' => $table];
    }

    /** @return array{class: string, table: ?string}|null */
    private function localFreshModelRoot(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, Scope $scope): ?array
    {
        if ($node->args !== []) {
            return null;
        }
        $local = $this->localReceiver($node, $scope);
        if ($local === null) {
            return null;
        }
        $fresh = $this->freshModelRoot($local['root'], $scope);
        if ($fresh === null) {
            return null;
        }
        foreach ($local['steps'] as $step) {
            if ($this->methodName($step, $scope) !== 'settable' || $step->isFirstClassCallable() || count($step->args) !== 1) {
                return null;
            }
            $argument = $this->targetArgument($step, 'table');
            if ($argument === null || ! $argument->value instanceof Node\Scalar\String_) {
                return null;
            }
            $table = $this->resourceName($argument->value, true, $scope);
            if ($table === null) {
                return null;
            }
            $fresh['table'] = $table;
        }

        return $fresh;
    }

    /** @return array{root: Node\Expr, steps: list<Node\Expr\MethodCall>}|null */
    private function localReceiver(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, Scope $scope): ?array
    {
        if ($scope->isInTrait() || $scope->isInAnonymousFunction() || ! $node->var instanceof Node\Expr\Variable || ! is_string($node->var->name) || $node->getStartFilePos() < 0 || $node->getEndFilePos() < 0) {
            return null;
        }
        $variable = $node->var->name;
        if (in_array($variable, ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'], true)) {
            return null;
        }
        foreach (new NodeFinder()->findInstanceOf($this->sourceNodes($scope->getFile()), Node\Stmt\ClassMethod::class) as $method) {
            if ($method->name->toString() !== $scope->getFunctionName() || $method->stmts === null || array_any($method->params, static fn (Node\Param $parameter): bool => $parameter->var instanceof Node\Expr\Variable && $parameter->var->name === $variable)) {
                continue;
            }
            $first = $method->stmts[0] ?? null;
            if (! $first instanceof Node\Stmt\Expression || ! $first->expr instanceof Node\Expr\Assign || ! $first->expr->var instanceof Node\Expr\Variable || $first->expr->var->name !== $variable) {
                continue;
            }
            $steps = [];
            foreach (array_slice($method->stmts, 1) as $statement) {
                if (! $statement instanceof Node\Stmt\Expression || ! $statement->expr instanceof Node\Expr\MethodCall || ! $statement->expr->var instanceof Node\Expr\Variable || $statement->expr->var->name !== $variable) {
                    break;
                }
                $expression = $statement->expr;
                if ($expression->getStartFilePos() === $node->getStartFilePos() && $expression->getEndFilePos() === $node->getEndFilePos()) {
                    return ['root' => $first->expr->expr, 'steps' => $steps];
                }
                $steps[] = $expression;
            }
        }

        return null;
    }

    /**
     * @param  Scope&DependencyTracker  $scope
     * @return array{model: string, relation: string, table: ?string, config_keys: list<string>}|null
     */
    private function pivotEvidence(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Expr\StaticCall || ! $node->var instanceof Node\Expr\MethodCall || $node->var->isFirstClassCallable()) {
            return null;
        }
        $relation = $node->var;
        if (! $relation->name instanceof Node\Identifier) {
            return null;
        }
        $names = $scope->getType($relation->var)->getObjectClassNames();
        if (count($names) !== 1 || $names[0] === Model::class || ! $this->isA(new ObjectType($names[0]), [Model::class]) || ! $this->reflectionProvider->hasClass($names[0])) {
            return null;
        }
        $model = $this->reflectionProvider->getClass($names[0]);
        $method = $relation->name->toString();
        $scope->trackClassDependency($model->getName());
        foreach ([$model, ...$model->getParents(), ...$model->getTraits(true)] as $ancestor) {
            $file = $ancestor->getFileName();
            if ($file !== null) {
                $scope->trackFileDependency($file);
            }
        }
        $factory = $relation;
        if (! in_array(strtolower($method), ['belongstomany', 'morphtomany', 'morphedbymany'], true)) {
            if ($relation->args !== [] || ! $model->hasNativeMethod($method)) {
                return null;
            }
            $declaration = $this->effectiveMethodNode($model, $method);
            $statement = $declaration?->stmts[0] ?? null;
            if ($declaration === null || $declaration->params !== [] || count($declaration->stmts ?? []) !== 1 || ! $statement instanceof Node\Stmt\Return_) {
                return null;
            }
            $expression = $statement->expr;
            while ($expression instanceof Node\Expr\MethodCall && $expression->name instanceof Node\Identifier && in_array(strtolower($expression->name->toString()), ['withpivot', 'withtimestamps', 'orderbypivot', 'wherepivot', 'wherepivotin', 'wherepivotnull', 'using', 'as', 'withpivotvalue'], true)) {
                $expression = $expression->var;
            }
            if (! $expression instanceof Node\Expr\MethodCall || ! $expression->var instanceof Node\Expr\Variable || $expression->var->name !== 'this' || ! $expression->name instanceof Node\Identifier) {
                return null;
            }
            $factory = $expression;
        }
        if (! $factory->name instanceof Node\Identifier || $factory->isFirstClassCallable()) {
            return null;
        }
        $name = strtolower($factory->name->toString());
        if (! in_array($name, ['belongstomany', 'morphtomany', 'morphedbymany'], true) || ! $this->nativeOperation($model->getName(), $name, [Model::class])) {
            return null;
        }
        $argument = $this->targetArgumentFromArgs($factory->args, 'table', $name === 'belongstomany' ? 1 : 2);
        if ($argument === null) {
            return null;
        }
        $table = $argument->value instanceof Node\Scalar\String_ && preg_match('/^[A-Za-z0-9_.:-]+$/D', $argument->value->value) === 1 ? 'table:'.$argument->value->value : null;

        return ['model' => $model->getName(), 'relation' => $method, 'table' => $table, 'config_keys' => $this->configurationKeys([$argument->value])];
    }

    /**
     * @param  Scope&DependencyTracker  $scope
     * @return array{class: string, safe: bool}|null
     */
    private function staticModelRoot(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Expr\StaticCall) {
            return null;
        }
        $expression = $node->var;
        $safe = true;
        if ($expression instanceof Node\Expr\Variable) {
            $local = $this->localReceiver($node, $scope);
            if ($local === null) {
                return null;
            }
            $expression = $local['root'];
            $safe = array_all($local['steps'], fn (Node\Expr\MethodCall $step): bool => $this->safeBuilderModifier($step, $scope))
                && array_all($node->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope));
        }
        while ($expression instanceof Node\Expr\MethodCall || $expression instanceof Node\Expr\NullsafeMethodCall) {
            $safe = $safe && $this->safeBuilderModifier($expression, $scope);
            $expression = $expression->var;
        }
        if (! $expression instanceof Node\Expr\StaticCall || ! $expression->class instanceof Node\Name || in_array($expression->class->toLowerString(), ['static', 'parent', 'self'], true)) {
            return null;
        }
        $method = $this->methodName($expression, $scope);
        if ($method === null || ! in_array($method, self::STATIC_BUILDER_METHODS, true) || $expression->isFirstClassCallable()) {
            return null;
        }

        $class = $scope->resolveName($expression->class);

        return ['class' => $class, 'safe' => $safe && $this->nativeOperation($class, $method, [Model::class]) && (! $node->var instanceof Node\Expr\Variable || ($method === 'query' && $expression->args === []))];
    }

    private function safeBuilderModifier(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $expression, Scope $scope): bool
    {
        $method = $this->methodName($expression, $scope);

        return $method !== null && ! in_array($method, self::RETARGET_METHODS, true) && in_array($method, self::SAFE_BUILDER_MODIFIERS, true)
            && ! $expression->isFirstClassCallable()
            && $this->nativeOperation(EloquentBuilder::class, $method, [EloquentBuilder::class])
            && array_all($expression->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope));
    }

    /** @return array{table: ?string, exactModel: bool, tableExact: bool, nativeAccessor: bool, connection: bool}|null */
    private function modelTableInfo(ClassReflection $model): ?array
    {
        $exactModel = true;
        $connection = false;
        $table = null;
        $tableDecided = false;
        $accessorTable = null;
        $connectionDecided = false;
        $seenTraits = [];
        $first = true;
        foreach ([$model, ...$model->getParents()] as $reflection) {
            if ($reflection->getName() === Model::class) {
                break;
            }
            $class = $this->classLikeNode($reflection, Node\Stmt\Class_::class);
            if ($class === null) {
                return null;
            }
            $ownTable = $this->declaredProperty($class, 'table');
            if ($this->hasTableAttribute($class) && ! ($first && $ownTable !== null)) {
                return null;
            }
            $facts = $this->classLikeFacts($class, $exactModel, $connection);
            if ($facts === null) {
                return null;
            }
            $exactModel = $facts['exactModel'];
            $connection = $facts['connection'];
            $levels = [$class];
            foreach ($class->getTraitUses() as $traitUse) {
                if ($traitUse->adaptations !== []) {
                    $exactModel = false;
                }
                foreach ($this->traitFacts($traitUse, $seenTraits, $exactModel, $connection) as $trait) {
                    if ($trait === null) {
                        return null;
                    }
                    $levels[] = $trait['node'];
                    $exactModel = $trait['exactModel'];
                    $connection = $trait['connection'];
                }
            }
            foreach ($levels as $level) {
                $accessorTable ??= $this->literalTableAccessor($level);
                $touches = $this->declaredProperty($level, 'touches');
                if ($touches !== null && (! $touches['default'] instanceof Node\Expr\Array_ || $touches['default']->items !== [])) {
                    return null;
                }
            }
            if (! $tableDecided) {
                foreach ($levels as $level) {
                    $property = $this->declaredProperty($level, 'table');
                    if ($property === null) {
                        continue;
                    }
                    if (! $property['protected'] || $property['hooks'] || ! $property['default'] instanceof Node\Scalar\String_ || preg_match('/^[A-Za-z0-9_.:-]+$/D', $property['default']->value) !== 1) {
                        return null;
                    }
                    $table = 'table:'.$property['default']->value;
                    $tableDecided = true;

                    break;
                }
            }
            if (! $connectionDecided) {
                foreach ($levels as $level) {
                    $property = $this->declaredProperty($level, 'connection');
                    if ($property === null) {
                        continue;
                    }
                    $connectionDecided = true;
                    $default = $property['default'];
                    $connection = $connection || ! $property['protected'] || $property['hooks'] || ($default !== null && ! $default instanceof Node\Expr\ConstFetch);
                    if ($default instanceof Node\Expr\ConstFetch && strtolower($default->name->toString()) !== 'null') {
                        $connection = true;
                    }

                    break;
                }
            }
            $first = false;
        }
        if ($accessorTable !== null) {
            return ['table' => $accessorTable, 'exactModel' => $exactModel, 'tableExact' => true, 'nativeAccessor' => false, 'connection' => $connection];
        }
        $tableExact = $table !== null;
        if ($table === null) {
            if ($model->isAbstract() || ! class_exists(Str::class)) {
                return ['table' => null, 'exactModel' => $exactModel, 'tableExact' => false, 'nativeAccessor' => true, 'connection' => $connection];
            }
            $base = substr($model->getName(), (int) strrpos($model->getName(), '\\') + 1);
            $default = Str::snake(Str::pluralStudly($base));
            $table = preg_match('/^[A-Za-z0-9_.:-]+$/D', $default) === 1 ? 'table:'.$default : null;
        }

        return ['table' => $table, 'exactModel' => $exactModel, 'tableExact' => $tableExact, 'nativeAccessor' => true, 'connection' => $connection];
    }

    /**
     * @param  array<string, true>  $seenTraits
     * @return list<array{node: Node\Stmt\Trait_, exactModel: bool, connection: bool}|null>
     */
    private function traitFacts(Node\Stmt\TraitUse $traitUse, array &$seenTraits, bool $exactModel, bool $connection): array
    {
        $result = [];
        foreach ($traitUse->traits as $traitName) {
            $name = $traitName->toString();
            if (isset($seenTraits[strtolower($name)])) {
                continue;
            }
            $seenTraits[strtolower($name)] = true;
            if (! $this->reflectionProvider->hasClass($name)) {
                $result[] = null;

                continue;
            }
            $reflection = $this->reflectionProvider->getClass($name);
            $node = $this->classLikeNode($reflection, Node\Stmt\Trait_::class);
            if (! $node instanceof Node\Stmt\Trait_) {
                $result[] = null;

                continue;
            }
            $facts = $this->classLikeFacts($node, $exactModel, $connection);
            if ($facts === null) {
                $result[] = null;

                continue;
            }
            $exactModel = $facts['exactModel'];
            $connection = $facts['connection'];
            if (array_any($node->getTraitUses(), static fn (Node\Stmt\TraitUse $use): bool => $use->adaptations !== [])) {
                $exactModel = false;
            }
            $result[] = ['node' => $node, 'exactModel' => $exactModel, 'connection' => $connection];
            foreach ($node->getTraitUses() as $nested) {
                foreach ($this->traitFacts($nested, $seenTraits, $exactModel, $connection) as $entry) {
                    $result[] = $entry;
                    if ($entry !== null) {
                        $exactModel = $entry['exactModel'];
                        $connection = $entry['connection'];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return array{exactModel: bool, connection: bool}|null
     */
    private function classLikeFacts(Node\Stmt\ClassLike $node, bool $exactModel, bool $connection): ?array
    {
        if (! $this->reflectionProvider->hasClass(Model::class)) {
            return null;
        }
        $native = $this->reflectionProvider->getClass(Model::class);
        if ($node->attrGroups !== []) {
            $exactModel = false;
        }
        foreach ($node->getMethods() as $method) {
            $name = strtolower($method->name->toString());
            if ($name === 'gettable') {
                if ($this->literalTableAccessor($node) === null) {
                    return null;
                }

                continue;
            }
            if (in_array($name, ['getconnection', 'getconnectionname', 'getconnectionresolver', 'resolveconnection'], true)) {
                $connection = true;
            }
            if ($native->hasNativeMethod($name) || $method->attrGroups !== [] || str_starts_with($name, '__') || str_starts_with($name, 'initialize') || str_starts_with($name, 'boot') || str_starts_with($name, 'scope')) {
                $exactModel = false;
            }
        }
        foreach ($node->getProperties() as $property) {
            if ($property->hooks !== [] || $property->attrGroups !== []) {
                $exactModel = false;
            }
        }
        $builder = $this->declaredProperty($node, 'builder');
        if ($builder !== null && $builder['static']) {
            $exactModel = false;
        }

        return ['exactModel' => $exactModel, 'connection' => $connection];
    }

    private function literalTableAccessor(Node\Stmt\ClassLike $node): ?string
    {
        foreach ($node->getMethods() as $method) {
            if (strtolower($method->name->toString()) !== 'gettable') {
                continue;
            }
            $statement = $method->stmts[0] ?? null;
            if ($method->isPublic() && ! $method->isStatic() && $method->params === [] && $method->attrGroups === [] && count($method->stmts ?? []) === 1 && $statement instanceof Node\Stmt\Return_ && $statement->expr instanceof Node\Scalar\String_ && preg_match('/^[A-Za-z0-9_.:-]+$/D', $statement->expr->value) === 1) {
                return 'table:'.$statement->expr->value;
            }

            return null;
        }

        return null;
    }

    /** @return list<string> */
    private function modelTableConfigKeys(ClassReflection $model): array
    {
        $keys = [];
        foreach ([$model, ...$model->getParents()] as $reflection) {
            if ($reflection->getName() === Model::class || ! $reflection->hasNativeMethod('getTable')) {
                break;
            }
            $declaring = $reflection->getNativeMethod('getTable')->getDeclaringClass();
            if ($declaring->getName() !== $reflection->getName()) {
                continue;
            }
            $method = $this->effectiveMethodNode($reflection, 'getTable');
            if ($method === null) {
                break;
            }
            $statements = $method->stmts ?? [];
            $keys = [...$keys, ...$this->configurationKeys($statements)];
            $parentCall = new NodeFinder()->findFirst($statements, static fn (Node $node): bool => $node instanceof Node\Expr\StaticCall
                && $node->class instanceof Node\Name
                && $node->class->toLowerString() === 'parent'
                && $node->name instanceof Node\Identifier
                && $node->name->toLowerString() === 'gettable'
                && ! $node->isFirstClassCallable());
            if ($parentCall === null) {
                break;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    private function effectiveMethodNode(ClassReflection $model, string $method): ?Node\Stmt\ClassMethod
    {
        if (! $model->hasNativeMethod($method)) {
            return null;
        }
        $declaring = $model->getNativeMethod($method)->getDeclaringClass();
        $native = $declaring->getNativeReflection()->getMethod($method);
        $file = $native->getFileName();
        $line = $native->getStartLine();
        $matches = [];
        foreach ([$declaring, ...$declaring->getTraits(true)] as $reflection) {
            if ($reflection->getFileName() !== $file) {
                continue;
            }
            $node = $this->classLikeNode($reflection, $reflection->isTrait() ? Node\Stmt\Trait_::class : Node\Stmt\Class_::class);
            $declaration = $node?->getMethod($method);
            if ($declaration !== null && $declaration->getStartLine() <= $line && $declaration->getEndLine() >= $line) {
                $matches[] = $declaration;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param  array<Node>  $nodes
     * @return list<string>
     */
    private function configurationKeys(array $nodes): array
    {
        $keys = [];
        foreach (new NodeFinder()->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
            if ((! $call instanceof Node\Expr\FuncCall || ! $call->name instanceof Node\Name || strtolower($call->name->toString()) !== 'config')
                && (! $call instanceof Node\Expr\StaticCall || ! $call->class instanceof Node\Name || $call->class->toString() !== Config::class || ! $call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'get')) {
                continue;
            }
            if ($call->isFirstClassCallable()) {
                continue;
            }
            $argument = $this->targetArgumentFromArgs($call->getArgs(), 'key');
            if ($argument !== null && $argument->value instanceof Node\Scalar\String_ && preg_match('/^[A-Za-z0-9_.:-]+$/D', $argument->value->value) === 1) {
                $keys[] = $argument->value->value;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    private function hasTableAttribute(Node\Stmt\ClassLike $node): bool
    {
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $parts = explode('\\', $attribute->name->toString());

                if (end($parts) === 'Table') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param class-string<Node\Stmt\Class_|Node\Stmt\Trait_> $kind */
    private function classLikeNode(ClassReflection $reflection, string $kind): ?Node\Stmt\ClassLike
    {
        $file = $reflection->getFileName();
        if ($file === null || ! is_file($file)) {
            return null;
        }
        $ast = $this->sourceNodes($file);
        $found = new NodeFinder()->findFirst($ast, static fn (Node $node): bool => $node instanceof $kind && isset($node->namespacedName) && $node->namespacedName->toString() === $reflection->getName());

        return $found instanceof Node\Stmt\ClassLike ? $found : null;
    }

    /** @return list<Node> */
    private function sourceNodes(string $file): array
    {
        if (! array_key_exists($file, $this->sourceNodes)) {
            if (count($this->sourceNodes) >= 64) {
                array_shift($this->sourceNodes);
            }
            $contents = file_get_contents($file);
            $this->sourceNodes[$file] = $contents === false ? [] : array_values(new NodeTraverser(new NameResolver)->traverse($this->parser->parse($contents) ?? []));
        }

        return $this->sourceNodes[$file];
    }

    /** @return array{protected: bool, static: bool, hooks: bool, default: ?Node\Expr}|null */
    private function declaredProperty(Node\Stmt\ClassLike $node, string $name): ?array
    {
        foreach ($node->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === $name) {
                    return ['protected' => $property->isProtected(), 'static' => $property->isStatic(), 'hooks' => $property->hooks !== [], 'default' => $prop->default];
                }
            }
        }

        return null;
    }

    /** @param Scope&DependencyTracker $scope */
    private function runtimeRelativePath(Scope $scope): ?string
    {
        $file = str_replace('\\', '/', realpath($scope->getFile()) ?: $scope->getFile());
        if (! str_starts_with($file, $this->projectRoot.'/')) {
            return null;
        }
        $relative = substr($file, strlen($this->projectRoot) + 1);
        $auxiliary = Project::memberRelativePath($relative, $this->catalogs->members);
        if (! $this->isInRuntime($relative, $auxiliary) || $this->isExemptMigration($relative, $auxiliary, $scope)) {
            return null;
        }

        return $relative;
    }

    private function virtualOriginalCall(Node $node): Node\Expr\MethodCall|Node\Expr\StaticCall|null
    {
        if ($node::class !== MethodCallableNode::class && $node::class !== StaticMethodCallableNode::class) {
            return null;
        }

        return $node->getOriginalNode();
    }

    /** @param Scope&DependencyTracker $scope */
    private function markFirstClassReported(Node $node, Scope $scope, string $method): bool
    {
        $key = $scope->getFile().':'.$node->getLine().':'.$method.':'.spl_object_id($node);
        if (isset($this->reportedFirstClass[$key])) {
            return false;
        }
        $this->reportedFirstClass[$key] = true;

        return true;
    }

    /**
     * First-class MethodCall/StaticCall captures are dispatched by PHPStan as
     * virtual MethodCallableNode/StaticMethodCallableNode wrappers around the
     * original call node, which carries accurate source positions.
     *
     * @param  Scope&DependencyTracker  $scope
     * @return list<IdentifierRuleError>
     */
    private function firstClassCallFindings(Node\Expr\MethodCall|Node\Expr\StaticCall $call, Scope $scope): array
    {
        $method = $this->methodName($call, $scope);
        if ($method === null || ! in_array($method, self::REDIS_UNRESOLVED_METHODS, true)) {
            return [];
        }
        if (! $this->isA($this->receiverType($call, $scope), self::REDIS_RECEIVERS) && ! $this->isRedisPipelineCall($call, $scope)) {
            return [];
        }
        if (! $this->markFirstClassReported($call, $scope, $method)) {
            return [];
        }
        $relative = $this->runtimeRelativePath($scope);

        return $relative === null ? [] : $this->ownershipFindings([], $relative, $scope, unsupportedOperation: true);
    }

    /** @return array<array-key, Node\Expr>|null */
    private function literalArrayEntries(Node\Expr\Array_ $array): ?array
    {
        $byKey = [];
        foreach ($array->items as $item) {
            if ($item->unpack) {
                $entries = $item->value instanceof Node\Expr\Array_ ? $this->literalArrayEntries($item->value) : null;
                if ($entries === null) {
                    return null;
                }
                foreach ($entries as $key => $value) {
                    if (is_string($key)) {
                        $byKey[$key] = $value;
                    } elseif (isset($byKey[PHP_INT_MAX])) {
                        return null;
                    } else {
                        $byKey[] = $value;
                    }
                }

                continue;
            }
            if ($item->key === null) {
                if (isset($byKey[PHP_INT_MAX])) {
                    return null;
                }
                $byKey[] = $item->value;

                continue;
            }
            if ($item->key instanceof Node\Scalar\LNumber) {
                $literalKey = $item->key->value;
            } elseif ($item->key instanceof Node\Scalar\DNumber) {
                $literalKey = (int) $item->key->value;
            } elseif ($item->key instanceof Node\Expr\UnaryPlus && $item->key->expr instanceof Node\Scalar\LNumber) {
                $literalKey = $item->key->expr->value;
            } elseif ($item->key instanceof Node\Expr\UnaryMinus && $item->key->expr instanceof Node\Scalar\LNumber) {
                $literalKey = -$item->key->expr->value;
            } elseif ($item->key instanceof Node\Expr\UnaryPlus && $item->key->expr instanceof Node\Scalar\DNumber) {
                $literalKey = (int) $item->key->expr->value;
            } elseif ($item->key instanceof Node\Expr\UnaryMinus && $item->key->expr instanceof Node\Scalar\DNumber) {
                $literalKey = (int) -$item->key->expr->value;
            } elseif ($item->key instanceof Node\Scalar\String_) {
                $literalKey = $item->key->value;
            } elseif ($item->key instanceof Node\Expr\ConstFetch) {
                $literalKey = match (strtolower(ltrim($item->key->name->toCodeString(), '\\'))) {
                    'true' => 1,
                    'false' => 0,
                    'null' => '',
                    default => null,
                };
                if ($literalKey === null) {
                    return null;
                }
            } else {
                return null;
            }
            $byKey[$literalKey] = $item->value;
        }

        return $byKey;
    }

    /** @param Scope&DependencyTracker $scope */
    private function arrayCallableIsRedis(Node\Expr\Array_ $array, Scope $scope): bool
    {
        $byKey = $this->literalArrayEntries($array);
        if ($byKey === null || count($byKey) !== 2 || ! isset($byKey[0], $byKey[1]) || ! $byKey[1] instanceof Node\Scalar\String_ || ! in_array(strtolower($byKey[1]->value), self::REDIS_UNRESOLVED_METHODS, true)) {
            return false;
        }
        $receiver = $byKey[0];
        if ($this->isA($scope->getType($receiver), self::REDIS_RECEIVERS) || $this->isRedisPipelineReceiver($receiver, $scope)) {
            return true;
        }
        if ($receiver instanceof Node\Expr\ClassConstFetch && $receiver->class instanceof Node\Name) {
            return $this->isA(new ObjectType($scope->resolveName($receiver->class)), self::REDIS_RECEIVERS);
        }

        return $receiver instanceof Node\Scalar\String_ && str_starts_with(ltrim($receiver->value, '\\'), 'Illuminate\\') && $this->isA(new ObjectType(ltrim($receiver->value, '\\')), self::REDIS_RECEIVERS);
    }

    /**
     * @param  Scope&DependencyTracker  $scope
     * @return list<IdentifierRuleError>
     */
    private function indirectCallableFindings(Node\Expr\FuncCall $node, Scope $scope): array
    {
        $isRedisCallable = false;
        if ($node->name instanceof Node\Expr\Array_) {
            $isRedisCallable = $this->arrayCallableIsRedis($node->name, $scope);
        } elseif ($node->name instanceof Node\Name) {
            $function = strtolower($node->name->getLast());
            if (! in_array($function, ['call_user_func', 'call_user_func_array'], true)) {
                return [];
            }
            if (count($node->name->getParts()) > 1 && ! $node->name->isFullyQualified()) {
                return [];
            }
            $namespace = trim($scope->getNamespace() ?? '', '\\');
            $candidate = $node->name->isFullyQualified() ? strtolower(ltrim($node->name->toCodeString(), '\\')) : ($namespace === '' ? $function : strtolower($namespace.'\\'.$function));
            if ($node->name->isFullyQualified() && $candidate !== $function) {
                return [];
            }
            $resolvedAttribute = $node->name->getAttribute('resolvedName');
            $resolved = $resolvedAttribute instanceof Node\Name ? strtolower(ltrim($resolvedAttribute->toCodeString(), '\\')) : null;
            if ($resolved !== null && $resolved !== $function && $resolved !== $candidate) {
                return [];
            }
            if ($candidate !== $function && $this->reflectionProvider->hasFunction(new Node\Name\FullyQualified($candidate), null)) {
                return [];
            }
            $callback = null;
            $positional = [];
            foreach ($node->args as $argument) {
                if (! $argument instanceof Node\Arg) {
                    continue;
                }
                if ($argument->name !== null && strtolower($argument->name->toString()) === 'callback') {
                    $callback = $argument->value;
                } elseif ($argument->name === null) {
                    $positional[] = $argument->value;
                }
            }
            $callback ??= $positional[0] ?? null;
            $isRedisCallable = $callback instanceof Node\Expr\Array_ && $this->arrayCallableIsRedis($callback, $scope);
        }
        if (! $isRedisCallable) {
            return [];
        }
        $relative = $this->runtimeRelativePath($scope);

        return $relative === null ? [] : $this->ownershipFindings([], $relative, $scope, unsupportedOperation: true);
    }

    /** @param Scope&DependencyTracker $scope */
    private function isRedisPipelineReceiver(Node\Expr $receiver, Scope $scope): bool
    {
        $current = $receiver;
        if ($current instanceof Node\Expr\StaticCall && $current->name instanceof Node\Identifier && in_array(strtolower($current->name->toString()), ['multi', 'transaction', 'pipeline'], true) && $current->class instanceof Node\Name) {
            return $this->isA(new ObjectType($scope->resolveName($current->class)), self::REDIS_RECEIVERS);
        }
        while ($current instanceof Node\Expr\MethodCall || $current instanceof Node\Expr\NullsafeMethodCall) {
            $innerName = $current->name instanceof Node\Identifier ? strtolower($current->name->toString()) : null;
            if ($innerName !== null && in_array($innerName, ['multi', 'transaction', 'pipeline'], true)) {
                $base = $current->var;
                if ($base instanceof Node\Expr\StaticCall && $base->class instanceof Node\Name && $this->isA(new ObjectType($scope->resolveName($base->class)), self::REDIS_RECEIVERS)) {
                    return true;
                }
                if ($this->isA($scope->getType($base), self::REDIS_RECEIVERS)) {
                    return true;
                }
            }
            $current = $current->var;
            if ($current instanceof Node\Expr\StaticCall && $current->name instanceof Node\Identifier && in_array(strtolower($current->name->toString()), ['multi', 'transaction', 'pipeline'], true) && $current->class instanceof Node\Name && $this->isA(new ObjectType($scope->resolveName($current->class)), self::REDIS_RECEIVERS)) {
                return true;
            }
        }

        return false;
    }

    /** @param Scope&DependencyTracker $scope */
    private function isRedisPipelineCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): bool
    {
        if ($node instanceof Node\Expr\StaticCall) {
            return false;
        }
        $current = $node->var;
        if ($current instanceof Node\Expr\StaticCall && $current->name instanceof Node\Identifier && in_array(strtolower($current->name->toString()), ['multi', 'transaction', 'pipeline'], true) && $current->class instanceof Node\Name && $this->isA(new ObjectType($scope->resolveName($current->class)), self::REDIS_RECEIVERS)) {
            return true;
        }
        while ($current instanceof Node\Expr\MethodCall || $current instanceof Node\Expr\NullsafeMethodCall) {
            $innerName = $current->name instanceof Node\Identifier ? strtolower($current->name->toString()) : null;
            if ($innerName !== null && in_array($innerName, ['multi', 'transaction', 'pipeline'], true)) {
                $base = $current->var;
                if ($base instanceof Node\Expr\StaticCall && $base->class instanceof Node\Name && $this->isA(new ObjectType($scope->resolveName($base->class)), self::REDIS_RECEIVERS)) {
                    return true;
                }
                if ($this->isA($scope->getType($base), self::REDIS_RECEIVERS)) {
                    return true;
                }
            }
            $current = $current->var;
            if ($current instanceof Node\Expr\StaticCall && $current->name instanceof Node\Identifier && in_array(strtolower($current->name->toString()), ['multi', 'transaction', 'pipeline'], true) && $current->class instanceof Node\Name && $this->isA(new ObjectType($scope->resolveName($current->class)), self::REDIS_RECEIVERS)) {
                return true;
            }
        }

        return false;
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

    private function targetArgument(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, string $parameter): ?Node\Arg
    {
        return $this->targetArgumentFromArgs($node->args, $parameter);
    }

    /** @param array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args */
    private function targetArgumentFromArgs(array $args, string $parameter, int $position = 0): ?Node\Arg
    {
        $target = null;
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->unpack) {
                return null;
            }
            if ($arg->name?->toString() === $parameter || ($index === $position && $arg->name === null)) {
                if ($target !== null) {
                    return null;
                }
                $target = $arg;
            }
        }

        return $target;
    }
}
