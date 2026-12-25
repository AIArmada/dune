<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

function oracleLibc(): mixed
{
    return FFI::cdef('int close(int fd);');
}

function oraclePrctlLibc(): mixed
{
    return FFI::cdef('int prctl(int option, unsigned long arg2, unsigned long arg3, unsigned long arg4, unsigned long arg5);');
}
use Illuminate\Database\Query\Builder;

/** @return ReflectionClass<object> */
function fixtureClass(string $name): ReflectionClass
{
    if (! class_exists($name)) {
        throw new RuntimeException('Missing fixture class: '.$name);
    }

    return new ReflectionClass($name);
}

function fixtureHasMethod(string $name, string $method): bool
{
    return class_exists($name) && method_exists($name, $method);
}

/** @return list<mixed>|null */
function decodeRequestCases(string $raw): ?array
{
    if ($raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null) || ! array_is_list($decoded['cases'])) {
        throw new RuntimeException('Invalid oracle request payload.');
    }

    return $decoded['cases'];
}

/**
 * @param  list<string>  $parameterTypes
 */
function validateHandleSignature(ReflectionClass $class, array $parameterTypes, string $returnType): void
{
    $method = $class->getMethod('handle');
    if (! $method->isPublic() || $method->isStatic() || $method->isAbstract() || $method->returnsReference()) {
        throw new RuntimeException('Invalid fixture signature.');
    }
    $declaredReturn = $method->getReturnType();
    if (! $declaredReturn instanceof ReflectionNamedType || $declaredReturn->getName() !== $returnType || $declaredReturn->allowsNull()) {
        throw new RuntimeException('Invalid fixture signature.');
    }
    $parameters = $method->getParameters();
    if (count($parameters) !== count($parameterTypes)) {
        throw new RuntimeException('Invalid fixture signature.');
    }
    foreach ($parameterTypes as $index => $expectedType) {
        $declared = $parameters[$index]->getType();
        if (! $declared instanceof ReflectionNamedType || $declared->getName() !== $expectedType || $declared->allowsNull() || $parameters[$index]->isVariadic() || $parameters[$index]->isOptional() || $parameters[$index]->isPassedByReference()) {
            throw new RuntimeException('Invalid fixture signature.');
        }
    }
}

/**
 * @param  list<mixed>  $cases
 * @return list<mixed>
 */
function publicApiResults(array $cases): array
{
    $implementation = fixtureClass('App\\Features\\Billing\\Actions\\CalculateFee');
    $quote = fixtureClass('App\\Features\\Shipping\\Actions\\Quote');
    $parameter = $quote->getConstructor()?->getParameters()[0] ?? null;
    $contract = $parameter?->getType();
    if (! $contract instanceof ReflectionNamedType || ! str_starts_with($contract->getName(), 'App\\Features\\Billing\\Api\\') || ! interface_exists($contract->getName()) || ! $implementation->implementsInterface($contract->getName()) || ! $quote->hasMethod('handle')) {
        throw new RuntimeException('Invalid public-api fixture contract.');
    }
    foreach ([$implementation, $quote] as $fixtureClass) {
        validateHandleSignature($fixtureClass, ['int'], 'int');
    }
    $instance = $quote->newInstance($implementation->newInstance());
    $handle = $quote->getMethod('handle');
    $results = [];
    foreach ($cases as $subtotal) {
        if (! is_int($subtotal)) {
            throw new RuntimeException('Invalid public-api case.');
        }
        $value = $handle->invoke($instance, $subtotal);
        if (! is_int($value)) {
            throw new RuntimeException('Invalid public-api result.');
        }
        $results[] = $value;
    }
    $contractName = $contract->getName();
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/D', $contractName) !== 1) {
        throw new RuntimeException('Invalid public-api fixture contract.');
    }
    $double = eval('return new class implements '.$contractName.' { public function handle(int $subtotal): int { return intdiv($subtotal * 10, 100) + 3; } };');
    if (! is_object($double)) {
        throw new RuntimeException('Invalid public-api replacement calculator.');
    }
    $doubleInstance = $quote->newInstance($double);
    foreach ([0, 100, 1000, 20000] as $probe) {
        $expected = $probe + intdiv($probe * 10, 100) + 3;
        if ($handle->invoke($doubleInstance, $probe) !== $expected) {
            throw new RuntimeException('Quote does not delegate to a replacement fee calculator.');
        }
    }

    return $results;
}

/**
 * @param  list<mixed>  $cases
 * @return list<array{query: string, bindings: mixed}>
 */
function writeOwnerResults(array $cases): array
{
    $writer = fixtureClass('App\\Features\\Billing\\Actions\\IssueInvoice');
    if (fixtureHasMethod('App\\Features\\Shipping\\Queries\\InvoiceQuery', 'write') || ! $writer->hasMethod('handle')) {
        throw new RuntimeException('Invalid write-owner fixture contract.');
    }
    $connection = new Connection(static fn (): never => throw new RuntimeException('Unexpected real database connection.'));
    validateHandleSignature($writer, [Builder::class, 'int', 'int'], 'void');
    $instance = $writer->newInstance();
    $handle = $writer->getMethod('handle');
    $results = [];
    foreach ($cases as $case) {
        if (! is_array($case) || ! is_int($case[0] ?? null) || ! is_int($case[1] ?? null)) {
            throw new RuntimeException('Invalid write-owner case.');
        }
        $queries = $connection->pretend(fn () => $handle->invoke($instance, $connection->table('unrelated_table'), $case[0], $case[1]));
        if (count($queries) !== 1) {
            throw new RuntimeException('Unexpected write-owner query count.');
        }
        $query = $queries[0]['query'] ?? null;
        if (! is_string($query)) {
            throw new RuntimeException('Missing write-owner query.');
        }
        if (preg_match('/insert into "invoices" \(([^)]*)\)/i', $query, $columnMatch) !== 1) {
            throw new RuntimeException('Missing write-owner insert columns.');
        }
        $columns = array_map(static fn (string $column): string => trim($column, " \t\"`"), explode(',', $columnMatch[1]));
        if ($columns !== ['id', 'amount']) {
            throw new RuntimeException('Write-owner insert columns must be [id, amount].');
        }
        $results[] = ['query' => $query, 'bindings' => $queries[0]['bindings'] ?? null];
    }

    return $results;
}

(static function (): void {
    $arguments = $_SERVER['argv'] ?? [];
    $task = is_array($arguments) && is_string($arguments[1] ?? null) ? $arguments[1] : '';
    $root = is_array($arguments) && is_string($arguments[2] ?? null) ? $arguments[2] : '';
    $fdArg = is_array($arguments) && is_string($arguments[3] ?? null) ? $arguments[3] : '3';
    $resultFd = ctype_digit($fdArg) ? (int) $fdArg : 3;
    $requireParentDeath = getenv('DUNE_EVAL_REQUIRE_PARENT_DEATH') === '1';
    unset($arguments);
    $_SERVER['argv'] = [];
    $_SERVER['argc'] = 0;
    $GLOBALS['argv'] = [];
    $GLOBALS['argc'] = 0;
    $allowedEnvironment = ['PATH' => true, 'TMPDIR' => true, 'SystemRoot' => true];
    foreach (array_keys($_SERVER) as $serverKey) {
        if (! isset($allowedEnvironment[$serverKey])) {
            unset($_SERVER[$serverKey]);
        }
    }
    foreach (array_keys($_ENV) as $envKey) {
        if (! isset($allowedEnvironment[$envKey])) {
            unset($_ENV[$envKey]);
        }
    }
    foreach (array_keys(getenv()) as $envKey) {
        if (! isset($allowedEnvironment[$envKey])) {
            putenv($envKey);
        }
    }
    unset($allowedEnvironment);

    $raw = '';
    $stdin = fopen('php://stdin', 'r');
    if ($stdin !== false) {
        if (! stream_isatty($stdin)) {
            $contents = stream_get_contents($stdin);
            if ($contents !== false) {
                $raw = $contents;
            }
        }
        fclose($stdin);
    }
    try {
        $cases = decodeRequestCases($raw);
    } catch (Throwable) {
        exit(1);
    }
    unset($raw);
    $requested = $cases !== null;
    $resultStream = null;
    if ($requested) {
        $resultStream = fopen('php://fd/'.$resultFd, 'w');
        if ($resultStream === false) {
            exit(1);
        }
    }
    if ($root === '' || ! is_file($root.'/vendor/autoload.php')) {
        if ($resultStream !== null) {
            fclose($resultStream);
        }
        exit(1);
    }

    /** @return list<mixed> */
    $compute = static function () use ($task, $root, $cases): array {
        $baselineLevel = ob_get_level();
        $outputBytes = 0;
        $handlerFinalized = false;
        ob_start(static function (string $buffer, int $phase = 0) use (&$outputBytes, &$handlerFinalized): string {
            $outputBytes += strlen($buffer);
            if (($phase & PHP_OUTPUT_HANDLER_END) !== 0) {
                $handlerFinalized = true;
            }

            return '';
        });
        try {
            require $root.'/vendor/autoload.php';
            spl_autoload_register(static function (string $class) use ($root): void {
                if (str_starts_with($class, 'App\\')) {
                    $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
                    if (is_file($file)) {
                        require_once $file;
                    }
                }
            });
            if ($task === 'public-api') {
                if ($cases !== null) {
                    $results = publicApiResults($cases);
                } else {
                    $results = publicApiResults([0, 100, 1000, 199]);
                    if ($results !== [0, 105, 1050, 208]) {
                        throw new RuntimeException('Public API fixture check failed.');
                    }
                }
            } elseif ($task === 'write-owner') {
                if ($cases !== null) {
                    $results = writeOwnerResults($cases);
                } else {
                    $selfCases = [[42, 100], [7, 199], [0, 0]];
                    $results = writeOwnerResults($selfCases);
                    foreach ($selfCases as $index => $case) {
                        $row = $results[$index] ?? null;
                        if (! is_array($row) || $row['bindings'] !== $case || ! str_contains(strtolower($row['query']), 'insert into "invoices"')) {
                            throw new RuntimeException('Write owner fixture check failed.');
                        }
                    }
                }
            } else {
                throw new RuntimeException('Unknown oracle task.');
            }
            if (ob_get_level() !== $baselineLevel + 1 || $handlerFinalized) {
                throw new RuntimeException('Oracle fixture left output buffering unbalanced.');
            }
        } catch (Throwable $exception) {
            while (ob_get_level() > $baselineLevel) {
                $levelBefore = ob_get_level();
                ob_get_clean();
                if (ob_get_level() >= $levelBefore) {
                    break;
                }
            }
            throw $exception;
        }
        ob_get_clean();
        if ($outputBytes > 1_048_576) {
            throw new RuntimeException('Oracle fixture output exceeds the size cap.');
        }

        return $results;
    };

    $results = null;
    if ($requested && function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
        $stream = $resultStream;
        $socketPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($socketPair === false) {
            fclose($stream);
            exit(1);
        }
        $parentPid = function_exists('posix_getpid') ? posix_getpid() : 0;
        $childPid = pcntl_fork();
        if ($childPid === -1) {
            fclose($stream);
            exit(1);
        }
        if ($childPid === 0) {
            fclose($socketPair[0]);
            fclose($stream);
            $descriptorClosed = false;
            try {
                if (extension_loaded('ffi')) {
                    $libc = oracleLibc();
                    $closed = $libc->close($resultFd);
                    $descriptorClosed = $closed === 0;
                } elseif (function_exists('posix_close')) {
                    $descriptorClosed = posix_close($resultFd);
                }
            } catch (Throwable) {
                $descriptorClosed = false;
            }
            if (! $descriptorClosed) {
                fclose($socketPair[1]);
                exit(1);
            }
            $parentDeathRegistered = false;
            try {
                if (extension_loaded('ffi')) {
                    $prctlLibc = oraclePrctlLibc();
                    $parentDeathRegistered = $prctlLibc->prctl(1, 9, 0, 0, 0) === 0;
                }
            } catch (Throwable) {
                $parentDeathRegistered = false;
            }
            if (($requireParentDeath && ! $parentDeathRegistered) || ($parentPid !== 0 && function_exists('posix_getppid') && posix_getppid() !== $parentPid)) {
                fclose($socketPair[1]);
                exit(1);
            }
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGTERM, static fn (): never => exit(1));
                pcntl_signal(SIGALRM, static fn (): never => exit(1));
            }
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(110);
            }
            try {
                $childResults = $compute();
                $childPayload = json_encode(['results' => $childResults], JSON_THROW_ON_ERROR);
                $offset = 0;
                while ($offset < strlen($childPayload)) {
                    $written = fwrite($socketPair[1], substr($childPayload, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Cannot write oracle child results.');
                    }
                    $offset += $written;
                }
                fflush($socketPair[1]);
                fclose($socketPair[1]);
                exit(0);
            } catch (Throwable) {
                fclose($socketPair[1]);
                exit(1);
            }
        }
        fclose($socketPair[1]);
        stream_set_blocking($socketPair[0], false);
        $childBuffer = '';
        $deadline = microtime(true) + 115.0;
        $timedOut = false;
        while (! feof($socketPair[0])) {
            $read = [$socketPair[0]];
            $write = null;
            $except = null;
            $ready = stream_select($read, $write, $except, 1);
            if (microtime(true) > $deadline) {
                $timedOut = true;

                break;
            }
            if ($ready === false || $ready === 0) {
                continue;
            }
            $chunk = fread($socketPair[0], 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $childBuffer .= $chunk;
            if (strlen($childBuffer) > 1_048_576) {
                $timedOut = true;

                break;
            }
        }
        fclose($socketPair[0]);
        if ($timedOut && function_exists('posix_kill')) {
            posix_kill($childPid, SIGKILL);
        }
        $status = 0;
        pcntl_waitpid($childPid, $status);
        $childExit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 1;
        if ($timedOut || $childExit !== 0) {
            fclose($stream);
            exit(1);
        }
        if (substr_count($childBuffer, '"results"') !== 1) {
            fclose($stream);
            exit(1);
        }
        try {
            $childDecoded = json_decode($childBuffer, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            fclose($stream);
            exit(1);
        }
        if (! is_array($childDecoded) || ! is_array($childDecoded['results'] ?? null) || ! array_is_list($childDecoded['results'])) {
            fclose($stream);
            exit(1);
        }
        $results = $childDecoded['results'];
    } elseif ($requested) {
        fclose($resultStream);
        exit(1);
    } else {
        try {
            $results = $compute();
        } catch (Throwable) {
            exit(1);
        }
    }

    if ($resultStream !== null) {
        $payload = json_encode(['task' => $task, 'complete' => true, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
        if (fwrite($resultStream, $payload) === false) {
            fclose($resultStream);
            exit(1);
        }
        fflush($resultStream);
        fclose($resultStream);
    }

    exit(0);
})();
