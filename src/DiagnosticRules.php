<?php

declare(strict_types=1);

namespace AIArmada\Dune;

final readonly class DiagnosticRules
{
    public const array POLICIES = [
        'development-only' => [
            'risk' => 'semantic',
            'remediation' => 'Move Dune to root require-dev; remove consumer runtime references and verify a clean no-dev install.',
            'correct_example' => 'Root require-dev: aiarmada/dune; runtime uses generated Platform classes.',
            'incorrect_example' => 'Runtime imports AIArmada\\Dune or production require.',
            'forbidden' => 'Do not move runtime dependencies into require-dev to disguise a production dependency.',
        ],
        'strict-types' => [
            'risk' => 'structural',
            'remediation' => 'Add declare(strict_types=1) and check callers for scalar coercion changes.',
            'correct_example' => 'declare(strict_types=1);',
            'incorrect_example' => 'Implicit weak scalar coercion.',
            'forbidden' => 'Do not change public parameter types to mask coercion failures.',
        ],
        'feature-map' => [
            'risk' => 'structural',
            'remediation' => 'Populate the required four sections, concrete Preconditions: and driving instructions; verify the actual journey.',
            'correct_example' => 'A user-facing map with executable journey and evidence.',
            'incorrect_example' => 'Empty sections, placeholder instructions or symlinked maps.',
            'forbidden' => 'Do not fabricate journey evidence.',
        ],
        'route-group' => [
            'risk' => 'semantic',
            'remediation' => 'Move the route into its owning feature Routes file with an explicit closure group, effective middleware, prefix and name; preserve route identity.',
            'correct_example' => 'Route::middleware(\'web\')->prefix(\'billing\')->name(\'billing.\')->group(function () { Route::get(\'/\', ShowInvoice::class)->name(\'show\'); });',
            'incorrect_example' => 'A bare feature route or middleware stripped by exclusions.',
            'forbidden' => 'Do not remove authorization middleware or change route identity.',
        ],
        'manifest' => [
            'risk' => 'semantic',
            'remediation' => 'Correct the reported module, writer or extension in the owning feature manifest; verify the concrete class and all declared resources.',
            'correct_example' => 'A concrete Actions or Persistence writer declared for the existing owned resource.',
            'incorrect_example' => 'An abstract writer, foreign writer or invented owner.',
            'forbidden' => 'Do not transfer resource ownership or broaden writer privileges just to pass.',
        ],
        'feature-private' => [
            'risk' => 'semantic',
            'remediation' => 'Use the owning feature Api contract or immutable DTO; bind the existing implementation at its provider boundary.',
            'correct_example' => 'Consumer depends on Billing\\Api\\InvoiceIssuer.',
            'incorrect_example' => 'Consumer imports Billing\\Actions\\IssueInvoice.',
            'forbidden' => 'Do not duplicate the implementation or expose an internal model through the API.',
        ],
        'layer-direction' => [
            'risk' => 'semantic',
            'remediation' => 'Depend on an existing pure contract; move external I/O to Host or Drivers and bind the concrete adapter at the canonical provider.',
            'correct_example' => 'Action constructor receives an injected contract.',
            'incorrect_example' => 'Action imports a concrete external driver.',
            'forbidden' => 'Do not hide forbidden dependencies behind dynamic lookup or unnecessary wrappers.',
        ],
        'package-host' => [
            'risk' => 'semantic',
            'remediation' => 'Remove App imports and host-global changes; expose a package contract or configuration and leave host decisions to the host.',
            'correct_example' => 'Package exposes a contract implemented by the consuming host.',
            'incorrect_example' => 'A package calls Model::unguard() or imports App classes.',
            'forbidden' => 'Do not move host-global mutation into a package bootstrap callback.',
        ],
        'api-shape' => [
            'risk' => 'structural',
            'remediation' => 'Use an interface, enum or final readonly boundary class; verify inheritance, mutable state and callers before changing a class.',
            'correct_example' => 'final readonly class InvoiceData {}',
            'incorrect_example' => 'A mutable boundary DTO or public API trait.',
            'forbidden' => 'Do not change public signatures or silently remove supported extension points.',
        ],
        'api-leak' => [
            'risk' => 'semantic',
            'remediation' => 'Replace leaked runtime/private types with primitives or immutable public boundary types; migrate callers while preserving behavior.',
            'correct_example' => 'A public DTO contains DateTimeImmutable.',
            'incorrect_example' => 'A public contract returns an Eloquent model or HTTP request.',
            'forbidden' => 'Do not add an opaque mixed return or facade wrapper to conceal the leaked type.',
        ],
        'action-shape' => [
            'risk' => 'structural',
            'remediation' => 'Use a concrete final readonly Action; inspect inheritance, traits, state and public extension contracts before changing its declaration.',
            'correct_example' => 'final readonly class IssueInvoice {}',
            'incorrect_example' => 'A mutable concrete Action.',
            'forbidden' => 'Do not remove a supported inheritance contract or move the class solely to evade the rule.',
        ],
        'model-table' => [
            'risk' => 'semantic',
            'remediation' => 'Use the existing literal owned logical table; modular package configuration may use only the supported exhaustive fail-closed match over declared tables.',
            'correct_example' => 'protected $table = \'invoices\'; with table:invoices owned by the feature.',
            'incorrect_example' => 'A mutable table target or arbitrary dynamic getter.',
            'forbidden' => 'Do not change schema, deployment table identity or model lifecycle contracts to satisfy static analysis.',
        ],
        'namespace-path' => [
            'risk' => 'structural',
            'remediation' => 'Match the declaration to its actual PSR-4 mapping; check all references and autoload paths before moving or renaming it.',
            'correct_example' => 'App\\Features\\Billing\\Actions\\Issue in app/Features/Billing/Actions/Issue.php.',
            'incorrect_example' => 'A declaration whose namespace disagrees with its source path.',
            'forbidden' => 'Do not introduce aliases, exclusions or duplicate classes.',
        ],
        'banned-footgun' => [
            'risk' => 'semantic',
            'remediation' => 'Follow the exact reported trigger: inject actual dependencies, move env reads to config, preserve explicit mass assignment, or replace debug/sleep/alias calls with the intended native mechanism.',
            'correct_example' => 'Constructor injection of the actual dependency.',
            'incorrect_example' => 'app() service location inside an Action.',
            'forbidden' => 'Do not inject a container or hide the forbidden call in a helper.',
        ],
        'no-suppression' => [
            'risk' => 'semantic',
            'remediation' => 'Resolve the underlying diagnostic or test failure; restore normal test discovery and execution.',
            'correct_example' => 'Fix the reported type and run the test.',
            'incorrect_example' => '@phpstan-ignore or a skipped test.',
            'forbidden' => 'Do not alter test selection, assertions or analysis scope to manufacture a pass.',
        ],
        'comment-hygiene' => [
            'risk' => 'structural',
            'remediation' => 'Replace narrative with clear naming, required type annotations, tests or durable feature documentation; preserve legal and allowed contract annotations.',
            'correct_example' => 'A precise PHPDoc type tag or a regression test.',
            'incorrect_example' => 'A redundant narrative inline comment.',
            'forbidden' => 'Do not delete meaningful contracts or required annotations.',
        ],
        'architecture.transactionOwner' => [
            'risk' => 'semantic',
            'remediation' => 'Own domain transactions in Actions; only the existing narrowly permitted declared native same-model lifecycle boundary qualifies.',
            'correct_example' => 'An owning Action invokes DB::transaction with its existing operation.',
            'incorrect_example' => 'A transaction in a Query or route file.',
            'forbidden' => 'Do not split atomic operations, change connection or bypass rollback and after-commit semantics.',
        ],
        'architecture.schemaMutation' => [
            'risk' => 'semantic',
            'remediation' => 'Place schema changes in the canonical Migration subclass and directory; keep runtime writes separate.',
            'correct_example' => 'A Migration subclass uses Schema::create in its migration.',
            'incorrect_example' => 'Runtime Action executes DDL.',
            'forbidden' => 'Do not change an existing schema contract or move runtime writes into migrations.',
        ],
        'architecture.rawSql' => [
            'risk' => 'semantic',
            'remediation' => 'Use a statically known safe SQL template with dynamic values bound separately; retain query and binding semantics.',
            'correct_example' => 'DB::select(\'select * from invoices where id = ?\', [$id]);',
            'incorrect_example' => 'DB::select(\'select * from invoices where id = \'.$id);',
            'forbidden' => 'Do not replace bindings with interpolation or disguise mutations as reads.',
        ],
        'architecture.writeOwner' => [
            'risk' => 'semantic',
            'remediation' => 'Resolve the actual durable resource and invoke the existing authorized writer; callers outside the owning feature use its public API from an allowed entry point or composition boundary; core layers must not import a feature and should depend on a permitted shared contract. If ownership or the target is unresolved, stop and establish proof before changing code.',
            'correct_example' => 'An authorized owning Action uses DB::table(\'invoices\')->insert($values).',
            'incorrect_example' => 'A foreign feature writes directly to invoices or hides a mutation in an opaque callback.',
            'forbidden' => 'Do not invent an owner, expand permissions, retarget a builder, duplicate the write path or hide it behind dynamic dispatch.',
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
