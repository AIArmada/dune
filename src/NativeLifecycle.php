<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;

final class NativeLifecycle
{
    public const array METHODS = ['save', 'delete', 'performdeleteonmodel'];

    public static function declaresLifecycle(Node\Stmt\Class_ $class): bool
    {
        foreach (self::METHODS as $name) {
            $method = $class->getMethod($name);
            if ($method !== null && ! $method->isStatic() && self::containsLifecycleCall($method->stmts ?? [], $name)) {
                return true;
            }
        }

        return false;
    }

    private static function containsLifecycleCall(mixed $node, string $method): bool
    {
        if (is_array($node)) {
            return array_any($node, static fn (mixed $child): bool => self::containsLifecycleCall($child, $method));
        }
        if (! $node instanceof Node || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike) {
            return false;
        }
        if ($node instanceof Node\Expr\StaticCall && self::isParentCall($node, $method)) {
            return true;
        }
        if ($node instanceof Node\Expr\MethodCall && self::isTransaction($node, $method)) {
            return true;
        }

        return array_any($node->getSubNodeNames(), static fn (string $name): bool => self::containsLifecycleCall($node->{$name}, $method));
    }

    public static function isParentCall(Node\Expr\StaticCall $call, string $method): bool
    {
        return $call->class instanceof Node\Name
            && $call->class->toLowerString() === 'parent'
            && $call->name instanceof Node\Identifier
            && $call->name->toLowerString() === $method
            && ! $call->isFirstClassCallable();
    }

    public static function isTransaction(Node\Expr\MethodCall $call, string $method): bool
    {
        return self::transactionParentCall($call, $method) !== null;
    }

    private static function transactionParentCall(Node\Expr\MethodCall $call, string $method): ?Node\Expr\StaticCall
    {
        if (! in_array($method, ['save', 'delete'], true) || ! $call->name instanceof Node\Identifier || $call->name->toLowerString() !== 'transaction' || ! $call->var instanceof Node\Expr\MethodCall || ! $call->var->name instanceof Node\Identifier || $call->var->name->toLowerString() !== 'getconnection' || ! $call->var->var instanceof Node\Expr\Variable || $call->var->var->name !== 'this' || $call->var->args !== [] || count($call->args) !== 1) {
            return null;
        }
        $argument = $call->args[0];
        if (! $argument instanceof Node\Arg || $argument->unpack || $argument->name !== null) {
            return null;
        }
        $callback = $argument->value;
        if ((! $callback instanceof Node\Expr\Closure && ! $callback instanceof Node\Expr\ArrowFunction) || $callback->static) {
            return null;
        }

        if ($callback instanceof Node\Expr\ArrowFunction) {
            return $callback->expr instanceof Node\Expr\StaticCall && self::isParentCall($callback->expr, $method) ? $callback->expr : null;
        }
        $matches = [];
        foreach ($callback->stmts as $statement) {
            $expression = match (true) {
                $statement instanceof Node\Stmt\Return_ => $statement->expr,
                $statement instanceof Node\Stmt\Expression => $statement->expr,
                default => null,
            };
            if ($expression instanceof Node\Expr\Assign) {
                $expression = $expression->expr;
            }
            if ($expression instanceof Node\Expr\StaticCall && self::isParentCall($expression, $method)) {
                $matches[] = $expression;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function inTransactionCallback(Parser $parser, string $file, Node\Expr\StaticCall $call, string $method, string $class): bool
    {
        $source = file_get_contents($file);
        if ($source === false) {
            return false;
        }
        $ast = $parser->parse($source) ?? [];
        $ast = new NodeTraverser(new NameResolver, new ParentConnectingVisitor)->traverse($ast);
        $matches = array_values(array_filter(new NodeFinder()->findInstanceOf($ast, Node\Expr\StaticCall::class), static function (Node\Expr\StaticCall $candidate) use ($call, $method): bool {
            if (! self::isParentCall($candidate, $method)) {
                return false;
            }

            return $call->getStartFilePos() >= 0
                ? $candidate->getStartFilePos() === $call->getStartFilePos() && $candidate->getEndFilePos() === $call->getEndFilePos()
                : $candidate->getStartLine() === $call->getStartLine() && $candidate->getEndLine() === $call->getEndLine();
        }));
        if (count($matches) !== 1) {
            return false;
        }
        for ($parent = $matches[0]->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Node\Stmt\ClassMethod || $parent instanceof Node\Stmt\ClassLike || $parent instanceof Node\Stmt\Function_) {
                return false;
            }
            if (! $parent instanceof Node\Expr\Closure && ! $parent instanceof Node\Expr\ArrowFunction) {
                continue;
            }
            $argument = $parent->getAttribute('parent');
            if (! $argument instanceof Node\Arg) {
                return false;
            }
            $transaction = $argument->getAttribute('parent');
            if (! $transaction instanceof Node\Expr\MethodCall || self::transactionParentCall($transaction, $method) !== $matches[0] || $transaction->args[0] !== $argument) {
                return false;
            }
            for ($enclosing = $transaction->getAttribute('parent'); $enclosing instanceof Node; $enclosing = $enclosing->getAttribute('parent')) {
                if ($enclosing instanceof Node\Stmt\ClassMethod) {
                    $owner = $enclosing->getAttribute('parent');

                    return ! $enclosing->isStatic()
                        && $enclosing->name->toLowerString() === $method
                        && $owner instanceof Node\Stmt\Class_
                        && isset($owner->namespacedName)
                        && $owner->namespacedName->toString() === $class;
                }
                if ($enclosing instanceof Node\Expr\Closure || $enclosing instanceof Node\Expr\ArrowFunction || $enclosing instanceof Node\Stmt\ClassLike || $enclosing instanceof Node\Stmt\Function_) {
                    return false;
                }
            }

            return false;
        }

        return false;
    }
}
