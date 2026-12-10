<?php

declare(strict_types=1);

namespace AIArmada\Dune;

final readonly class DiagnosticRules
{
    public const array POLICIES = [
        'development-only' => [
            'risk' => 'semantic',
            'remediation' => 'Move Dune to root require-dev; remove consumer runtime references and verify a clean no-dev install.',
            'correct_example' => 'Root require-dev: aiarmada/dune; runtime uses native Laravel registration.',
            'incorrect_example' => 'Runtime imports AIArmada\\Dune or production require.',
            'forbidden' => 'Do not move runtime dependencies into require-dev to disguise a production dependency.',
        ],
        'feature-map' => [
            'risk' => 'structural',
            'remediation' => 'Populate the required four sections, concrete Preconditions: and driving instructions; verify the actual journey.',
            'correct_example' => 'A user-facing map with executable journey and evidence.',
            'incorrect_example' => 'Empty sections, placeholder instructions or symlinked maps.',
            'forbidden' => 'Do not fabricate journey evidence.',
        ],
        'manifest' => [
            'risk' => 'semantic',
            'remediation' => 'Correct the reported feature identity, resource declaration or intentional public export.',
            'correct_example' => 'A unique resource listed in its responsible feature manifest.',
            'incorrect_example' => 'A duplicate resource claim or invalid export.',
            'forbidden' => 'Do not transfer resource ownership or expose private classes just to pass.',
        ],
        'feature-private' => [
            'risk' => 'semantic',
            'remediation' => 'Use the owning feature public Api or an intentional explicit export; preserve native Laravel contracts.',
            'correct_example' => 'Consumer depends on Billing\\Api\\InvoiceIssuer.',
            'incorrect_example' => 'Consumer imports Billing\\Actions\\IssueInvoice.',
            'forbidden' => 'Do not duplicate implementation or export a private class merely to evade a boundary.',
        ],
        'architecture.dependency.unknown' => [
            'risk' => 'semantic',
            'remediation' => 'Verify the actual member dependency and Composer installation. Use the owning public surface when a foreign target is proven.',
            'correct_example' => 'Two independent applications resolve the same namespace in separate Composer installations.',
            'incorrect_example' => 'Selecting an unrelated member by global namespace order.',
            'forbidden' => 'Do not rename valid native application namespaces or suppress unresolved dependency evidence.',
        ],
        'package-host' => [
            'risk' => 'semantic',
            'remediation' => 'Remove direct host application imports; expose a package contract or configuration and leave host composition to the host.',
            'correct_example' => 'Package exposes a contract implemented by the consuming host.',
            'incorrect_example' => 'A package imports its host application classes.',
            'forbidden' => 'Do not disguise a host class dependency through an alias or dynamic lookup.',
        ],
        'namespace-path' => [
            'risk' => 'structural',
            'remediation' => 'Match the declaration to its actual PSR-4 mapping; check all references and autoload paths before moving or renaming it.',
            'correct_example' => 'App\\Features\\Billing\\Actions\\Issue in app/Features/Billing/Actions/Issue.php.',
            'incorrect_example' => 'A declaration whose namespace disagrees with its source path.',
            'forbidden' => 'Do not introduce aliases, exclusions or duplicate classes.',
        ],
        'no-suppression' => [
            'risk' => 'semantic',
            'remediation' => 'Resolve the underlying diagnostic or test failure; restore normal test discovery and execution.',
            'correct_example' => 'Fix the reported type and run the test.',
            'incorrect_example' => '@phpstan-ignore or a skipped test.',
            'forbidden' => 'Do not alter test selection, assertions or analysis scope to manufacture a pass.',
        ],
        'architecture.schemaMutation' => [
            'risk' => 'semantic',
            'remediation' => 'Place schema changes in the canonical Migration subclass and directory; keep runtime writes separate.',
            'correct_example' => 'A Migration subclass uses Schema::create in its migration.',
            'incorrect_example' => 'Runtime Action executes DDL.',
            'forbidden' => 'Do not change an existing schema contract or move runtime writes into migrations.',
        ],
        'architecture.writeOwner' => [
            'risk' => 'semantic',
            'remediation' => 'Use the existing public entry surface of the confirmed resource owner. Preserve transaction, authorization and connection semantics.',
            'correct_example' => 'A feature uses a native Eloquent model to mutate its own declared resource.',
            'incorrect_example' => 'A different declared feature directly deletes rows from the owning feature table.',
            'forbidden' => 'Do not transfer ownership, duplicate a write path or disguise a confirmed foreign mutation to pass.',
        ],
        'architecture.writeOwner.unknown' => [
            'risk' => 'semantic',
            'remediation' => 'Verify the actual operation, resource, caller association, connection and transaction behavior using focused consumer tests. Uncertainty alone does not require changing valid Laravel code.',
            'correct_example' => 'A dynamic Eloquent relationship is exercised against the actual deployed resource in integration tests.',
            'incorrect_example' => 'Treating an unresolved target as a confirmed violation or verified safe write.',
            'forbidden' => 'Do not rewrite native behavior merely to obtain static proof, invent a resource owner or conceal unresolved evidence.',
        ],
    ];

    /** @return array{risk: string, remediation: string, correct_example: ?string, incorrect_example: ?string, forbidden: string} */
    public static function for(string $rule): array
    {
        return self::POLICIES[$rule] ?? [
            'risk' => 'semantic',
            'remediation' => 'Inspect the original diagnostic and establish the correct type or configuration contract before editing.',
            'correct_example' => null,
            'incorrect_example' => null,
            'forbidden' => 'Do not suppress diagnostics, change analysis scope or weaken tests.',
        ];
    }
}
