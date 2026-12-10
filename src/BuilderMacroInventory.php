<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RuntimeException;

final class BuilderMacroInventory
{
    /**
     * @param  list<string>|null  $contextMembers
     * @return array<string, true>
     */
    public static function names(Project $project, ?array $contextMembers = null): array
    {
        $names = [];
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $members = $project->memberDirectories();
        foreach ($project->paths() as $path) {
            if ($contextMembers !== null && ! in_array(Project::memberForPath($path, $members), $contextMembers, true)) {
                continue;
            }
            if (preg_match('~(^|/)tests$~D', $path) === 1) {
                continue;
            }
            foreach ($project->phpFiles($path) as $file) {
                $source = file_get_contents($project->root.'/'.$file);
                if ($source === false) {
                    throw new RuntimeException('Cannot read builder macro source: '.$file);
                }
                if (stripos($source, 'macro') === false && stripos($source, 'mixin') === false) {
                    continue;
                }
                $ast = $parser->parse($source) ?? [];
                foreach ($finder->findInstanceOf($ast, Node\Expr\CallLike::class) as $call) {
                    if ((! $call instanceof Node\Expr\StaticCall && ! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\NullsafeMethodCall) || ! $call->name instanceof Node\Identifier) {
                        continue;
                    }
                    $method = $call->name->toLowerString();
                    if (! in_array($method, ['macro', 'mixin'], true)) {
                        continue;
                    }
                    $arg = $call->args[0] ?? null;
                    $name = $method === 'macro' && $arg instanceof Node\Arg && $arg->value instanceof Node\Scalar\String_ ? strtolower($arg->value->value) : '*';
                    $names[$name] = true;
                }
            }
        }
        ksort($names);

        return $names;
    }
}
