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
    private const array ROUTES = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match', 'resource', 'apiresource', 'resources', 'apiresources', 'singleton', 'apisingleton', 'redirect', 'permanentredirect', 'view', 'fallback'];

    private const array GROUP_KEYS = ['middleware' => 1, 'prefix' => 2, 'name' => 4, 'as' => 4];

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
            if ((! $call instanceof Node\Expr\StaticCall && ! $call instanceof Node\Expr\MethodCall) || ! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), self::ROUTES, true) || self::chain($call) === null) {
                continue;
            }

            $flags = 0;
            $parent = $call->getAttribute('parent');
            while ($parent instanceof Node) {
                if ($parent instanceof Node\Stmt\ClassMethod || $parent instanceof Node\Stmt\Function_) {
                    break;
                }
                if ($parent instanceof Node\Expr\Closure || $parent instanceof Node\Expr\ArrowFunction) {
                    $arg = $parent->getAttribute('parent');
                    $group = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
                    if (($group instanceof Node\Expr\StaticCall || $group instanceof Node\Expr\MethodCall) && $group->name instanceof Node\Identifier && strtolower($group->name->toString()) === 'group') {
                        $flags |= self::groupFlags($group);
                        if (self::chain($group) === null) {
                            break;
                        }
                    } else {
                        break;
                    }
                }
                $parent = $parent->getAttribute('parent');
            }
            if (! $insideRoutes || $flags !== 7) {
                $lines[] = $call->getStartLine();
            }
        }

        return array_values(array_unique($lines));
    }

    /** @return list<string>|null */
    private static function chain(Node\Expr\StaticCall|Node\Expr\MethodCall $call): ?array
    {
        $methods = [];
        while (true) {
            if (! $call->name instanceof Node\Identifier) {
                return null;
            }
            $methods[] = strtolower($call->name->toString());
            if ($call instanceof Node\Expr\StaticCall) {
                return $call->class instanceof Node\Name && in_array(strtolower($call->class->toString()), [strtolower(Route::class), 'route'], true) ? $methods : null;
            }
            if (! $call->var instanceof Node\Expr\StaticCall && ! $call->var instanceof Node\Expr\MethodCall) {
                return null;
            }
            $call = $call->var;
        }
    }

    private static function groupFlags(Node\Expr\StaticCall|Node\Expr\MethodCall $group): int
    {
        $methods = self::chain($group);
        if ($methods === null) {
            return 0;
        }
        $flags = 0;
        foreach ($methods as $method) {
            $flags |= self::GROUP_KEYS[$method] ?? 0;
        }
        if ($group instanceof Node\Expr\StaticCall) {
            foreach ($group->args as $index => $arg) {
                if (! $arg instanceof Node\Arg || $arg->unpack || ($arg->name?->toString() !== 'attributes' && ($index !== 0 || $arg->name !== null)) || ! $arg->value instanceof Node\Expr\Array_) {
                    continue;
                }
                foreach ($arg->value->items as $item) {
                    if ($item->key instanceof Node\Scalar\String_) {
                        $flags |= self::GROUP_KEYS[$item->key->value] ?? 0;
                    }
                }
            }
        }

        return $flags;
    }
}
