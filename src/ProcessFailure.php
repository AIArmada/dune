<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use Throwable;

final class ProcessFailure extends RuntimeException
{
    public function __construct(string $message, public readonly string $output, public readonly int $exitStatus, Throwable $previous)
    {
        parent::__construct($message, $exitStatus, $previous);
    }
}
