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
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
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

    private const array SCHEMA_RECEIVERS = [SchemaBuilder::class, Schema::class];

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

    /** @var array<string, ?string> */
    private array $tables = [];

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
        if ((! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall && ! $node instanceof Node\Expr\StaticCall) || $node->isFirstClassCallable()) {
            return [];
        }

        $method = $this->methodName($node, $scope);
        if ($method === null || ! in_array($method, [...self::DB_METHODS, ...self::STORE_METHODS, ...self::SCHEMA_METHODS, ...self::SQL_READS, ...self::SQL_EXECUTION], true)) {
            return [];
        }
        $file = str_replace('\\', '/', realpath($scope->getFile()) ?: $scope->getFile());
        if (! str_starts_with($file, $this->projectRoot.'/')) {
            return [];
        }
        $relative = substr($file, strlen($this->projectRoot) + 1);
        $auxiliary = Project::memberRelativePath($relative, $this->catalogs->members);
        if (! $this->isInRuntime($relative, $auxiliary) || $this->isExemptMigration($relative, $auxiliary, $scope)) {
            return [];
        }

        $type = $this->receiverType($node, $scope);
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

            return $this->ownershipFindings($table === null ? [] : ['table:'.$table], $relative, $scope, true, ! $this->requiresConnectionEvidence($node, $scope));
        }
        if ($database && in_array($method, self::DB_METHODS, true)) {
            $resource = null;
            $model = null;
            if (! in_array($method, self::UNRESOLVED_DB_METHODS, true) && ! $this->isA($type, [Relation::class, Factory::class])) {
                if ($this->nativeReceiver($type, [QueryBuilder::class], $method)) {
                    $resource = $this->literalResource($node, true, $scope);
                }
                $model = $resource === null ? $this->modelResource($node, $scope) : null;
                $resource ??= $model['resource'] ?? null;
            }

            $unresolvedConnection = $this->requiresConnectionEvidence($node, $scope);

            return $this->ownershipFindings($resource === null ? [] : [$resource], $relative, $scope, requiresRuntimeEvidence: $unresolvedConnection, confirmedTarget: ($model['exact'] ?? true) && ! $unresolvedConnection);
        }
        if ($store && in_array($method, self::STORE_METHODS, true)) {
            $resources = [];
            if (! in_array($method, self::UNRESOLVED_STORE_METHODS, true) && $this->nativeReceiver($type, [...self::STORE_RECEIVERS, CacheRepository::class, FilesystemAdapter::class], $method)) {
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

            return $this->ownershipFindings($resources, $relative, $scope);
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
     * @return list<IdentifierRuleError>
     */
    private function ownershipFindings(array $resources, string $relative, Scope $scope, bool $requiresRuntimeEvidence = false, bool $confirmedTarget = true): array
    {
        sort($resources, SORT_STRING);
        $class = $scope->getClassReflection()?->getName() ?? '<none>';
        $featureId = $this->catalogs->featureIdForPath($relative);
        $member = Project::memberForPath($relative, $this->catalogs->members);
        $domains = $this->catalogs->domainsForPath($relative);
        $unknown = $resources === [] || $domains === [] || $requiresRuntimeEvidence;
        foreach ($domains as $domain) {
            foreach ($resources as $resource) {
                $owner = $this->catalogs->resourcesForPath($resource, $relative)[$domain] ?? null;
                if ($owner === null) {
                    $unknown = true;

                    continue;
                }
                if ($featureId === $owner['feature_id']) {
                    continue;
                }
                if ($confirmedTarget && ($featureId !== null || $member !== $owner['member'])) {
                    return [RuleErrorBuilder::message('Durable resource '.$resource.' belongs to a different declared owner. Caller: '.$class.'. '.$this->describeOwners($resources, $relative).' Domain: '.$domain.'. Delegate confirmed foreign writes through the owning public API.')->identifier('architecture.writeOwner')->metadata(['resources' => $resources])->build()];
                }
                $unknown = true;
            }
        }
        if (! $unknown) {
            return [];
        }

        $message = 'Unresolved durable mutation'.($resources === [] ? ' of an unresolved resource' : ' of '.implode(', ', $resources)).'. Caller: '.$class.'.';
        if ($resources !== []) {
            $message .= ' '.$this->describeOwners($resources, $relative);
        }

        return [RuleErrorBuilder::message($message.' Verify the native operation with focused behavioral tests; do not rewrite it for static proof.')->identifier('architecture.writeOwner.unknown')->metadata(['resources' => $resources])->build()];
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
            if (! $database || $receiver instanceof Node\Expr\StaticCall || ! $this->plainQueryModifier($receiver, $scope)) {
                return null;
            }
            $receiver = $receiver->var;
        }

        return null;
    }

    private function plainQueryModifier(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, Scope $scope): bool
    {
        $method = $this->methodName($node, $scope);
        if ($method === null || ! in_array($method, self::QUERY_MODIFIERS, true) || ! $this->nativeReceiver($this->receiverType($node, $scope), [QueryBuilder::class], $method)) {
            return false;
        }

        return array_all($node->args, fn ($argument): bool => $argument instanceof Node\Arg && ! $argument->unpack && $this->plainArgument($argument->value, $scope));
    }

    private function plainArgument(Node\Expr $value, Scope $scope): bool
    {
        if ($value instanceof Node\Expr\Array_) {
            return array_all($value->items, fn (Node\ArrayItem $item): bool => ! $item->unpack && ! $item->byRef && ($item->key === null || $this->plainArgument($item->key, $scope)) && $this->plainArgument($item->value, $scope));
        }
        if ($value instanceof Node\Scalar || $value instanceof Node\Expr\ConstFetch || $value instanceof Node\Expr\ClassConstFetch || $value instanceof Node\Expr\Variable) {
            $type = $scope->getType($value);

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

        return $class->hasNativeMethod($method) && in_array($class->getNativeMethod($method)->getDeclaringClass()->getName(), [...$native, Connection::class], true);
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
     * @return array{resource: string, exact: bool}|null
     */
    private function modelResource(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?array
    {
        $receiver = $this->receiverType($node, $scope);
        $classes = $receiver->getObjectClassNames();
        if (count($classes) !== 1) {
            return null;
        }
        $class = $classes[0];
        $exact = $node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && ! in_array($node->class->toLowerString(), ['static', 'parent', 'self'], true);
        if (! $node instanceof Node\Expr\StaticCall && $node->var instanceof Node\Expr\New_ && $node->var->class instanceof Node\Name && $node->var->class->toLowerString() !== 'static') {
            $exact = true;
        }
        if (! $node instanceof Node\Expr\StaticCall && $node->var instanceof Node\Expr\StaticCall && $node->var->class instanceof Node\Name && in_array($this->methodName($node->var, $scope), ['query', 'on'], true) && $this->isA($receiver, [EloquentBuilder::class])) {
            $class = $scope->resolveName($node->var->class);
            $exact = ! in_array($node->var->class->toLowerString(), ['static', 'parent', 'self'], true);
        }
        $scope->trackClassDependency($class);
        if (! $this->isA(new ObjectType($class), [Model::class]) || ! $this->reflectionProvider->hasClass($class)) {
            return null;
        }
        $reflection = $this->reflectionProvider->getClass($class);
        if (! $exact && ! $reflection->isFinal()) {
            return null;
        }
        foreach ([$reflection, ...$reflection->getParents()] as $ancestor) {
            if ($ancestor->getName() === Model::class) {
                break;
            }
            $file = $ancestor->getFileName();
            if ($file !== null) {
                $scope->trackFileDependency($file);
            }
        }
        if (! array_key_exists($class, $this->tables)) {
            $this->tables[$class] = $this->declaredModelTable($reflection);
        }

        $resource = $this->tables[$class];

        return $resource === null ? null : ['resource' => $resource, 'exact' => $exact];
    }

    private function declaredModelTable(ClassReflection $model): ?string
    {
        $classes = [$model, ...$model->getParents()];
        $table = null;
        foreach ($classes as $reflection) {
            if ($reflection->getName() === Model::class) {
                return $table;
            }
            $file = $reflection->getFileName();
            if ($file === null || ! is_file($file)) {
                return null;
            }
            $contents = file_get_contents($file);
            if ($contents === false) {
                return null;
            }
            $ast = new NodeTraverser(new NameResolver)->traverse($this->parser->parse($contents) ?? []);
            $class = new NodeFinder()->findFirst($ast, static fn (Node $node): bool => $node instanceof Node\Stmt\Class_ && isset($node->namespacedName) && $node->namespacedName->toString() === $reflection->getName());
            if (! $class instanceof Node\Stmt\Class_ || $class->getMethods() !== [] || $class->getTraitUses() !== []) {
                return null;
            }
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    $name = $prop->name->toString();
                    if ($name === 'touches' && (! $prop->default instanceof Node\Expr\Array_ || $prop->default->items !== [])) {
                        return null;
                    }
                    if ($name !== 'table') {
                        continue;
                    }
                    if (! $property->isProtected() || $property->hooks !== [] || ! $prop->default instanceof Node\Scalar\String_ || preg_match('/^[A-Za-z0-9_.:-]+$/D', $prop->default->value) !== 1) {
                        return null;
                    }
                    $table ??= 'table:'.$prop->default->value;
                }
            }
        }

        return null;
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
    private function targetArgumentFromArgs(array $args, string $parameter): ?Node\Arg
    {
        $target = null;
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->unpack) {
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
}
