<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Rules\Rule;

/** @implements Rule<StaticMethodCallableNode> */
final readonly class StaticCallableOwnershipRule implements Rule
{
    public function __construct(private OwnershipRule $ownership) {}

    public function getNodeType(): string
    {
        return StaticMethodCallableNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return $this->ownership->processNode($node->getOriginalNode(), $scope);
    }
}
