<?php

declare(strict_types=1);

namespace AIArmada\Dune\Drivers;

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\ProcessFailure;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

final readonly class ProcessRunner implements ProcessExecutor
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function execute(array $command, string $directory, array $environment): int
    {
        $process = new Process($command, $directory, $environment, null, null);

        return $process->run(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function capture(array $command, string $directory, array $environment): string
    {
        $process = new Process($command, $directory, $environment, null, null);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            throw new ProcessFailure($exception->getMessage(), $process->getOutput(), $process->getExitCode() ?? 2, $process->getErrorOutput(), $exception);
        }

        if ($process->getErrorOutput() !== '') {
            fwrite(STDERR, $process->getErrorOutput());
        }

        return $process->getOutput();
    }
}
