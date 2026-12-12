<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

function w101Fixture(array $files, Closure $test): void
{
    $root = sys_get_temp_dir().'/dune-w101-'.bin2hex(random_bytes(8));
    mkdir($root, 0775, true);
    try {
        foreach ($files as $path => $content) {
            if (! is_string($path) || ! is_string($content)) {
                throw new InvalidArgumentException('Fixture paths and contents must be strings.');
            }
            $file = $root.'/'.$path;
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, $content);
        }
        $test($root);
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
}

function w101Phpstan(string $root, string $path): string
{
    $config = $root.'/phpstan.neon';
    file_put_contents($config, "parameters:\n    level: 8\n");
    $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', 'analyse', '--configuration='.$config, '--no-progress', '--error-format=raw', $root.'/'.$path]);
    $process->run();

    return $process->getOutput().$process->getErrorOutput();
}

function w101Mixed(mixed $value): mixed
{
    return $value;
}

function w101WouldOverflow(int $left, int $right): bool
{
    if ($left === 0 || $right === 0) {
        return false;
    }

    if ($left > 0) {
        return $right > 0
            ? $left > intdiv(PHP_INT_MAX, $right)
            : $right < intdiv(PHP_INT_MIN, $left);
    }

    return $right > 0
        ? $left < intdiv(PHP_INT_MIN, $right)
        : $left < intdiv(PHP_INT_MAX, $right);
}

it('keeps integer overflow guards live at runtime', function (): void {
    expect(w101Mixed(PHP_INT_MAX + 1))->not->toBeInt()
        ->and(w101Mixed(array_sum([PHP_INT_MAX, 1])))->not->toBeInt()
        ->and(w101Mixed(PHP_INT_MAX * 2))->not->toBeInt()
        ->and(w101Mixed(PHP_INT_MIN * -1))->not->toBeInt()
        ->and(w101Mixed(2 * 3))->toBeInt();
});

it('proves the comparison-before-multiply rewrite equivalent to the overflow guard', function (int $left, int $right): void {
    $product = $left * $right;
    $overflowed = ! is_int(w101Mixed($product));

    expect(w101WouldOverflow($left, $right))->toBe($overflowed);
})->with([
    [1, 1],
    [2, 3],
    [PHP_INT_MAX, 1],
    [PHP_INT_MAX, 2],
    [3037000500, 3037000500],
    [3037000499, 3037000499],
    [PHP_INT_MIN, 1],
    [PHP_INT_MIN, -1],
    [PHP_INT_MIN, 2],
    [PHP_INT_MIN, -2],
    [-1, PHP_INT_MAX],
    [-2, PHP_INT_MAX],
    [-2, PHP_INT_MIN],
    [-1, PHP_INT_MIN],
    [0, PHP_INT_MIN],
    [PHP_INT_MIN, 0],
    [-3, -3],
    [-PHP_INT_MAX, -1],
    [-PHP_INT_MAX, -2],
]);

it('keeps numeric string array key coercion live at runtime', function (): void {
    foreach (['123', '0', '-5', '9223372036854775807', '-9223372036854775808'] as $key) {
        expect(is_int(w101Mixed(array_key_first([$key => true]))))->toBeTrue();
    }
    foreach (['0123', '+123', ' 123', '123 ', '9223372036854775808', '-9223372036854775809', '1e3', '-0', 'abc'] as $key) {
        expect(is_int(w101Mixed(array_key_first([$key => true]))))->toBeFalse();
    }
});

it('proves the canonical string check equivalent to array key coercion', function (string $key): void {
    expect($key === (string) (int) $key)->toBe(is_int(w101Mixed(array_key_first([$key => true]))));
})->with([
    '123', '0', '-5', '9223372036854775807', '-9223372036854775808',
    '0123', '+123', ' 123', '123 ', '9223372036854775808', '-9223372036854775809', '1e3', '-0', 'abc', '00',
]);

it('documents the phpstan integer overflow modelling defect in a minimal fixture', function (): void {
    w101Fixture([
        'src/Guard.php' => <<<'PHP'
<?php
declare(strict_types=1);
function w101Multiply(int $quantity, int $packageQuantity): int {
    $product = $quantity * $packageQuantity;
    if (! is_int($product)) {
        throw new InvalidArgumentException('overflow');
    }
    return $product;
}
PHP,
    ], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->toContain('will always evaluate to true');
    });
});

it('accepts a sign-complete overflow-safe multiplication guard in a minimal fixture', function (): void {
    w101Fixture([
        'src/Guard.php' => <<<'PHP_WRAP'
        <?php
        declare(strict_types=1);
        function w101WouldOverflow(int $left, int $right): bool {
            if ($left === 0 || $right === 0) {
                return false;
            }
            if ($left > 0) {
                return $right > 0
                    ? $left > intdiv(PHP_INT_MAX, $right)
                    : $right < intdiv(PHP_INT_MIN, $left);
            }
            return $right > 0
                ? $left < intdiv(PHP_INT_MIN, $right)
                : $left < intdiv(PHP_INT_MAX, $right);
        }
        function w101MultiplySafe(int $left, int $right): int {
            if (w101WouldOverflow($left, $right)) {
                throw new InvalidArgumentException('overflow');
            }
            return $left * $right;
        }
        PHP_WRAP,
    ], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->not->toContain('will always evaluate to true');
    });
});

it('documents the phpstan numeric key coercion modelling defect in a minimal fixture', function (): void {
    w101Fixture([
        'src/Key.php' => <<<'PHP'
<?php
declare(strict_types=1);
function w101IsIntKey(string $key): bool {
    if ($key === '') {
        return false;
    }
    return is_int(array_key_first([$key => true]));
}
PHP,
    ], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->toContain('will always evaluate to false');
    });
});

it('accepts the canonical numeric key check in a minimal fixture', function (): void {
    w101Fixture([
        'src/Key.php' => <<<'PHP'
<?php
declare(strict_types=1);
function w101IsIntKeySafe(string $key): bool {
    return $key === (string) (int) $key;
}
PHP,
    ], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->not->toContain('will always evaluate to false');
    });
});

it('reports a trait used zero times only when no class in the analysis uses it', function (): void {
    $trait = <<<'PHP'
<?php
declare(strict_types=1);
trait W101ContractTests {
    abstract protected function createThing(): int;
    public function testThingValue(): int { return $this->createThing(); }
}
PHP;
    w101Fixture(['src/W101ContractTests.php' => $trait], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->toContain('is used zero times and is not analysed');
    });
    w101Fixture([
        'src/W101ContractTests.php' => $trait,
        'src/User.php' => <<<'PHP'
<?php
declare(strict_types=1);
final class W101User {
    use W101ContractTests;
    protected function createThing(): int { return 1; }
}
PHP,
    ], function (string $root): void {
        expect(w101Phpstan($root, 'src'))->not->toContain('is used zero times and is not analysed');
    });
});

it('keeps exact runtime class allowlists behind a string-returning boundary', function (): void {
    w101Fixture([
        'src/Unsafe.php' => <<<'PHP'
<?php
declare(strict_types=1);
final class W101AllowedModel {}
trait W101UnsafeAllowlist {
    public function shouldAudit(): bool {
        return in_array(static::class, [W101AllowedModel::class], true);
    }
}
final class W101UnsafeHarness { use W101UnsafeAllowlist; }
PHP,
        'src/Safe.php' => <<<'PHP'
<?php
declare(strict_types=1);
final class W101SafeAllowedModel {}
trait W101SafeAllowlist {
    private function runtimeModelClass(): string {
        return get_class($this);
    }
    public function shouldAudit(): bool {
        return in_array($this->runtimeModelClass(), [W101SafeAllowedModel::class], true);
    }
}
final class W101SafeHarness { use W101SafeAllowlist; }
PHP,
    ], function (string $root): void {
        $output = w101Phpstan($root, 'src');

        expect($output)->toContain('Unsafe.php')
            ->and($output)->not->toContain('Safe.php');
    });
});
