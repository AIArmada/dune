#!/usr/bin/env php
<?php

declare(strict_types=1);

// Trial adapter for the Dune evaluation harness (#11 measured trials).
// Argv: [adapter, model-alias, prompt]. Runs one headless agent in the
// trial workspace (cwd) and exits with the agent's exit code.

$alias = $argv[1] ?? '';
$prompt = $argv[2] ?? '';

$environment = [
    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
    'TMPDIR' => sys_get_temp_dir(),
    // CLI auth/config stores live under HOME; the harness passes the host
    // home as DUNE_EVAL_HOME, so restore it explicitly for the agent child.
    'HOME' => (string) (getenv('DUNE_EVAL_HOME') ?: '/home/forge'),
];
$systemRoot = getenv('SystemRoot');
if (is_string($systemRoot) && $systemRoot !== '') {
    $environment['SystemRoot'] = $systemRoot;
}
$openRouterKey = getenv('OPENROUTER_API_KEY');
if (is_string($openRouterKey) && $openRouterKey !== '') {
    $environment['OPENROUTER_API_KEY'] = $openRouterKey;
}

$command = match ($alias) {
    'muse-ember-1.1' => [
        'muse', 'exec',
        '--model', 'muse-ember-1.1',
        '--workspace', (string) getcwd(),
        '--approval-mode', 'never',
        '--disable-request-user-input',
        '--no-session-log',
        '--max-model-steps', '60',
        $prompt,
    ],
    'opencode-deepseek-v4.1-flash' => [
        'opencode', 'run',
        '--auto',
        '--archived',
        '--model', 'opencode-go/deepseek-v4.1-flash',
        $prompt,
    ],
    default => null,
};

if ($command === null) {
    fwrite(STDERR, 'Unknown evaluation model alias: '.$alias.PHP_EOL);
    exit(2);
}

$descriptors = [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR];
$pipes = [];
$process = proc_open($command, $descriptors, $pipes, (string) getcwd(), $environment);
if (! is_resource($process)) {
    fwrite(STDERR, 'Cannot start agent process for '.$alias.PHP_EOL);
    exit(2);
}
fclose($pipes[0]);
exit(proc_close($process));
