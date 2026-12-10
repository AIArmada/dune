<?php

declare(strict_types=1);

use AIArmada\Dune\ComposerInstallation;
use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\SqlSafety;

spl_autoload_register(static function (string $class): void {
    $prefix = 'AIArmada\\Dune\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }

    fwrite(STDOUT, 'PASS '.$message.PHP_EOL);
}

function rejects(Closure $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $exception) {
        verify(str_contains($exception->getMessage(), $message), $message);

        return;
    }

    throw new RuntimeException('Expected rejection: '.$message);
}

$root = sys_get_temp_dir().'/dune-workspace-'.bin2hex(random_bytes(12));
mkdir($root, 0700);
try {
    $manifests = [
        'composer.json' => ['name' => 'example/workspace', 'extra' => ['dune' => ['workspace' => ['members' => ['apps/storefront', 'apps/backoffice'], 'domains' => ['storefront' => ['apps/storefront', 'packages/shared'], 'backoffice' => ['apps/backoffice', 'packages/shared']]]]]],
        'apps/storefront/composer.json' => ['name' => 'example/storefront', 'require' => ['example/shared' => '^1.0'], 'autoload' => ['psr-4' => ['Storefront\\' => 'app/']]],
        'apps/backoffice/composer.json' => ['name' => 'example/backoffice', 'autoload' => ['psr-4' => ['Backoffice\\' => 'app/']]],
        'packages/shared/composer.json' => ['name' => 'example/shared', 'autoload' => ['psr-4' => ['App\\' => 'src/']]],
    ];
    $files = [
        'apps/storefront/artisan' => '<?php',
        'apps/backoffice/artisan' => '<?php',
        'apps/storefront/app/Entry.php' => '<?php namespace Storefront; class Entry {}',
        'apps/backoffice/app/Entry.php' => '<?php namespace Backoffice; class Entry {}',
        'packages/shared/src/Entry.php' => '<?php namespace App; class Entry {}',
    ];
    foreach ($manifests as $path => $manifest) {
        $files[$path] = json_encode($manifest, JSON_THROW_ON_ERROR);
    }
    foreach ($files as $path => $contents) {
        $parent = dirname($root.'/'.$path);
        if (! is_dir($parent)) {
            mkdir($parent, 0700, true);
        }
        file_put_contents($root.'/'.$path, $contents);
    }
    $project = new Project($root);
    verify($project->memberDirectories() === ['.', 'apps/backoffice', 'apps/storefront', 'packages/shared'], 'canonical members discovered');
    verify($project->applicationDirectories() === ['apps/backoffice', 'apps/storefront'], 'all actual application entrypoints discovered');
    verify($project->applicationPath('apps/storefront') === $project->root.'/apps/storefront', 'explicit application path selected');
    rejects(fn () => $project->applicationPath(), 'Multiple Laravel applications');
    rejects(fn () => $project->applicationPath('../storefront'), 'Unknown Laravel application member');
    rejects(fn () => $project->applicationPath('packages/shared'), 'Unknown Laravel application member');
    $applications = array_column($project->sources(), 'application', 'namespace');
    verify($applications['Storefront'] && $applications['Backoffice'] && ! $applications['App'], 'application classification independent of namespace');
    $domains = $project->workspaceDomains($project->sources());
    verify($domains['storefront'] === ['apps/storefront', 'packages/shared'] && $domains['backoffice'] === ['apps/backoffice', 'packages/shared'], 'independent deployment scopes share a package');
    $coordinates = $project->memberCoordinates($project->memberDirectories());
    $dependencies = $project->declaredLocalDependencies($coordinates);
    verify($dependencies['apps/storefront']['example/shared']['candidates'] === ['packages/shared'], 'declared local dependency candidate');
    $observed = ComposerInstallation::evidence($project, $coordinates, $dependencies);
    verify($observed['apps/storefront']['apps/storefront']['dependencies']['example/shared']['status'] === 'unknown', 'missing installation remains unknown');
    $metadata = $root.'/apps/storefront/vendor/composer';
    mkdir($metadata, 0700, true);
    file_put_contents($metadata.'/installed.json', json_encode(['packages' => [['name' => 'example/shared', 'version' => '1.0.0', 'install-path' => '../../../../packages/shared']]], JSON_THROW_ON_ERROR));
    $observed = ComposerInstallation::evidence($project, $coordinates, $dependencies);
    verify($observed['apps/storefront']['apps/storefront']['dependencies']['example/shared']['packages'][0]['member'] === 'packages/shared', 'canonical installed local source recognized');
    $executor = new class implements ProcessExecutor
    {
        /** @var list<string> */
        public array $directories = [];

        public function execute(array $command, string $directory, array $environment): int
        {
            $this->directories[] = $directory;

            return 0;
        }

        public function capture(array $command, string $directory, array $environment): string
        {
            throw new RuntimeException('Unexpected process capture.');
        }
    };
    $runner = new Runner($root, $executor);
    verify($runner->run(['routes:snapshot', 'apps/storefront']) === 0 && $runner->run(['routes:snapshot', 'apps/backoffice']) === 0, 'selected host runtime commands executed');
    verify($executor->directories === [$project->root.'/apps/storefront', $project->root.'/apps/backoffice'], 'runtime working directories isolated');
    $manifest = $manifests['apps/backoffice/composer.json'];
    $manifest['autoload']['psr-4'] = ['Storefront\\' => 'app/'];
    file_put_contents($root.'/apps/backoffice/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    verify(count($project->sources()) === 3, 'independent contexts accept repeated namespaces');
    $manifest = $manifests['composer.json'];
    $manifest['require'] = ['example/storefront' => '*', 'example/backoffice' => '*'];
    file_put_contents($root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    rejects(fn () => $project->sources(), 'Ambiguous PSR-4 namespace across source roots');
    $manifest = $manifests['composer.json'];
    $manifest['extra']['dune']['application'] = 'apps/storefront';
    file_put_contents($root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    rejects(fn () => $project->memberDirectories(), 'Declare Laravel hosts in extra.dune.workspace.members');
    file_put_contents($root.'/composer.json', json_encode($manifests['composer.json'], JSON_THROW_ON_ERROR));
    $manifest = $manifests['packages/shared/composer.json'];
    $manifest['require-dev'] = ['aiarmada/dune' => '*'];
    file_put_contents($root.'/packages/shared/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    verify(count($project->developmentDependencyErrors()) === 1 && str_contains($project->developmentDependencyErrors()[0], 'workspace root require-dev'), 'nested Dune development installation rejected');
    verify(SqlSafety::literalMutationTable('UPDATE invoices SET amount = 100') === 'invoices', 'literal foreign SQL target extraction');
    verify(SqlSafety::literalMutationTable('DELETE FROM invoices; DELETE FROM payments') === null, 'stacked SQL target remains unknown');
    verify(SqlSafety::literalMutationTable('UPDATE "Billing"."Invoices" SET amount = 100') === 'Billing.Invoices', 'quoted SQL target identity retained');
    verify(SqlSafety::literalMutationTable('UPDATE Invoices SET amount = 100') === null, 'dialect-dependent identifier remains unknown');
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
