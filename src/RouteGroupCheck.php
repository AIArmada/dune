<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Support\Facades\Route;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;

final class RouteGroupCheck
{
    private const array ROUTES = [
        'get', 'post', 'put', 'patch', 'delete', 'options', 'query', 'any', 'match', 'addroute',
        'resource', 'apiresource', 'resources', 'apiresources', 'softdeletableresources',
        'singleton', 'apisingleton', 'singletons', 'apisingletons',
        'redirect', 'permanentredirect', 'view', 'fallback',
    ];

    private const array RESOURCE_ROUTES = [
        'resource', 'apiresource', 'resources', 'apiresources', 'softdeletableresources',
        'singleton', 'apisingleton', 'singletons', 'apisingletons',
    ];

    private const array FLUENT_GROUP_KEYS = ['middleware' => 1, 'prefix' => 2, 'name' => 4, 'as' => 4];

    private const array ARRAY_GROUP_KEYS = ['middleware' => 1, 'prefix' => 2, 'as' => 4];

    /**
     * @param  array<Node>  $ast
     * @return list<int>
     */
    public static function violations(array $ast, bool $insideRoutes = true): array
    {
        $ast = new NodeTraverser(new ParentConnectingVisitor)->traverse($ast);
        $finder = new NodeFinder;
        $lines = [];
        foreach ($finder->find($ast, static fn (Node $node): bool => $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\MethodCall) as $call) {
            if ((! $call instanceof Node\Expr\StaticCall && ! $call instanceof Node\Expr\MethodCall) || ! $call->name instanceof Node\Identifier) {
                continue;
            }
            $routeMethod = strtolower($call->name->toString());
            $routeChain = self::chain($call);
            if (! in_array($routeMethod, self::ROUTES, true) || $routeChain === null) {
                continue;
            }

            $flags = 0;
            $hasDynamicMiddleware = false;
            $hasDynamicExclusion = false;

            /** @var array<int|string, list<string|true>> $effectiveAdded */
            $effectiveAdded = [];
            /** @var array<int|string, list<string>> $effectiveRemoved */
            $effectiveRemoved = [];

            /** @var array<int|string, string> $registrarRemoved */
            $registrarRemoved = [];
            /** @var array<int|string, string|true> $registrarAdded */
            $registrarAdded = [];
            $hasRegistrarExcluded = false;
            $hasRegistrarMiddleware = false;
            foreach (array_reverse(array_slice($routeChain, 1)) as $chainCall) {
                if (! $chainCall->name instanceof Node\Identifier) {
                    continue;
                }
                $chainMethod = strtolower($chainCall->name->toString());
                if ($chainMethod === 'withoutmiddleware') {
                    $hasRegistrarExcluded = true;
                    self::collectExclusionEntries($chainCall->args, $registrarRemoved, $hasDynamicExclusion);
                } elseif ($chainMethod === 'middleware') {
                    $hasRegistrarMiddleware = true;
                    $registrarAdded = self::collectCallMiddlewareMap($chainCall->args, $hasDynamicMiddleware);
                } elseif ($chainMethod === 'attribute') {
                    self::collectAttributeCall($chainCall->args, $registrarAdded, $registrarRemoved, $hasRegistrarMiddleware, $hasRegistrarExcluded, $hasDynamicMiddleware, $hasDynamicExclusion);
                }
            }

            /** @var array<int|string, string> $actionRemoved */
            $actionRemoved = [];
            $actionExcludedIsScalar = false;
            /** @var array<string, array<int|string, string>> $actionRemovedFor */
            $actionRemovedFor = [];
            /** @var array<int|string, string|true> $actionAdded */
            $actionAdded = [];
            $actionMiddlewareIsScalar = false;
            /** @var array<string, array<int|string, string|true>> $actionMiddlewareFor */
            $actionMiddlewareFor = [];
            $hasActionExcludedKey = false;
            $hasActionMiddlewareKey = false;
            $hasOptionsOnly = false;
            /** @var list<string>|null $optionsOnly */
            $optionsOnly = null;
            /** @var list<string> $optionsExcept */
            $optionsExcept = [];
            $optionsCreatable = false;
            $optionsDestroyable = false;
            $isResource = in_array($routeMethod, self::RESOURCE_ROUTES, true);
            $actionParam = self::routeActionParameter($routeMethod);
            if ($actionParam !== null) {
                $actionArg = self::actionArgument($call->args, $actionParam['name'], $actionParam['position'], $hasDynamicExclusion);
                if ($actionArg !== null) {
                    if ($actionArg->value instanceof Node\Expr\Array_) {
                        self::extractActionExclusions(
                            $actionArg->value,
                            $actionRemoved,
                            $hasActionExcludedKey,
                            $actionExcludedIsScalar,
                            $actionRemovedFor,
                            $actionAdded,
                            $actionMiddlewareFor,
                            $hasActionMiddlewareKey,
                            $actionMiddlewareIsScalar,
                            $hasOptionsOnly,
                            $optionsOnly,
                            $optionsExcept,
                            $optionsCreatable,
                            $optionsDestroyable,
                            $hasDynamicExclusion,
                            $isResource,
                        );
                    } elseif ($isResource) {
                        $hasDynamicExclusion = true;
                    }
                }
            }

            /** @var list<Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall> $postCalls */
            $postCalls = [];
            $cursor = $call;
            $outer = $cursor->getAttribute('parent');
            while (($outer instanceof Node\Expr\MethodCall || $outer instanceof Node\Expr\NullsafeMethodCall) && $outer->var === $cursor) {
                $postCalls[] = $outer;
                $cursor = $outer;
                $outer = $cursor->getAttribute('parent');
            }

            $groups = [];
            $parent = $call->getAttribute('parent');
            while ($parent instanceof Node) {
                if ($parent instanceof Node\Stmt\ClassMethod || $parent instanceof Node\Stmt\Function_) {
                    break;
                }
                if ($parent instanceof Node\Expr\Closure || $parent instanceof Node\Expr\ArrowFunction) {
                    $arg = $parent->getAttribute('parent');
                    $group = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
                    if (($group instanceof Node\Expr\StaticCall || $group instanceof Node\Expr\MethodCall) && $group->name instanceof Node\Identifier && strtolower($group->name->toString()) === 'group') {
                        $groups[] = self::groupInfo($group);
                        if (self::chain($group) === null) {
                            break;
                        }
                    } else {
                        break;
                    }
                }
                $parent = $parent->getAttribute('parent');
            }

            foreach (array_reverse($groups) as $info) {
                $flags |= $info['flags'];
                $hasDynamicMiddleware = $hasDynamicMiddleware || $info['dynamicAdded'];
                $hasDynamicExclusion = $hasDynamicExclusion || $info['dynamicRemoved'];
                self::mergeRecursiveEntries($effectiveAdded, $info['added']);
                self::mergeRecursiveEntries($effectiveRemoved, $info['removed']);
            }

            if ($isResource) {
                $middlewareStripped = self::resourceMiddlewareStripped(
                    $routeMethod,
                    $effectiveAdded,
                    $effectiveRemoved,
                    $hasRegistrarMiddleware,
                    $registrarAdded,
                    $hasActionMiddlewareKey,
                    $actionAdded,
                    $actionMiddlewareIsScalar,
                    $actionMiddlewareFor,
                    $hasRegistrarExcluded,
                    $registrarRemoved,
                    $hasActionExcludedKey,
                    $actionRemoved,
                    $actionExcludedIsScalar,
                    $actionRemovedFor,
                    $hasOptionsOnly,
                    $optionsOnly,
                    $optionsExcept,
                    $optionsCreatable,
                    $optionsDestroyable,
                    $postCalls,
                    $hasDynamicExclusion,
                );
            } else {
                $routeInitialRemoved = $hasActionExcludedKey ? $actionRemoved : $registrarRemoved;
                $routeInitialAdded = $hasActionMiddlewareKey ? $actionAdded : $registrarAdded;
                self::mergeRecursiveEntries($effectiveRemoved, $routeInitialRemoved);
                self::mergeRecursiveEntries($effectiveAdded, $routeInitialAdded);

                foreach ($postCalls as $postCall) {
                    if (! $postCall->name instanceof Node\Identifier) {
                        continue;
                    }
                    $postMethod = strtolower($postCall->name->toString());
                    if ($postMethod === 'withoutmiddleware') {
                        $callMap = [];
                        self::collectExclusionEntries($postCall->args, $callMap, $hasDynamicExclusion);
                        self::mergeOverwriteEntries($effectiveRemoved, $callMap);
                    } elseif ($postMethod === 'middleware') {
                        if ($postCall->args === [] || (count($postCall->args) === 1 && $postCall->args[0] instanceof Node\Arg && ! $postCall->args[0]->unpack && (self::isNullLiteral($postCall->args[0]->value) || ($postCall->args[0]->value instanceof Node\Expr\Array_ && $postCall->args[0]->value->items === [])))) {
                            continue;
                        }
                        $callAdded = [];
                        if (! self::parseMiddlewareArgs($postCall->args, $callAdded, $hasDynamicMiddleware)) {
                            $hasDynamicExclusion = true;
                        }
                        self::mergeOverwriteEntries($effectiveAdded, $callAdded);
                    }
                }

                $middlewareStripped = self::hasMiddlewareCollision($effectiveAdded, $effectiveRemoved)
                    || self::stripsAllMiddleware($effectiveRemoved, self::literalMiddlewareList($effectiveAdded), $hasDynamicExclusion);
            }

            if (! $insideRoutes || $flags !== 7 || $middlewareStripped) {
                $lines[] = $call->getStartLine();
            }
        }

        return array_values(array_unique($lines));
    }

    /** @return list<Node\Expr\StaticCall|Node\Expr\MethodCall>|null */
    private static function chain(Node\Expr\StaticCall|Node\Expr\MethodCall $call): ?array
    {
        $calls = [];
        while (true) {
            if (! $call->name instanceof Node\Identifier) {
                return null;
            }
            $calls[] = $call;
            if ($call instanceof Node\Expr\StaticCall) {
                return $call->class instanceof Node\Name && in_array(strtolower($call->class->toString()), [strtolower(Route::class), 'route'], true) ? $calls : null;
            }
            if (! $call->var instanceof Node\Expr\StaticCall && ! $call->var instanceof Node\Expr\MethodCall) {
                return null;
            }
            $call = $call->var;
        }
    }

    /** @return array{flags: int, added: array<int|string, string|true>, removed: array<int|string, string>, dynamicAdded: bool, dynamicRemoved: bool} */
    private static function groupInfo(Node\Expr\StaticCall|Node\Expr\MethodCall $group): array
    {
        $calls = self::chain($group);
        if ($calls === null) {
            return ['flags' => 0, 'added' => [], 'removed' => [], 'dynamicAdded' => false, 'dynamicRemoved' => false];
        }
        $flags = 0;
        /** @var array<int|string, string|true> $added */
        $added = [];
        /** @var array<int|string, string> $removed */
        $removed = [];
        $dynamicAdded = false;
        $dynamicRemoved = false;
        $middlewareSeen = false;
        $prefixSeen = false;
        $nameSeen = false;
        foreach ($calls as $call) {
            if (! $call->name instanceof Node\Identifier) {
                continue;
            }
            $method = strtolower($call->name->toString());
            if ($method === 'withoutmiddleware') {
                continue;
            }
            if ($method === 'attribute') {
                $attrAdded = [];
                $attrRemoved = [];
                $attrHasAdded = false;
                $attrHasRemoved = false;
                $attrDynAdded = false;
                $attrDynRemoved = false;
                $attrAddedValid = true;
                self::collectAttributeCall($call->args, $attrAdded, $attrRemoved, $attrHasAdded, $attrHasRemoved, $attrDynAdded, $attrDynRemoved, $attrAddedValid);
                if ($attrHasAdded && ! $middlewareSeen) {
                    $middlewareSeen = true;
                    $added = $attrAdded;
                    $dynamicAdded = $attrDynAdded;
                    $flags |= $attrAddedValid ? 1 : 8;
                }

                continue;
            }
            $flag = self::FLUENT_GROUP_KEYS[$method] ?? 0;
            if ($flag === 0) {
                continue;
            }
            if ($method === 'middleware') {
                if ($middlewareSeen) {
                    continue;
                }
                $middlewareSeen = true;
                $callDynamic = false;
                $callAdded = [];
                $callValid = self::parseMiddlewareArgs($call->args, $callAdded, $callDynamic);
                $added = $callAdded;
                $dynamicAdded = $callDynamic;
                $flags |= $callValid ? $flag : 8;

                continue;
            }
            if ($method === 'prefix') {
                if ($prefixSeen) {
                    continue;
                }
                $prefixSeen = true;
            } elseif (in_array($method, ['name', 'as'], true)) {
                if ($nameSeen) {
                    continue;
                }
                $nameSeen = true;
            }
            $arg = $call->args[0] ?? null;
            $flags |= $arg instanceof Node\Arg && ! $arg->unpack && self::validAttribute($method, $arg->value, $added, $dynamicAdded) ? $flag : 8;
        }
        foreach (array_reverse($calls) as $call) {
            if (! $call->name instanceof Node\Identifier) {
                continue;
            }
            $callMethod = strtolower($call->name->toString());
            if ($callMethod === 'withoutmiddleware') {
                self::collectExclusionEntries($call->args, $removed, $dynamicRemoved);
            } elseif ($callMethod === 'attribute') {
                $dummyAdded = [];
                $dummyHasAdded = false;
                $dummyHasRemoved = false;
                $dummyDynAdded = false;
                self::collectAttributeCall($call->args, $dummyAdded, $removed, $dummyHasAdded, $dummyHasRemoved, $dummyDynAdded, $dynamicRemoved);
            }
        }
        if ($group instanceof Node\Expr\StaticCall) {
            foreach ($group->args as $index => $arg) {
                if (! $arg instanceof Node\Arg || $arg->unpack || ($arg->name?->toString() !== 'attributes' && ($index !== 0 || $arg->name !== null)) || ! $arg->value instanceof Node\Expr\Array_) {
                    continue;
                }
                $attrs = [];
                if (! self::resolveGroupAttributes($arg->value, $attrs)) {
                    $flags |= 8;

                    continue;
                }
                foreach ($attrs as $key => $value) {
                    if ($key === 'excluded_middleware') {
                        self::collectExclusionMapFromValue($value, $removed, $dynamicRemoved);

                        continue;
                    }
                    $flag = self::ARRAY_GROUP_KEYS[$key] ?? 0;
                    if ($flag !== 0) {
                        $flags |= self::validAttribute($key, $value, $added, $dynamicAdded) ? $flag : 8;
                    }
                }
            }
        }

        return [
            'flags' => $flags,
            'added' => $added,
            'removed' => $removed,
            'dynamicAdded' => $dynamicAdded,
            'dynamicRemoved' => $dynamicRemoved,
        ];
    }

    /**
     * @param  array<int|string, list<string|true>>  $effectiveAdded
     * @param  array<int|string, list<string>>  $effectiveRemoved
     */
    private static function hasMiddlewareCollision(array $effectiveAdded, array $effectiveRemoved): bool
    {
        return array_any($effectiveAdded, static fn (array $entries): bool => count($entries) > 1)
            || array_any($effectiveRemoved, static fn (array $entries): bool => count($entries) > 1);
    }

    /**
     * @param  array<int|string, list<string>>  $effectiveRemoved
     * @param  list<string>  $addedMiddleware
     */
    private static function stripsAllMiddleware(array $effectiveRemoved, array $addedMiddleware, bool $hasDynamicExclusion): bool
    {
        if ($hasDynamicExclusion) {
            return true;
        }
        $removedMiddleware = [];
        foreach ($effectiveRemoved as $entries) {
            array_push($removedMiddleware, ...$entries);
        }
        if ($removedMiddleware === []) {
            return false;
        }
        $removedSet = [];
        foreach ($removedMiddleware as $removed) {
            $removedSet[ltrim($removed, '\\')] = true;
        }
        $remaining = array_filter($addedMiddleware, static function (string $added) use ($removedSet): bool {
            $trimmed = ltrim($added, '\\');

            return ! isset($removedSet[$trimmed]) && ! isset($removedSet[self::normalizeMiddlewareName($trimmed)]);
        });

        return $remaining === [];
    }

    /**
     * @param  array<int|string, list<string|true>>  $effectiveAdded
     * @return list<string>
     */
    private static function literalMiddlewareList(array $effectiveAdded): array
    {
        $literals = [];
        foreach ($effectiveAdded as $entries) {
            foreach ($entries as $entry) {
                if (is_string($entry)) {
                    $literals[] = $entry;
                }
            }
        }

        return $literals;
    }

    /**
     * @template TValue of string|true
     *
     * @param  array<int|string, list<TValue>>  $target
     * @param  array<int|string, TValue>  $source
     */
    private static function mergeRecursiveEntries(array &$target, array $source): void
    {
        foreach ($source as $key => $value) {
            if (is_int($key)) {
                $target[] = [$value];
            } else {
                $target[$key][] = $value;
            }
        }
    }

    /**
     * @template TValue of string|true
     *
     * @param  array<int|string, list<TValue>>  $target
     * @param  array<int|string, TValue>  $source
     */
    private static function mergeOverwriteEntries(array &$target, array $source): void
    {
        foreach ($source as $key => $value) {
            if (is_int($key)) {
                $target[] = [$value];
            } else {
                $target[$key] = [$value];
            }
        }
    }

    /**
     * @param  array<int|string, list<string|true>>  $groupEffectiveAdded
     * @param  array<int|string, list<string>>  $groupEffectiveRemoved
     * @param  array<int|string, string|true>  $registrarAdded
     * @param  array<int|string, string|true>  $actionAdded
     * @param  array<string, array<int|string, string|true>>  $actionMiddlewareFor
     * @param  array<int|string, string>  $registrarRemoved
     * @param  array<int|string, string>  $actionRemoved
     * @param  array<string, array<int|string, string>>  $actionRemovedFor
     * @param  list<string>|null  $optionsOnly
     * @param  list<string>  $optionsExcept
     * @param  list<Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall>  $postCalls
     */
    private static function resourceMiddlewareStripped(
        string $routeMethod,
        array $groupEffectiveAdded,
        array $groupEffectiveRemoved,
        bool $hasRegistrarMiddleware,
        array $registrarAdded,
        bool $hasActionMiddlewareKey,
        array $actionAdded,
        bool $actionMiddlewareIsScalar,
        array $actionMiddlewareFor,
        bool $hasRegistrarExcluded,
        array $registrarRemoved,
        bool $hasActionExcludedKey,
        array $actionRemoved,
        bool $actionExcludedIsScalar,
        array $actionRemovedFor,
        bool $hasOptionsOnly,
        ?array $optionsOnly,
        array $optionsExcept,
        bool $optionsCreatable,
        bool $optionsDestroyable,
        array $postCalls,
        bool $hasDynamicExclusion,
    ): bool {
        $optionsMiddleware = $hasRegistrarMiddleware ? $registrarAdded : $actionAdded;
        $optionsMiddlewareSet = $hasRegistrarMiddleware || $hasActionMiddlewareKey;
        $optionsMiddlewareWasScalar = ! $hasRegistrarMiddleware && $hasActionMiddlewareKey && $actionMiddlewareIsScalar;
        $optionsExcluded = $hasRegistrarExcluded ? $registrarRemoved : $actionRemoved;
        $optionsExcludedWasScalar = ! $hasRegistrarExcluded && $hasActionExcludedKey && $actionExcludedIsScalar;
        $optionsMiddlewareFor = $actionMiddlewareFor;
        $optionsExcludedFor = $actionRemovedFor;
        /** @var list<array<int|string, string>> $dynamicExcludedFor */
        $dynamicExcludedFor = [];
        /** @var list<array<int|string, string|true>> $dynamicMiddlewareFor */
        $dynamicMiddlewareFor = [];
        $effectiveOnly = $hasOptionsOnly ? $optionsOnly : self::initialApiOnlyFilter($routeMethod);
        if (! $hasOptionsOnly && $effectiveOnly !== null && $optionsExcept !== []) {
            $effectiveOnly = array_values(array_diff($effectiveOnly, $optionsExcept));
        }

        foreach ($postCalls as $postCall) {
            if (! $postCall->name instanceof Node\Identifier) {
                continue;
            }
            $method = strtolower($postCall->name->toString());
            if ($method === 'withoutmiddleware') {
                $callMap = [];
                self::collectExclusionEntries($postCall->args, $callMap, $hasDynamicExclusion);
                $optionsExcluded = self::mergeFlatOptionMap($optionsExcluded, $callMap);
                $optionsExcludedWasScalar = false;
            } elseif ($method === 'withoutmiddlewarefor') {
                $methodsArg = self::actionArgument($postCall->args, 'methods', 0, $hasDynamicExclusion);
                $middlewareArg = self::actionArgument($postCall->args, 'middleware', 1, $hasDynamicExclusion);
                if ($methodsArg === null || $middlewareArg === null) {
                    $hasDynamicExclusion = true;

                    continue;
                }
                if (self::isNullLiteral($methodsArg->value)) {
                    continue;
                }
                $callMap = [];
                self::collectExclusionEntries([$middlewareArg], $callMap, $hasDynamicExclusion);
                $targets = self::collectLiteralStringList($methodsArg->value);
                if ($targets === null) {
                    $dynamicExcludedFor[] = $callMap;
                } else {
                    foreach ($targets as $target) {
                        $optionsExcludedFor[$target] = $callMap;
                    }
                }
            } elseif ($method === 'middleware') {
                $mwArg = self::actionArgument($postCall->args, 'middleware', 0, $hasDynamicExclusion);
                if ($mwArg === null) {
                    $hasDynamicExclusion = true;

                    continue;
                }
                $dummyDynamic = false;
                $parsed = [];
                if (! self::parseSingleResourceMiddleware($mwArg->value, $parsed, $dummyDynamic)) {
                    $hasDynamicExclusion = true;

                    continue;
                }
                $optionsMiddleware = $parsed;
                $optionsMiddlewareSet = true;
                $optionsMiddlewareWasScalar = false;
                foreach ($optionsMiddlewareFor as $forMethod => $existingFor) {
                    $optionsMiddlewareFor[$forMethod] = array_values(self::mergeFlatOptionMap($existingFor, $optionsMiddleware));
                }
                foreach ($dynamicMiddlewareFor as $dynIdx => $existingFor) {
                    $dynamicMiddlewareFor[$dynIdx] = array_values(self::mergeFlatOptionMap($existingFor, $optionsMiddleware));
                }
            } elseif ($method === 'middlewarefor') {
                $methodsArg = self::actionArgument($postCall->args, 'methods', 0, $hasDynamicExclusion);
                $middlewareArg = self::actionArgument($postCall->args, 'middleware', 1, $hasDynamicExclusion);
                if ($methodsArg === null || $middlewareArg === null || $optionsMiddlewareWasScalar) {
                    $hasDynamicExclusion = true;

                    continue;
                }
                if (self::isNullLiteral($methodsArg->value)) {
                    continue;
                }
                $dummyDynamic = false;
                $callMap = [];
                if (! self::parseSingleResourceMiddleware($middlewareArg->value, $callMap, $dummyDynamic)) {
                    $hasDynamicExclusion = true;

                    continue;
                }
                $stored = $optionsMiddlewareSet
                    ? array_values(self::mergeFlatOptionMap($optionsMiddleware, $callMap))
                    : $callMap;
                $targets = self::collectLiteralStringList($methodsArg->value);
                if ($targets === null) {
                    $dynamicMiddlewareFor[] = $stored;
                } else {
                    foreach ($targets as $target) {
                        $optionsMiddlewareFor[$target] = $stored;
                    }
                }
            } elseif ($method === 'only') {
                $effectiveOnly = self::collectMethodFilterArgs($postCall->args, $hasDynamicExclusion);
            } elseif ($method === 'except') {
                $optionsExcept = self::collectMethodFilterArgs($postCall->args, $hasDynamicExclusion) ?? [];
            } elseif ($method === 'creatable') {
                $optionsCreatable = true;
            } elseif ($method === 'destroyable') {
                $optionsDestroyable = true;
            }
        }

        if ($hasDynamicExclusion) {
            return true;
        }

        $activeMethods = self::resourceDefaultMethods($routeMethod, $optionsCreatable, $optionsDestroyable);
        if ($effectiveOnly !== null) {
            $activeMethods = array_values(array_intersect($activeMethods, $effectiveOnly));
        }
        if ($optionsExcept !== []) {
            $activeMethods = array_values(array_diff($activeMethods, $optionsExcept));
        }

        foreach ($activeMethods as $targetMethod) {
            $methodAdded = $optionsMiddlewareFor[$targetMethod] ?? $optionsMiddleware;
            $methodEffectiveAdded = $groupEffectiveAdded;
            self::mergeRecursiveEntries($methodEffectiveAdded, $methodAdded);

            $methodEffectiveRemoved = $groupEffectiveRemoved;
            if (isset($optionsExcludedFor[$targetMethod])) {
                if ($optionsExcludedWasScalar) {
                    return true;
                }
                $combinedExcluded = array_values(self::mergeFlatOptionMap($optionsExcluded, $optionsExcludedFor[$targetMethod]));
                self::mergeRecursiveEntries($methodEffectiveRemoved, $combinedExcluded);
            } else {
                self::mergeRecursiveEntries($methodEffectiveRemoved, $optionsExcluded);
            }

            if (self::hasMiddlewareCollision($methodEffectiveAdded, $methodEffectiveRemoved)
                || self::stripsAllMiddleware($methodEffectiveRemoved, self::literalMiddlewareList($methodEffectiveAdded), false)) {
                return true;
            }

            foreach ($dynamicExcludedFor as $dynExcluded) {
                if ($optionsExcludedWasScalar) {
                    return true;
                }
                $dynRemoved = $groupEffectiveRemoved;
                self::mergeRecursiveEntries($dynRemoved, array_values(self::mergeFlatOptionMap($optionsExcluded, $dynExcluded)));
                if (self::hasMiddlewareCollision($methodEffectiveAdded, $dynRemoved)
                    || self::stripsAllMiddleware($dynRemoved, self::literalMiddlewareList($methodEffectiveAdded), false)) {
                    return true;
                }
            }

            foreach ($dynamicMiddlewareFor as $dynAdded) {
                $dynEffectiveAdded = $groupEffectiveAdded;
                self::mergeRecursiveEntries($dynEffectiveAdded, $dynAdded);
                if (self::hasMiddlewareCollision($dynEffectiveAdded, $methodEffectiveRemoved)
                    || self::stripsAllMiddleware($methodEffectiveRemoved, self::literalMiddlewareList($dynEffectiveAdded), false)) {
                    return true;
                }
                foreach ($dynamicExcludedFor as $dynExcluded) {
                    $dynRemoved = $groupEffectiveRemoved;
                    self::mergeRecursiveEntries($dynRemoved, array_values(self::mergeFlatOptionMap($optionsExcluded, $dynExcluded)));
                    if (self::hasMiddlewareCollision($dynEffectiveAdded, $dynRemoved)
                        || self::stripsAllMiddleware($dynRemoved, self::literalMiddlewareList($dynEffectiveAdded), false)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return list<string>|null */
    private static function initialApiOnlyFilter(string $method): ?array
    {
        if (in_array($method, ['apiresource', 'apiresources'], true)) {
            return ['index', 'show', 'store', 'update', 'destroy'];
        }
        if (in_array($method, ['apisingleton', 'apisingletons'], true)) {
            return ['store', 'show', 'update', 'destroy'];
        }

        return null;
    }

    /**
     * @template TValue of string|true
     *
     * @param  array<int|string, TValue>  $base
     * @param  array<int|string, TValue>  $override
     * @return array<int|string, TValue>
     */
    private static function mergeFlatOptionMap(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_int($key)) {
                $base[] = $value;
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /** @return list<string> */
    private static function resourceDefaultMethods(string $method, bool $creatable, bool $destroyable): array
    {
        if (in_array($method, ['singleton', 'singletons', 'apisingleton', 'apisingletons'], true)) {
            $defaults = ['show', 'edit', 'update'];
            if ($creatable) {
                array_push($defaults, 'create', 'store', 'destroy');
            } elseif ($destroyable) {
                $defaults[] = 'destroy';
            }

            return $defaults;
        }

        return ['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'];
    }

    /**
     * @param  array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $args
     * @return list<string>|null
     */
    private static function collectMethodFilterArgs(array $args, bool &$hasDynamicExclusion): ?array
    {
        if ($args === []) {
            $hasDynamicExclusion = true;

            return null;
        }
        $first = $args[0];
        if (! $first instanceof Node\Arg || $first->unpack || ($first->name !== null && $first->name->toString() !== 'methods')) {
            $hasDynamicExclusion = true;

            return null;
        }
        foreach (array_slice($args, 1) as $extra) {
            if (! $extra instanceof Node\Arg || $extra->unpack || $extra->name !== null) {
                $hasDynamicExclusion = true;

                return null;
            }
        }
        if ($first->value instanceof Node\Expr\Array_) {
            return self::collectLiteralFilterArray($first->value);
        }
        if ($first->value instanceof Node\Scalar\String_ || self::isNullLiteral($first->value)) {
            $methods = [];
            foreach ($args as $arg) {
                if (! $arg instanceof Node\Arg || $arg->unpack) {
                    return null;
                }
                if ($arg->value instanceof Node\Scalar\String_) {
                    $methods[] = $arg->value->value;
                } elseif (! self::isNullLiteral($arg->value)) {
                    return null;
                }
            }

            return $methods;
        }

        return null;
    }

    /** @return list<string>|null */
    private static function collectMethodFilterExpr(Node\Expr $expr): ?array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return [$expr->value];
        }
        if ($expr instanceof Node\Expr\Array_) {
            return self::collectLiteralFilterArray($expr);
        }

        return null;
    }

    /** @return list<string>|null */
    private static function collectLiteralFilterArray(Node\Expr\Array_ $array): ?array
    {
        $items = [];
        if (! self::collectLiteralFilterItems($array, $items)) {
            return null;
        }

        return array_values(array_filter($items, is_string(...)));
    }

    /** @param array<int|string, string|null> $items */
    private static function collectLiteralFilterItems(Node\Expr\Array_ $array, array &$items): bool
    {
        foreach ($array->items as $item) {
            if ($item->unpack) {
                $sub = [];
                if (! $item->value instanceof Node\Expr\Array_ || ! self::collectLiteralFilterItems($item->value, $sub)) {
                    return false;
                }
                foreach ($sub as $subKey => $subValue) {
                    if (is_int($subKey)) {
                        $items[] = $subValue;
                    } else {
                        $items[$subKey] = $subValue;
                    }
                }

                continue;
            }
            $value = $item->value instanceof Node\Scalar\String_
                ? $item->value->value
                : (self::isNullLiteral($item->value) ? null : false);
            if ($value === false) {
                return false;
            }
            if ($item->key === null) {
                $items[] = $value;
            } elseif ($item->key instanceof Node\Scalar\String_ || $item->key instanceof Node\Scalar\Int_) {
                $key = array_key_first([$item->key->value => true]);
                $items[$key] = $value;
            } else {
                return false;
            }
        }

        return true;
    }

    /** @return list<string>|null */
    private static function collectLiteralStringList(Node\Expr $expr): ?array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return [$expr->value];
        }
        $values = self::collectLiteralStringArray($expr);

        return $values === null ? null : array_values($values);
    }

    /** @return array<int|string, string>|null */
    private static function collectLiteralStringArray(Node\Expr $expr): ?array
    {
        if (! $expr instanceof Node\Expr\Array_) {
            return null;
        }
        $values = [];
        foreach ($expr->items as $item) {
            if ($item->unpack) {
                $sub = self::collectLiteralStringArray($item->value);
                if ($sub === null) {
                    return null;
                }
                foreach ($sub as $subKey => $subVal) {
                    if (is_int($subKey)) {
                        $values[] = $subVal;
                    } else {
                        $values[$subKey] = $subVal;
                    }
                }

                continue;
            }
            if (! $item->value instanceof Node\Scalar\String_) {
                return null;
            }
            if ($item->key === null) {
                $values[] = $item->value->value;
            } elseif ($item->key instanceof Node\Scalar\String_ || $item->key instanceof Node\Scalar\Int_) {
                $key = array_key_first([$item->key->value => true]);
                $values[$key] = $item->value->value;
            } else {
                return null;
            }
        }

        return $values;
    }

    /** @param array<int|string, string|true> $entries */
    private static function parseSingleResourceMiddleware(Node\Expr $expr, array &$entries, bool &$hasDynamic): bool
    {
        if (self::isNullLiteral($expr)) {
            $entries = [];

            return true;
        }
        if ($expr instanceof Node\Expr\Array_) {
            return self::resolveMiddlewareArray($expr, $entries, $hasDynamic, true);
        }

        return self::validAttribute('middleware', $expr, $entries, $hasDynamic);
    }

    /** @return array{name: string, position: int}|null */
    private static function routeActionParameter(string $method): ?array
    {
        if (in_array($method, ['redirect', 'permanentredirect', 'view'], true)) {
            return null;
        }
        if (in_array($method, self::RESOURCE_ROUTES, true)) {
            $position = in_array($method, ['resource', 'apiresource', 'singleton', 'apisingleton'], true) ? 2 : 1;

            return ['name' => 'options', 'position' => $position];
        }
        $position = match ($method) {
            'match', 'addroute' => 2,
            'fallback' => 0,
            default => 1,
        };

        return ['name' => 'action', 'position' => $position];
    }

    /** @param array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args */
    private static function actionArgument(array $args, string $name, int $position, bool &$hasDynamicExclusion): ?Node\Arg
    {
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                $hasDynamicExclusion = true;

                return null;
            }
            if ($arg->name?->toString() === $name || ($arg->name === null && $index === $position)) {
                return $arg;
            }
        }

        return null;
    }

    /**
     * @param  array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $args
     * @param  array<int|string, string|true>  $entries
     */
    private static function parseMiddlewareArgs(array $args, array &$entries, bool &$hasDynamic): bool
    {
        if ($args === []) {
            return false;
        }
        if (count($args) === 1) {
            $arg = $args[0];

            return $arg instanceof Node\Arg && ! $arg->unpack && self::validAttribute('middleware', $arg->value, $entries, $hasDynamic);
        }
        $valid = true;
        $first = $args[0];
        if (! $first instanceof Node\Arg || $first->unpack || $first->value instanceof Node\Expr\Array_ || ! is_string(self::extractMiddlewareEntry($first->value))) {
            $valid = false;
        }
        foreach ($args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack || $arg->value instanceof Node\Expr\Array_ || ! self::validAttribute('middleware', $arg->value, $entries, $hasDynamic)) {
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * @param  array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $args
     * @return array<int|string, string|true>
     */
    private static function collectCallMiddlewareMap(array $args, bool &$hasDynamic): array
    {
        $entries = [];
        self::parseMiddlewareArgs($args, $entries, $hasDynamic);

        return $entries;
    }

    /**
     * @param  array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $args
     * @param  array<int|string, string|true>  $added
     * @param  array<int|string, string>  $removed
     */
    private static function collectAttributeCall(
        array $args,
        array &$added,
        array &$removed,
        bool &$hasAdded,
        bool &$hasRemoved,
        bool &$dynamicAdded,
        bool &$dynamicRemoved,
        bool &$addedValid = true,
    ): void {
        $keyArg = null;
        $valueArg = null;
        foreach ($args as $index => $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                $dynamicRemoved = true;

                return;
            }
            if ($arg->name?->toString() === 'key' || ($arg->name === null && $index === 0)) {
                $keyArg = $arg;
            } elseif ($arg->name?->toString() === 'value' || ($arg->name === null && $index === 1)) {
                $valueArg = $arg;
            }
        }
        if ($keyArg === null || ! $keyArg->value instanceof Node\Scalar\String_) {
            $dynamicRemoved = true;

            return;
        }
        if ($keyArg->value->value === 'withoutMiddleware') {
            $hasRemoved = true;
            if ($valueArg === null) {
                $dynamicRemoved = true;
            } else {
                self::collectExclusionEntries([$valueArg], $removed, $dynamicRemoved);
            }
        } elseif ($keyArg->value->value === 'middleware') {
            $hasAdded = true;
            $added = [];
            $addedValid = $valueArg !== null && self::parseMiddlewareArgs([$valueArg], $added, $dynamicAdded);
        }
    }

    /**
     * @param  array<int|string, string>  $removed
     * @param  array<string, array<int|string, string>>  $removedFor
     * @param  array<int|string, string|true>  $added
     * @param  array<string, array<int|string, string|true>>  $middlewareFor
     * @param  list<string>|null  $optionsOnly
     * @param  list<string>  $optionsExcept
     */
    private static function extractActionExclusions(
        Node\Expr\Array_ $array,
        array &$removed,
        bool &$hasExcludedKey,
        bool &$excludedIsScalar,
        array &$removedFor,
        array &$added,
        array &$middlewareFor,
        bool &$hasMiddlewareKey,
        bool &$middlewareIsScalar,
        bool &$hasOptionsOnly,
        ?array &$optionsOnly,
        array &$optionsExcept,
        bool &$optionsCreatable,
        bool &$optionsDestroyable,
        bool &$dynamicExclusion,
        bool $isResource,
    ): void {
        $attrs = [];
        if (! self::resolveActionAttributes($array, $attrs)) {
            $dynamicExclusion = true;

            return;
        }
        foreach ($attrs as $key => $value) {
            if ($key === 'excluded_middleware') {
                $hasExcludedKey = true;
                $excludedIsScalar = ! $value instanceof Node\Expr\Array_ && ! self::isNullLiteral($value);
                $removed = [];
                self::collectExclusionMapFromValue($value, $removed, $dynamicExclusion);
            } elseif ($isResource && $key === 'excluded_middleware_for') {
                $removedFor = [];
                if (self::isNullLiteral($value)) {
                    continue;
                }
                if (! $value instanceof Node\Expr\Array_) {
                    $dynamicExclusion = true;

                    continue;
                }
                $forAttrs = [];
                if (! self::resolveGroupAttributes($value, $forAttrs)) {
                    $dynamicExclusion = true;

                    continue;
                }
                foreach ($forAttrs as $forMethod => $forValue) {
                    if (self::isNullLiteral($forValue)) {
                        continue;
                    }
                    if (! $forValue instanceof Node\Expr\Array_) {
                        $dynamicExclusion = true;

                        continue;
                    }
                    $perAction = [];
                    self::collectExclusionMapFromValue($forValue, $perAction, $dynamicExclusion);
                    $removedFor[$forMethod] = $perAction;
                }
            } elseif ($key === 'middleware') {
                if (self::isNullLiteral($value)) {
                    $added = [];
                    $middlewareIsScalar = false;
                    if ($isResource) {
                        $hasMiddlewareKey = false;
                    } else {
                        $hasMiddlewareKey = true;
                        $dynamicExclusion = true;
                    }

                    continue;
                }
                $hasMiddlewareKey = true;
                $middlewareIsScalar = ! $value instanceof Node\Expr\Array_;
                $added = [];
                $dummyDynamic = false;
                if (! self::parseSingleResourceMiddleware($value, $added, $dummyDynamic)) {
                    $dynamicExclusion = true;
                }
            } elseif ($isResource && $key === 'middleware_for') {
                $middlewareFor = [];
                if (self::isNullLiteral($value)) {
                    continue;
                }
                if (! $value instanceof Node\Expr\Array_) {
                    $dynamicExclusion = true;

                    continue;
                }
                $forAttrs = [];
                if (! self::resolveGroupAttributes($value, $forAttrs)) {
                    $dynamicExclusion = true;

                    continue;
                }
                foreach ($forAttrs as $forMethod => $forValue) {
                    if (self::isNullLiteral($forValue)) {
                        continue;
                    }
                    $dummyDynamic = false;
                    $parsed = [];
                    if (! self::parseSingleResourceMiddleware($forValue, $parsed, $dummyDynamic)) {
                        $dynamicExclusion = true;

                        continue;
                    }
                    $middlewareFor[$forMethod] = $parsed;
                }
            } elseif ($isResource && $key === 'only') {
                $hasOptionsOnly = true;
                $optionsOnly = self::collectMethodFilterExpr($value);
            } elseif ($isResource && $key === 'except') {
                $optionsExcept = self::collectMethodFilterExpr($value) ?? [];
            } elseif ($isResource && $key === 'creatable') {
                $optionsCreatable = ! self::isNullLiteral($value);
            } elseif ($isResource && $key === 'destroyable') {
                $optionsDestroyable = ! self::isNullLiteral($value);
            }
        }
    }

    /** @param array<string, Node\Expr> $attributes */
    private static function resolveActionAttributes(Node\Expr\Array_ $array, array &$attributes): bool
    {
        foreach ($array->items as $item) {
            if ($item->unpack) {
                if (! $item->value instanceof Node\Expr\Array_ || ! self::resolveActionAttributes($item->value, $attributes)) {
                    return false;
                }

                continue;
            }
            if ($item->key === null || $item->key instanceof Node\Scalar\Int_) {
                continue;
            }
            if (! $item->key instanceof Node\Scalar\String_) {
                return false;
            }
            $attributes[$item->key->value] = $item->value;
        }

        return true;
    }

    /** @param array<int|string, string> $removed */
    private static function collectExclusionMapFromValue(Node\Expr $value, array &$removed, bool &$dynamicRemoved): void
    {
        if (self::isNullLiteral($value)) {
            return;
        }
        if ($value instanceof Node\Expr\Array_) {
            $entries = [];
            $entryDynamic = false;
            if (! self::resolveMiddlewareArray($value, $entries, $entryDynamic, true, false) || $entryDynamic) {
                $dynamicRemoved = true;
            } else {
                foreach ($entries as $entryKey => $entry) {
                    if (is_string($entry)) {
                        if (is_int($entryKey)) {
                            $removed[] = $entry;
                        } else {
                            $removed[$entryKey] = $entry;
                        }
                    }
                }
            }

            return;
        }
        $excluded = [];
        if (! self::validAttribute('middleware', $value, $excluded, $dynamicRemoved)) {
            $dynamicRemoved = true;
        } else {
            foreach ($excluded as $itemKey => $item) {
                if (is_string($item)) {
                    if (is_int($itemKey)) {
                        $removed[] = $item;
                    } else {
                        $removed[$itemKey] = $item;
                    }
                }
            }
        }
    }

    /**
     * @param  array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $args
     * @param  array<int|string, string>  $removed
     */
    private static function collectExclusionEntries(array $args, array &$removed, bool &$dynamicRemoved): void
    {
        $arg = self::actionArgument($args, 'middleware', 0, $dynamicRemoved);
        if ($arg === null) {
            $dynamicRemoved = true;

            return;
        }
        self::collectExclusionMapFromValue($arg->value, $removed, $dynamicRemoved);
    }

    private static function isNullLiteral(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\ConstFetch && strtolower($expr->name->toString()) === 'null';
    }

    /** @param array<int|string, string|true> $literals */
    private static function validAttribute(string $key, Node\Expr $value, array &$literals, bool &$hasDynamic): bool
    {
        if ($value instanceof Node\Expr\Array_) {
            if ($key !== 'middleware') {
                return false;
            }
            $entries = [];
            $entryDynamic = false;
            if (! self::resolveMiddlewareArray($value, $entries, $entryDynamic, false)) {
                return false;
            }
            foreach ($entries as $entryKey => $entry) {
                if (is_int($entryKey)) {
                    $literals[] = $entry;
                } else {
                    $literals[$entryKey] = $entry;
                }
            }
            if ($entryDynamic) {
                $hasDynamic = true;
            }

            return true;
        }
        $entry = self::extractMiddlewareEntry($value, $key === 'middleware');
        if ($entry === false) {
            return false;
        }
        if ($key !== 'middleware') {
            return $value instanceof Node\Scalar\String_ || $entry === true;
        }
        if (is_string($entry)) {
            $literals[] = $entry;

            return true;
        }
        $hasDynamic = true;

        return true;
    }

    /** @param array<int|string, string|true> $entries */
    private static function resolveMiddlewareArray(Node\Expr\Array_ $array, array &$entries, bool &$hasDynamic, bool $allowEmpty, bool $isMiddleware = true): bool
    {
        $rawEntries = [];
        if (! self::collectMiddlewareItems($array, $rawEntries)) {
            return false;
        }
        if ($rawEntries === []) {
            return $allowEmpty;
        }
        foreach ($rawEntries as $key => $expr) {
            if ($expr === true) {
                $hasDynamic = true;
                $entries[$key] = true;

                continue;
            }
            $entry = self::extractMiddlewareEntry($expr, $isMiddleware);
            if ($entry === false) {
                return false;
            }
            if ($entry === true) {
                $hasDynamic = true;
            }
            $entries[$key] = $entry;
        }

        return true;
    }

    /** @param array<int|string, Node\Expr|true> $rawEntries */
    private static function collectMiddlewareItems(Node\Expr\Array_ $array, array &$rawEntries): bool
    {
        foreach ($array->items as $item) {
            if ($item->unpack) {
                if ($item->value instanceof Node\Expr\Array_) {
                    $subEntries = [];
                    if (! self::collectMiddlewareItems($item->value, $subEntries)) {
                        return false;
                    }
                    foreach ($subEntries as $subKey => $subVal) {
                        if (is_int($subKey)) {
                            $rawEntries[] = $subVal;
                        } else {
                            $rawEntries[$subKey] = $subVal;
                        }
                    }
                } else {
                    if (array_any(array_keys($rawEntries), is_string(...))) {
                        return false;
                    }
                    $rawEntries[] = true;
                }

                continue;
            }
            if ($item->key === null) {
                $rawEntries[] = $item->value;
            } elseif ($item->key instanceof Node\Scalar\String_ || $item->key instanceof Node\Scalar\Int_) {
                $key = array_key_first([$item->key->value => true]);
                $rawEntries[$key] = $item->value;
            } else {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, Node\Expr> $attributes */
    private static function resolveGroupAttributes(Node\Expr\Array_ $array, array &$attributes): bool
    {
        foreach ($array->items as $item) {
            if ($item->unpack) {
                if (! $item->value instanceof Node\Expr\Array_ || ! self::resolveGroupAttributes($item->value, $attributes)) {
                    return false;
                }

                continue;
            }
            if (! $item->key instanceof Node\Scalar\String_) {
                return false;
            }
            $attributes[$item->key->value] = $item->value;
        }

        return true;
    }

    private static function extractMiddlewareEntry(Node\Expr $value, bool $isMiddleware = true): string|bool
    {
        if ($value instanceof Node\Expr\Array_) {
            return false;
        }
        if ($value instanceof Node\Scalar\String_) {
            $trimmed = trim($value->value);

            return $trimmed === '' || ($isMiddleware && ($value->value === '0' || $trimmed === '0')) ? false : $trimmed;
        }
        if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class') {
            return ltrim($value->class->toString(), '\\');
        }
        if ($value instanceof Node\Scalar\Int_ || $value instanceof Node\Scalar\Float_) {
            return false;
        }
        if ($value instanceof Node\Expr\ConstFetch && in_array(strtolower($value->name->toString()), ['true', 'false', 'null'], true)) {
            return false;
        }

        return true;
    }

    private static function normalizeMiddlewareName(string $name): string
    {
        return explode(':', ltrim($name, '\\'), 2)[0];
    }
}
