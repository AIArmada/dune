<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;

final class ConfiguredTable
{
    /** @return list<string> */
    public static function resources(Node\Stmt\ClassMethod $method): array
    {
        if (! $method->isPublic() || $method->isStatic() || $method->params !== [] || count($method->stmts ?? []) !== 1) {
            return [];
        }
        $statement = $method->stmts[0];
        if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr\Match_) {
            return [];
        }
        $match = $statement->expr;
        $config = $match->cond;
        if (! $config instanceof Node\Expr\FuncCall || ! $config->name instanceof Node\Name || $config->name->toString() !== 'config' || count($config->args) !== 2) {
            return [];
        }
        [$key, $fallback] = $config->args;
        if (! $key instanceof Node\Arg || ! $fallback instanceof Node\Arg || $key->unpack || $fallback->unpack || $key->name !== null || $fallback->name !== null || ! $key->value instanceof Node\Scalar\String_ || ! $fallback->value instanceof Node\Scalar\String_ || preg_match('/^[A-Za-z0-9_.-]+$/D', $key->value->value) !== 1) {
            return [];
        }
        $resources = [];
        $rejectsUnknown = false;
        foreach ($match->arms as $arm) {
            if ($arm->conds === null) {
                if ($rejectsUnknown || ! $arm->body instanceof Node\Expr\Throw_) {
                    return [];
                }
                $rejectsUnknown = true;

                continue;
            }
            if (count($arm->conds) !== 1 || ! $arm->conds[0] instanceof Node\Scalar\String_ || ! $arm->body instanceof Node\Scalar\String_ || $arm->conds[0]->value !== $arm->body->value || preg_match('/^[A-Za-z0-9_.:-]+$/D', $arm->body->value) !== 1) {
                return [];
            }
            $resource = 'table:'.$arm->body->value;
            if (in_array($resource, $resources, true)) {
                return [];
            }
            $resources[] = $resource;
        }
        if (! $rejectsUnknown || ! in_array('table:'.$fallback->value->value, $resources, true)) {
            return [];
        }
        sort($resources, SORT_STRING);

        return $resources;
    }
}
