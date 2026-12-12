<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use Throwable;

final readonly class Diagnostics
{
    private string $binary;

    public function __construct(private Project $project, private ?CatalogSet $catalogs)
    {
        try {
            $binary = new Installer($project)->binary();
        } catch (Throwable) {
            $binary = 'dune';
        }
        $this->binary = $binary;
    }

    /**
     * @param  list<string>  $messages
     * @return list<array<string, mixed>>
     */
    public function architecture(array $messages): array
    {
        $findings = [];
        foreach ($messages as $message) {
            if (preg_match('~^(.+?)(?::([0-9]+))? \[([a-zA-Z][a-zA-Z0-9.-]+)\] (.+)$~sD', $message, $parts) !== 1) {
                throw new RuntimeException('Unrecognized architecture diagnostic: '.$message);
            }
            $findings[] = $this->finding('architecture', $parts[3], $parts[1], $parts[2] === '' ? null : (int) $parts[2], $parts[4]);
        }

        return $findings;
    }

    /** @return array{findings: list<array<string, mixed>>, blockers: list<string>} */
    public function phpstan(string $json, int $exit, ?string $context = null): array
    {
        $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($report) || ! is_array($report['files'] ?? null) || ! is_array($report['errors'] ?? null) || ! is_array($report['totals'] ?? null)) {
            throw new RuntimeException('Invalid PHPStan JSON report.');
        }
        $findings = [];
        $blockers = [];
        foreach ($report['errors'] as $error) {
            if (! is_string($error)) {
                throw new RuntimeException('Invalid PHPStan global diagnostic.');
            }
            $blockers[] = $error;
        }
        $globalCount = count($blockers);
        $fileCount = 0;
        foreach ($report['files'] as $file => $entry) {
            if (! is_string($file) || ! is_array($entry) || ! is_array($entry['messages'] ?? null)) {
                throw new RuntimeException('Invalid PHPStan file report.');
            }
            $count = 0;
            foreach ($entry['messages'] as $message) {
                if (! is_array($message) || ! is_string($message['message'] ?? null)) {
                    throw new RuntimeException('Invalid PHPStan diagnostic.');
                }
                $rule = $message['identifier'] ?? 'phpstan.unidentified';
                $line = $message['line'] ?? null;
                if (! is_string($rule) || ($line !== null && ! is_int($line))) {
                    throw new RuntimeException('Invalid PHPStan diagnostic identity.');
                }
                if ($line !== null && ! str_starts_with($rule, 'phpstan.') && preg_match('/^[a-zA-Z][a-zA-Z0-9.]+$/D', $rule) === 1) {
                    $metadata = $message['metadata'] ?? [];
                    $names = is_array($metadata) ? ($metadata['resources'] ?? []) : null;
                    if (! is_array($names) || ! array_is_list($names) || ! array_all($names, static fn (mixed $name): bool => is_string($name))) {
                        throw new RuntimeException('Invalid PHPStan resource metadata.');
                    }
                    $reason = $metadata['reason'] ?? null;
                    $allowedReasons = match ($rule) {
                        'architecture.writeOwner' => ['confirmed_foreign_write'],
                        'architecture.writeOwner.unknown' => ['unsupported_operation', 'unresolved_connection', 'unconfirmed_target', 'unresolved_resource', 'unresolved_model_table', 'undeclared_resource', 'unresolved_caller'],
                        default => [],
                    };
                    if ($reason !== null && ! in_array($reason, $allowedReasons, true)) {
                        throw new RuntimeException('Invalid PHPStan ownership reason metadata.');
                    }
                    $analysisFile = $message['analysisFile'] ?? null;
                    $description = $message['analysisDescription'] ?? null;
                    $traitContexts = $message['traitContexts'] ?? [];
                    if (($analysisFile !== null && ! is_string($analysisFile)) || ($description !== null && ! is_string($description)) || ! is_array($traitContexts)) {
                        throw new RuntimeException('Invalid PHPStan trait analysis context.');
                    }
                    $finding = $this->finding('phpstan', $rule, $file, $line, $message['message'], $names, $analysisFile, $reason);
                    $modelCandidate = $metadata['model_candidate'] ?? null;
                    if ($modelCandidate !== null) {
                        if ($rule !== 'architecture.writeOwner.unknown' || ! is_string($modelCandidate) || $modelCandidate === '') {
                            throw new RuntimeException('Invalid PHPStan model candidate metadata.');
                        }
                        $finding['model_candidate'] = $modelCandidate;
                        $finding['id'] = 'DUNE-'.hash('sha256', $finding['id'].'|'.json_encode($modelCandidate, JSON_THROW_ON_ERROR));
                    }
                    $configKeys = $metadata['table_config_keys'] ?? [];
                    if ($configKeys !== []) {
                        if ($rule !== 'architecture.writeOwner.unknown' || $modelCandidate === null || ! is_array($configKeys) || ! array_is_list($configKeys) || ! array_all($configKeys, static fn (mixed $key): bool => is_string($key) && $key !== '')) {
                            throw new RuntimeException('Invalid PHPStan table configuration metadata.');
                        }
                        $finding['table_config_keys'] = $configKeys;
                    }
                    $pivot = $metadata['pivot_candidate'] ?? null;
                    if ($pivot !== null) {
                        if ($rule !== 'architecture.writeOwner.unknown' || ! is_array($pivot) || ! is_string($pivot['model'] ?? null) || $pivot['model'] === '' || ! is_string($pivot['relation'] ?? null) || $pivot['relation'] === '' || ! array_key_exists('table', $pivot) || ($pivot['table'] !== null && (! is_string($pivot['table']) || $pivot['table'] === '')) || ! is_array($pivot['config_keys'] ?? null) || ! array_is_list($pivot['config_keys']) || ! array_all($pivot['config_keys'], static fn (mixed $key): bool => is_string($key) && $key !== '')) {
                            throw new RuntimeException('Invalid PHPStan pivot candidate metadata.');
                        }
                        $finding['pivot_candidate'] = $pivot;
                        $finding['id'] = 'DUNE-'.hash('sha256', $finding['id'].'|'.json_encode($pivot, JSON_THROW_ON_ERROR));
                    }
                    $locations = [];
                    if ($analysisFile !== null) {
                        $locations['analysis_file'] = $this->relativePath($analysisFile);
                    }
                    if ($description !== null) {
                        $locations['analysis_description'] = $this->relativeDescription($description);
                    }
                    if ($traitContexts !== []) {
                        $contexts = [];
                        foreach ($traitContexts as $contextFile => $contextDescription) {
                            if (! is_string($contextFile) || ! is_string($contextDescription)) {
                                throw new RuntimeException('Invalid PHPStan trait analysis context.');
                            }
                            $contexts[$this->relativePath($contextFile)] = $this->relativeDescription($contextDescription);
                        }
                        ksort($contexts, SORT_STRING);
                        $locations['trait_contexts'] = $contexts;
                    }
                    if ($locations !== []) {
                        $finding = [...$finding, ...$locations];
                        $finding['id'] = 'DUNE-'.hash('sha256', $finding['id'].'|'.json_encode($locations, JSON_THROW_ON_ERROR));
                    }
                    if ($context !== null) {
                        $finding['context'] = $context;
                        $finding['id'] = 'DUNE-'.hash('sha256', $finding['id'].'|'.$context);
                    }
                    $findings[] = $finding;
                } else {
                    $blockers[] = $file.':'.($line ?? 0).' ['.$rule.'] '.$message['message'];
                }
                $count++;
                $fileCount++;
            }
            if (($entry['errors'] ?? null) !== $count) {
                throw new RuntimeException('PHPStan file diagnostic count mismatch.');
            }
        }
        if (($report['totals']['file_errors'] ?? null) !== $fileCount || ($report['totals']['errors'] ?? null) !== $globalCount) {
            throw new RuntimeException('PHPStan diagnostic count mismatch.');
        }
        if (! in_array($exit, [0, 1], true) || ($exit === 0 && ($findings !== [] || $blockers !== [])) || ($exit === 1 && $findings === [] && $blockers === [])) {
            $blockers[] = 'PHPStan exit status does not establish a complete analysis: '.$exit;
        }

        return ['findings' => $findings, 'blockers' => $blockers];
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    public function unique(array $findings): array
    {
        $unique = [];
        foreach ($findings as $finding) {
            $unique[hash('sha256', serialize($finding))] = $finding;
        }

        return array_values($unique);
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @param  list<array{check: string, message: string}>  $blockers
     * @param  list<string>  $checks
     * @return array<string, mixed>
     */
    public function report(array $findings, array $blockers, array $checks, ?string $rule = null, ?string $feature = null, ?string $id = null): array
    {
        $findings = $this->unique($findings);
        usort($findings, static fn (array $left, array $right): int => [$left['file'], $left['line'], $left['rule'], $left['id']] <=> [$right['file'], $right['line'], $right['rule'], $right['id']]);
        $selected = array_values(array_filter($findings, static fn (array $finding): bool => ($rule === null || $finding['rule'] === $rule)
            && ($feature === null || $finding['feature_id'] === $feature || $finding['feature'] === $feature || (is_string($finding['feature']) && str_ends_with($finding['feature'], '\\Features\\'.$feature)))
            && ($id === null || $finding['id'] === $id)));

        $violations = count(array_filter($findings, static fn (array $finding): bool => $finding['classification'] === 'violation'));
        $unknowns = count($findings) - $violations;

        return [
            'schema' => 1,
            'status' => $blockers !== [] ? 'blocked' : ($violations > 0 ? 'violations' : ($unknowns > 0 ? 'unknown' : 'clean')),
            'violations' => $violations,
            'unknowns' => $unknowns,
            'checks' => $checks,
            'filters' => ['rule' => $rule, 'feature' => $feature, 'id' => $id],
            'total_findings' => count($findings),
            'selected_findings' => count($selected),
            'blockers' => array_map(fn (array $blocker): array => [
                ...$blocker,
                'classification' => 'tool_blocked',
                'remediation' => match ($blocker['check']) {
                    'catalog' => 'Resolve the exact catalog error in the existing source mapping, feature metadata or resource declaration. Preserve ownership and behavior. Do not infer an owner from an invalid catalog.',
                    'doctor' => 'Run '.$this->binary.' sync --dry-run, review the managed changes, then sync and doctor. Resolve any remaining project configuration errors.',
                    'phpstan' => 'Resolve the reported analysis prerequisite or tool failure. Rerun the complete Level 8 analysis; a blocked check does not establish conformance.',
                    'feature-map' => 'Repair the reported map or its regular-file path and verify the actual journey.',
                    default => 'Resolve the reported source or catalog failure before claiming architectural conformance.',
                },
                'forbidden' => 'Do not weaken enforcement, exclude source, invent ownership or mark a blocked check as passed.',
            ], $blockers),
            'findings' => $selected,
        ];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function finding(string $engine, string $rule, string $file, ?int $line, string $message, array $names = [], ?string $analysisFile = null, ?string $reason = null): array
    {
        $file = $this->relativePath($file);
        $ownershipRule = in_array($rule, ['architecture.writeOwner', 'architecture.writeOwner.unknown'], true);
        $association = $analysisFile !== null && ($ownershipRule || $rule === 'architecture.schemaMutation')
            ? $this->relativePath($analysisFile)
            : $file;
        $feature = null;
        $featureId = null;
        $member = $this->catalogs === null ? null : Project::memberForPath($association, $this->catalogs->members);
        $manifest = null;
        $resources = [];
        $featureId = $this->catalogs?->featureIdForPath($association);
        if ($featureId !== null) {
            foreach ($this->catalogs->catalogs as $catalog) {
                foreach ($catalog->features as $name) {
                    if ($catalog->featurePath($name) === $featureId) {
                        $feature = $catalog->featureNamespace($name);
                        $manifest = $featureId.'/feature.json';

                        break 2;
                    }
                }
            }
        }
        if ($ownershipRule && $this->catalogs !== null) {
            $names = array_unique($names);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $owners = $this->catalogs->resourcesForPath($name, $association);
                foreach ($owners === [] ? ['unscoped' => null] : $owners as $domain => $owner) {
                    $resources[] = $owner === null
                        ? ['resource' => $name, 'domain' => $domain, 'status' => 'undeclared', 'owner' => null, 'relationship' => 'unresolved']
                        : [
                            'resource' => $name,
                            'domain' => $domain,
                            'status' => 'declared',
                            'owner' => $owner,
                            'relationship' => $feature === null ? 'outside_feature' : ($featureId === $owner['feature_id'] ? 'same_feature' : 'foreign_feature'),
                        ];
                }
            }
        }
        $policy = DiagnosticRules::for($rule);
        $classification = in_array($rule, ['architecture.writeOwner.unknown', 'architecture.dependency.unknown'], true) ? 'unknown' : 'violation';
        $resolution = match ($rule) {
            'architecture.writeOwner' => 'delegate_via_public_api',
            'architecture.writeOwner.unknown' => 'ownership_proof_required',
            'architecture.dependency.unknown' => 'dependency_context_required',
            default => 'review_required',
        };

        $finding = [
            'id' => 'DUNE-'.hash('sha256', json_encode([$engine, $rule, $file, $line, $message], JSON_THROW_ON_ERROR)),
            'engine' => $engine,
            'rule' => $rule,
            'classification' => $classification,
            'file' => $file,
            'line' => $line,
            'message' => $message,
            'principle' => Architecture::RULES[$rule] ?? 'Resolve the original analysis diagnostic.',
            'feature' => $feature,
            'feature_id' => $featureId,
            'member' => $member,
            'package' => $member === null ? null : ($this->catalogs?->coordinates[$member]['package'] ?? null),
            'manifest' => $manifest,
            'resources' => $resources,
            'resolution' => $resolution,
            ...$policy,
            'auto_fixable' => false,
            'preserve' => ['public contracts', 'resource ownership', 'authorization', 'transaction and connection semantics', 'runtime behavior', 'existing test coverage'],
            'verify' => ['rerun the reported check', 'run focused behavioral regression tests', 'run '.$this->binary.' doctor and '.$this->binary.' ci'],
        ];
        if ($reason !== null) {
            $finding['reason'] = $reason;
        }

        return $finding;
    }

    private function relativePath(string $path): string
    {
        return $this->relativeDescription(str_replace('\\', '/', $path));
    }

    private function relativeDescription(string $description): string
    {
        $root = $this->project->root.'/';

        return str_starts_with($description, $root) ? substr($description, strlen($root)) : $description;
    }
}
