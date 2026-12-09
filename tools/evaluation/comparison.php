<?php

declare(strict_types=1);

/** @return array{lower: float, upper: float}|null */
function wilsonInterval(int $passed, int $total, float $z = 1.959963984540054): ?array
{
    if ($total === 0) {
        return null;
    }
    $rate = $passed / $total;
    $denominator = 1 + $z ** 2 / $total;
    $centre = ($rate + $z ** 2 / (2 * $total)) / $denominator;
    $margin = $z * sqrt(($rate * (1 - $rate) + $z ** 2 / (4 * $total)) / $total) / $denominator;

    return ['lower' => max(0.0, $centre - $margin), 'upper' => min(1.0, $centre + $margin)];
}

/**
 * @param  list<array<string, mixed>>  $trials
 * @return array<string, mixed>
 */
function summarizeComparisonTrials(array $trials): array
{
    $counts = ['pass' => 0, 'integrity' => 0, 'agent' => 0, 'gate' => 0, 'oracle' => 0, 'unrun' => 0];
    $durations = [];
    $metrics = [];
    $firstAttempts = 0;
    $firstPasses = 0;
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
        if (is_array($trial['firstAttempt'] ?? null)) {
            $firstAttempts++;
            $firstPasses += (int) ($trial['firstAttempt']['status'] === 'pass');
        }
        foreach ($trial['telemetry'] ?? [] as $metric => $value) {
            $metrics[$metric] ??= ['reportedTrials' => 0, 'total' => 0];
            $metrics[$metric]['reportedTrials']++;
            $metrics[$metric]['total'] += $value;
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
        'firstAttemptsObserved' => $firstAttempts,
        'firstAttemptsPassed' => $firstPasses,
        'firstAttemptPassRate' => $firstAttempts === 0 ? null : $firstPasses / $firstAttempts,
        'tokens' => isset($metrics['inputTokens'], $metrics['outputTokens']) ? ['input' => $metrics['inputTokens'], 'output' => $metrics['outputTokens']] : null,
        'toolCalls' => $metrics['toolCalls'] ?? null,
        'humanInterventions' => $metrics['humanInterventions'] ?? null,
        'adapterTelemetry' => $metrics,
    ];
}

/**
 * @param  array<array-key, mixed>  $protocol
 * @param  list<array<string, mixed>>  $trials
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
 * @param  array<array-key, mixed>  $protocol
 * @param  list<array<string, mixed>>  $baseline
 * @param  list<array<string, mixed>>  $revised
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
        $gainInterval = wilsonInterval($gains, $paired, 2.241402727604947);
        $lossInterval = wilsonInterval($losses, $paired, 2.241402727604947);
        $differenceInterval = $gainInterval === null || $lossInterval === null ? null : [
            'lower' => max(-1.0, $gainInterval['lower'] - $lossInterval['upper']),
            'upper' => min(1.0, $gainInterval['upper'] - $lossInterval['lower']),
        ];
        $results[$group] = [
            'baseline' => $before,
            'revised' => $after,
            'pairedExecuted' => $paired,
            'pairedGains' => $gains,
            'pairedLosses' => $losses,
            'pairedPassRateDifference' => $paired === 0 ? null : ($gains - $losses) / $paired,
            'pairedDifferenceWilsonBonferroni95' => $differenceInterval,
        ];
    }

    return ['groups' => $results, 'interpretation' => 'Descriptive results only; independent review and adapter provenance required.'];
}

/** @return array{baseline: array<array-key, mixed>, revised: array<array-key, mixed>, lock: string} */
function validateComparison(string $baseline, string $revised): array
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
    if (! is_file($baseline.'/dependency.lock') || ! is_file($revised.'/dependency.lock')) {
        throw new RuntimeException('Comparison requires the same frozen dependency lock.');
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
        foreach (frozenAssignments($root) as $trial) {
            $receipt = $root.'/receipts/'.$trial['id'].'.json';
            if (is_file($receipt) && (! is_file($root.'/workspaces/'.$trial['id'].'/composer.lock') || hash_file('sha256', $root.'/workspaces/'.$trial['id'].'/composer.lock') !== $lock)) {
                throw new RuntimeException('Trial dependency lock differs from the frozen cohort lock: '.$trial['id']);
            }
        }
        foreach (['run.php', 'oracle.php', 'integrity.php', 'tasks.json', 'AgentResources.php.stub', 'comparison.php'] as $file) {
            if (($protocol['harnessHashes'][$file] ?? null) !== hash_file('sha256', __DIR__.'/'.$file)) {
                throw new RuntimeException('Frozen evaluation harness changed: '.$file);
            }
        }
    }

    return ['baseline' => $left, 'revised' => $right, 'lock' => $lock];
}

/** @return array<string, mixed> */
function compareExperiments(string $baseline, string $revised): array
{
    $validated = validateComparison($baseline, $revised);
    $adapterHashes = [];
    foreach ([$baseline, $revised] as $root) {
        $file = $root.'/adapter.json';
        if (is_file($file) && ! is_link($file)) {
            $adapterHashes[] = jsonRead($file)['sha256'] ?? null;
        }
    }
    if ($adapterHashes !== [] && (count($adapterHashes) !== 2 || $adapterHashes[0] !== $adapterHashes[1] || ! is_string($adapterHashes[0]) || ! preg_match('/^[a-f0-9]{64}$/D', $adapterHashes[0]))) {
        throw new RuntimeException('Comparative trials require the same frozen adapter.');
    }
    $expected = pairedTrialSchedule($validated['baseline'], frozenAssignments($baseline), frozenAssignments($revised));
    frozenPairSchedule($baseline, $revised, $expected, false);
    $before = scoreTrials($baseline);
    $after = scoreTrials($revised);

    return ['baselinePolicyHashes' => $validated['baseline']['policyHashes'], 'revisedPolicyHashes' => $validated['revised']['policyHashes'], 'dependencyLockHash' => $validated['lock'], 'adapterHash' => $adapterHashes[0] ?? null, ...compareTrialOutcomes($validated['baseline'], $before['trials'], $after['trials'])];
}

/**
 * @param  array<array-key, mixed>  $protocol
 * @param  list<array<string, mixed>>  $baseline
 * @param  list<array<string, mixed>>  $revised
 * @return list<array{baseline: string, revised: string, first: string}>
 */
function pairedTrialSchedule(array $protocol, array $baseline, array $revised): array
{
    $left = indexComparisonTrials($protocol, $baseline);
    $right = indexComparisonTrials($protocol, $revised);
    $keys = array_keys($left);
    shuffle($keys);
    $baselineFirst = random_int(0, 1) === 1;
    $schedule = [];
    foreach ($keys as $key) {
        $schedule[] = ['baseline' => $left[$key]['id'], 'revised' => $right[$key]['id'], 'first' => $baselineFirst ? 'baseline' : 'revised'];
        $baselineFirst = ! $baselineFirst;
    }

    return $schedule;
}

/**
 * @param  list<array<string, mixed>>  $expected
 * @param  list<array<string, mixed>>  $actual
 */
function validatePairSchedule(array $expected, array $actual): void
{
    $pairs = static function (array $rows): array {
        $result = [];
        foreach ($rows as $row) {
            if (! in_array($row['first'] ?? null, ['baseline', 'revised'], true)) {
                throw new RuntimeException('Invalid cohort order.');
            }
            $key = json_encode([$row['baseline'], $row['revised']], JSON_THROW_ON_ERROR);
            if (isset($result[$key])) {
                throw new RuntimeException('Duplicate scheduled pair.');
            }
            $result[$key] = true;
        }
        ksort($result, SORT_STRING);

        return $result;
    };
    if ($pairs($expected) !== $pairs($actual)) {
        throw new RuntimeException('Pair schedule does not match the frozen trial matrix.');
    }
    $previous = null;
    foreach ($actual as $row) {
        if ($previous === $row['first']) {
            throw new RuntimeException('Cohort order must alternate.');
        }
        $previous = $row['first'];
    }
}

/**
 * @param  list<array<string, mixed>>  $expected
 * @return list<array<string, mixed>>
 */
function frozenPairSchedule(string $baseline, string $revised, array $expected, bool $initialize): array
{
    $file = $revised.'/pair-schedule.json';
    $seal = $revised.'/pair-schedule-seal.json';
    if (is_link($file) || is_link($seal)) {
        throw new RuntimeException('Invalid frozen pair schedule.');
    }
    if (! file_exists($file) && ! file_exists($seal) && $initialize) {
        foreach ([$baseline, $revised] as $root) {
            if (is_dir($root.'/receipts')) {
                throw new RuntimeException('Cannot initialize a pair schedule after trial execution.');
            }
        }
        jsonWrite($file, $expected);
        jsonWrite($seal, ['sha256' => hash_file('sha256', $file)]);
    }
    if (! is_file($file) || ! is_file($seal) || (jsonRead($seal)['sha256'] ?? null) !== hash_file('sha256', $file)) {
        throw new RuntimeException('Frozen pair schedule changed or is missing.');
    }
    $schedule = jsonRows($file);
    validatePairSchedule($expected, $schedule);

    return $schedule;
}

/** @return array<string, int> */
function readAdapterTelemetry(string $path): array
{
    if (! file_exists($path) && ! is_link($path)) {
        return [];
    }
    if (is_link($path) || ! is_file($path)) {
        throw new RuntimeException('Invalid adapter telemetry file.');
    }
    $values = jsonRead($path);
    $allowed = ['steps', 'toolCalls', 'inputTokens', 'outputTokens', 'humanInterventions', 'invalidEdits'];
    foreach ($values as $name => $value) {
        if (! in_array($name, $allowed, true) || ! is_int($value) || $value < 0) {
            throw new RuntimeException('Invalid adapter telemetry metric.');
        }
    }

    return $values;
}
