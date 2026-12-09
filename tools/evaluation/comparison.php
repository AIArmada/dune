<?php

declare(strict_types=1);

/** @return array{lower: float, upper: float}|null */
function wilsonInterval(int $passed, int $total): ?array
{
    if ($total === 0) {
        return null;
    }
    $rate = $passed / $total;
    $z = 1.959963984540054;
    $denominator = 1 + $z ** 2 / $total;
    $centre = ($rate + $z ** 2 / (2 * $total)) / $denominator;
    $margin = $z * sqrt(($rate * (1 - $rate) + $z ** 2 / (4 * $total)) / $total) / $denominator;

    return ['lower' => max(0.0, $centre - $margin), 'upper' => min(1.0, $centre + $margin)];
}

/**
 * @param list<array<string, mixed>> $trials
 * @return array<string, mixed>
 */
function summarizeComparisonTrials(array $trials): array
{
    $counts = ['pass' => 0, 'integrity' => 0, 'agent' => 0, 'gate' => 0, 'oracle' => 0, 'unrun' => 0];
    $durations = [];
    foreach ($trials as $trial) {
        $outcome = match (true) {
            $trial['status'] === 'unrun' => 'unrun',
            $trial['status'] === 'pass' => 'pass',
            ($trial['protectedFilesUnchanged'] ?? false) !== true => 'integrity',
            ($trial['agentExit'] ?? null) !== 0 => 'agent',
            ($trial['gate'] ?? false) !== true => 'gate',
            default => 'oracle',
        };
        $counts[$outcome]++;
        if (is_int($trial['durationMs'] ?? null)) {
            $durations[] = $trial['durationMs'];
        }
    }
    sort($durations, SORT_NUMERIC);
    $n = count($durations);
    $median = $n === 0 ? null : ($durations[intdiv($n - 1, 2)] + $durations[intdiv($n, 2)]) / 2;
    $planned = count($trials);
    $executed = $planned - $counts['unrun'];

    return [
        'planned' => $planned,
        'executed' => $executed,
        'outcomes' => $counts,
        'passRate' => $executed === 0 ? null : $counts['pass'] / $executed,
        'passRateWilson95' => wilsonInterval($counts['pass'], $executed),
        'medianDurationMs' => $median,
        'firstAttemptPassRate' => null,
        'tokens' => null,
        'toolCalls' => null,
        'humanInterventions' => null,
    ];
}

/**
 * @param array<array-key, mixed> $protocol
 * @param list<array<string, mixed>> $trials
 * @return array<string, array<string, mixed>>
 */
function indexComparisonTrials(array $protocol, array $trials): array
{
    $expected = [];
    foreach ($protocol['models'] as $model) {
        foreach ($protocol['tasks'] as $task) {
            foreach ($protocol['arms'] as $arm) {
                for ($repeat = 1; $repeat <= $protocol['repetitions']; $repeat++) {
                    $expected[json_encode([$model, $task, $arm, $repeat], JSON_THROW_ON_ERROR)] = true;
                }
            }
        }
    }
    $indexed = [];
    foreach ($trials as $trial) {
        $key = json_encode([$trial['model'], $trial['task'], $trial['arm'], $trial['repeat']], JSON_THROW_ON_ERROR);
        if (! isset($expected[$key]) || isset($indexed[$key])) {
            throw new RuntimeException('Unexpected or duplicate comparison trial: '.$key);
        }
        $indexed[$key] = $trial;
    }
    if (count($indexed) !== count($expected)) {
        throw new RuntimeException('Comparison trial matrix is incomplete.');
    }
    ksort($indexed, SORT_STRING);

    return $indexed;
}

/**
 * @param array<array-key, mixed> $protocol
 * @param list<array<string, mixed>> $baseline
 * @param list<array<string, mixed>> $revised
 * @return array<string, mixed>
 */
function compareTrialOutcomes(array $protocol, array $baseline, array $revised): array
{
    $left = indexComparisonTrials($protocol, $baseline);
    $right = indexComparisonTrials($protocol, $revised);
    $groups = [];
    foreach ($left as $key => $trial) {
        $group = json_encode([$trial['model'], $trial['task'], $trial['arm']], JSON_THROW_ON_ERROR);
        $groups[$group]['baseline'][] = $trial;
        $groups[$group]['revised'][] = $right[$key];
    }
    $results = [];
    foreach ($groups as $group => $rows) {
        $before = summarizeComparisonTrials($rows['baseline']);
        $after = summarizeComparisonTrials($rows['revised']);
        $gains = 0;
        $losses = 0;
        $paired = 0;
        foreach ($rows['baseline'] as $index => $trial) {
            $other = $rows['revised'][$index];
            if ($trial['status'] === 'unrun' || $other['status'] === 'unrun') {
                continue;
            }
            $paired++;
            $gains += (int) ($trial['status'] !== 'pass' && $other['status'] === 'pass');
            $losses += (int) ($trial['status'] === 'pass' && $other['status'] !== 'pass');
        }
        $results[$group] = [
            'baseline' => $before,
            'revised' => $after,
            'pairedExecuted' => $paired,
            'pairedGains' => $gains,
            'pairedLosses' => $losses,
            'pairedPassRateDifference' => $paired === 0 ? null : ($gains - $losses) / $paired,
        ];
    }

    return ['groups' => $results, 'interpretation' => 'Descriptive results only; independent review and adapter provenance required.'];
}

/** @return array<string, mixed> */
function compareExperiments(string $baseline, string $revised): array
{
    $left = jsonRead($baseline.'/protocol.json');
    $right = jsonRead($revised.'/protocol.json');
    foreach (['harnessHashes', 'models', 'repetitions', 'tasks', 'arms', 'timeoutSeconds'] as $field) {
        if (! array_key_exists($field, $left) || $left[$field] !== ($right[$field] ?? null)) {
            throw new RuntimeException('Incompatible comparison protocol: '.$field);
        }
    }
    if (($left['policyHashes'] ?? null) === ($right['policyHashes'] ?? null)) {
        throw new RuntimeException('Comparison requires distinct policy snapshots.');
    }
    $lock = hash_file('sha256', $baseline.'/dependency.lock');
    if ($lock === false || $lock !== hash_file('sha256', $revised.'/dependency.lock')) {
        throw new RuntimeException('Comparison requires the same frozen dependency lock.');
    }
    foreach ([$baseline, $revised] as $root) {
        $protocol = jsonRead($root.'/protocol.json');
        if (($protocol['toolingHash'] ?? null) !== hash('sha256', json_encode(treeSnapshot($root.'/tooling'), JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Prepared policy tooling changed.');
        }
        foreach (['run.php', 'oracle.php', 'integrity.php', 'tasks.json', 'AgentResources.php.stub', 'comparison.php'] as $file) {
            if (($protocol['harnessHashes'][$file] ?? null) !== hash_file('sha256', __DIR__.'/'.$file)) {
                throw new RuntimeException('Frozen evaluation harness changed: '.$file);
            }
        }
    }
    $before = scoreTrials($baseline);
    $after = scoreTrials($revised);

    return ['baselinePolicyHashes' => $left['policyHashes'], 'revisedPolicyHashes' => $right['policyHashes'], 'dependencyLockHash' => $lock, ...compareTrialOutcomes($left, $before['trials'], $after['trials'])];
}
