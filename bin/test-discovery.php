<?php

declare(strict_types=1);

use Pest\Contracts\HasPrintableTestCaseName;
use Pest\Logging\Converter;
use Pest\TestSuite;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;

$workingDirectory = getcwd() ?: throw new RuntimeException('Cannot determine working directory.');
$root = rtrim(str_replace('\\', '/', realpath($workingDirectory) ?: $workingDirectory), '/');
$autoload = getenv('DUNE_TEST_DISCOVERY_AUTOLOAD');
if ($autoload === false || ! is_file($autoload)) {
    throw new RuntimeException('Missing Composer autoload for Pest discovery.');
}
require_once $autoload;

$subscriber = new class($root) implements LoadedSubscriber
{
    /** @var array<string, string> */
    public array $identities = [];

    public function __construct(private readonly string $root) {}

    public function notify(Loaded $event): void
    {
        $converter = new Converter($this->root);
        foreach ($event->testSuite()->tests()->asArray() as $test) {
            if ($test instanceof TestMethod) {
                $this->identities[$test->id()] = $converter->getTrimmedTestClassName($test).'::'.$converter->getTestCaseMethodName($test);
            }
        }
    }
};
Facade::instance()->registerSubscriber($subscriber);

register_shutdown_function(static function () use ($subscriber, $root): void {
    $destination = getenv('DUNE_TEST_DISCOVERY_MAP');
    if ($destination === false || $destination === '') {
        return;
    }
    $files = [];
    foreach (get_declared_classes() as $class) {
        if (! is_subclass_of($class, HasPrintableTestCaseName::class) || ! property_exists($class, '__filename')) {
            continue;
        }
        $property = new ReflectionProperty($class, '__filename');
        if ($property->isStatic() && $property->isInitialized()) {
            $file = $property->getValue();
            if (is_string($file)) {
                $normalized = str_replace('\\', '/', realpath($file) ?: $file);
                $files[$class] = str_starts_with($normalized, $root.'/')
                    ? substr($normalized, strlen($root) + 1)
                    : $normalized;
            }
        }
    }
    $pestRoot = rtrim(str_replace('\\', '/', TestSuite::getInstance()->rootPath), '/');
    if (file_put_contents($destination, json_encode(['root' => $root, 'pestRoot' => $pestRoot, 'files' => (object) $files, 'identities' => (object) $subscriber->identities], JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot write test discovery metadata.');
    }
});
