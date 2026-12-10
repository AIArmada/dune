<?php

declare(strict_types=1);

namespace AIArmada\Dune\Contracts;

use RuntimeException;

interface ProcessExecutor
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function execute(array $command, string $directory, array $environment): int;

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     *
     * @throws RuntimeException ProcessFailure on nonzero exit, retaining stdout, stderr and status.
     */
    public function capture(array $command, string $directory, array $environment): string;
}
