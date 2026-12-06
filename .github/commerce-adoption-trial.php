<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\Catalog;
use AIArmada\Dune\CatalogSet;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use AIArmada\Dune\Scaffolder;

require dirname(__DIR__).'/vendor/autoload.php';

$root = realpath($argv[1]) ?: throw new RuntimeException('Missing trial checkout.');
$out = $argv[2];
$report = [];
$probe = static function (string $name, Closure $run) use (&$report): void {
    try {
        $report[$name] = ['result' => $run()];
    } catch (Throwable $error) {
        $report[$name] = ['error' => $error->getMessage()];
    }
    echo $name.': '.json_encode($report[$name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
};
$project = new Project($root);
$probe('original-sources', fn () => $project->sources());
$manifest = $project->manifest();
$moved = [];
foreach ($manifest['autoload']['psr-4'] ?? [] as $namespace => $paths) {
    if (array_all((array) $paths, static fn (string $path): bool => preg_match('~^(?:packages/[^/]+/)?tests(?:/|$)~i', $path) === 1)) {
        $manifest['autoload-dev']['psr-4'][$namespace] = $paths;
        unset($manifest['autoload']['psr-4'][$namespace]);
        $moved[] = $namespace;
    }
}
$manifest['extra']['dune']['application'] = 'demo';
$manifest['extra']['dune']['ci'] = 'external';
$manifest['require-dev']['aiarmada/dune'] = 'dev-main';
file_put_contents($root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
$probe('test-autoload-moved', fn () => count($moved));
$project = new Project($root);
$probe('normalized-sources', fn () => $project->sources());
$probe('catalogs', function () use ($project, $out): array {
    $sources = $project->sources();
    $owners = [];
    $errors = [];
    $features = 0;
    $modular = 0;
    foreach ($sources as $source) {
        try {
            $catalog = new Catalog($project, $source);
            $features += count($catalog->features);
            $modular += $catalog->modular() ? 1 : 0;
            foreach ($catalog->owners as $resource => $feature) {
                $owners[$resource][] = $source['path'].'/'.$feature;
            }
        } catch (Throwable $error) {
            $errors[$source['path']] = $error->getMessage();
        }
    }
    $duplicates = array_filter($owners, static fn (array $claims): bool => count($claims) > 1);
    file_put_contents($out.'/catalogs.json', json_encode(compact('errors', 'duplicates', 'features', 'modular'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return ['source_count' => count($sources), 'features' => $features, 'modular' => $modular, 'invalid_catalogs' => $errors, 'duplicate_resources' => $duplicates];
});
$probe('global-catalog', fn () => count(new CatalogSet($project)->owners));
$probe('installer-preview', fn () => array_keys(new Installer($project)->changes()));
$probe('scaffold-preview', function () use ($project): array {
    $scaffolder = new Scaffolder($project);
    $plans = [];
    foreach ($project->sources() as $source) {
        if (! is_dir($project->root.'/'.$source['path'].'/Features')) {
            continue;
        }
        $plans[$source['path']] = $scaffolder->plan($scaffolder->platform($source['path']), false, true);
    }
    return $plans;
});
$probe('architecture', function () use ($project, $out): array {
    $errors = new Architecture($project)->check();
    file_put_contents($out.'/architecture.txt', implode(PHP_EOL, $errors));
    $counts = [];
    foreach ($errors as $error) {
        preg_match('/\[([^\]]+)\]/', $error, $match);
        $rule = $match[1] ?? 'other';
        $counts[$rule] = ($counts[$rule] ?? 0) + 1;
    }
    return ['count' => count($errors), 'by_rule' => $counts, 'examples' => array_slice($errors, 0, 20)];
});
file_put_contents($out.'/report.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
foreach (['normalized-sources', 'catalogs', 'global-catalog', 'installer-preview', 'scaffold-preview', 'architecture'] as $stage) {
    if (isset($report[$stage]['error'])) {
        exit(1);
    }
}
if ($report['architecture']['result']['count'] !== 0) {
    exit(1);
}
