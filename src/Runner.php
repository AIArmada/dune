<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class Runner
{
    private Project $project;

    private Installer $installer;

    public function __construct(string $root)
    {
        $this->project = new Project($root);
        $this->installer = new Installer($this->project);
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        if (count($args) !== 1) {
            fwrite(STDERR, "Usage: dune install|sync|doctor|check|lint|format|analyse|refactor|architecture|test|ci|inventory|rules\n");

            return 2;
        }

        return match ($args[0]) {
            'install', 'sync' => $this->install(),
            'doctor' => $this->report($this->installer->drift()),
            'architecture' => $this->report((new Architecture($this->project))->check()),
            'lint' => $this->lint(),
            'format' => $this->tool('pint', []),
            'analyse' => $this->analyse(),
            'refactor' => $this->tool('rector', ['process', '--config=.dune/rector.php']),
            'check' => $this->check(),
            'test', 'ci' => $this->ci(),
            'inventory' => $this->output($this->project->sources()),
            'rules' => $this->output(Architecture::RULES),
            default => throw new RuntimeException('Unknown Dune command: '.$args[0]),
        };
    }

    private function install(): int
    {
        $this->installer->install();
        fwrite(STDOUT, "Dune configured. Review and commit the managed files.\n");

        return 0;
    }

    private function ci(): int
    {
        $drift = $this->installer->drift();

        return $drift === [] ? $this->process(['composer', 'test']) : $this->report($drift);
    }

    private function check(): int
    {
        $drift = $this->installer->drift();
        if ($drift !== []) {
            return $this->report($drift);
        }

        $results = [$this->report((new Architecture($this->project))->check()), $this->lint(), $this->analyse()];

        return max($results);
    }

    private function lint(): int
    {
        return max($this->tool('pint', ['--test']), $this->tool('rector', ['process', '--dry-run', '--config=.dune/rector.php']));
    }

    private function analyse(): int
    {
        $paths = array_values(array_unique(array_column($this->project->sources(), 'path')));
        foreach (['routes', 'config', 'database'] as $path) {
            if (is_dir($this->project->root.'/'.$path)) {
                $paths[] = $path;
            }
        }

        return $this->tool('phpstan', ['analyse', '--configuration=.dune/phpstan.neon', '--no-progress', ...$paths]);
    }

    /** @param list<string> $args */
    private function tool(string $name, array $args): int
    {
        $binary = $this->project->root.'/vendor/bin/'.$name;
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: '.$name.'. Run composer install.');
        }

        return $this->process([PHP_BINARY, $binary, ...$args]);
    }

    /** @param list<string> $command */
    private function process(array $command): int
    {
        $process = new Process($command, $this->project->root, null, null, null);

        return $process->run(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
    }

    /** @param list<string> $errors */
    private function report(array $errors): int
    {
        foreach ($errors as $error) {
            fwrite(STDERR, $error.PHP_EOL);
        }

        return $errors === [] ? 0 : 1;
    }

    private function output(mixed $value): int
    {
        fwrite(STDOUT, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);

        return 0;
    }
}
