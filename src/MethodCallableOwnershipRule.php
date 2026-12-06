<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Rules\Rule;

/** @implements Rule<MethodCallableNode> */
final readonly class MethodCallableOwnershipRule implements Rule
{
    public function __construct(private OwnershipRule $ownership) {}

    public function getNodeType(): string
    {
        return MethodCallableNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return $this->ownership->processNode($node->getOriginalNode(), $scope);
    }
}
