<?php

declare(strict_types=1);
use Pest\Contracts\HasPrintableTestCaseName;
use Pest\Logging\Converter;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;

require_once getcwd().'/vendor/autoload.php';

$subscriber = new class implements LoadedSubscriber
{
    public array $identities = [];

    public function notify(Loaded $event): void
    {
        $converter = new Converter(getcwd());
        foreach ($event->testSuite()->tests()->asArray() as $test) {
            if ($test instanceof TestMethod) {
                $this->identities[$test->id()] = $converter->getTrimmedTestClassName($test).'::'.$converter->getTestCaseMethodName($test);
            }
        }
    }
};
Facade::instance()->registerSubscriber($subscriber);

register_shutdown_function(static function () use ($subscriber): void {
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
                $files[$class] = $file;
            }
        }
    }
    file_put_contents($destination, json_encode(['files' => (object) $files, 'identities' => (object) $subscriber->identities], JSON_THROW_ON_ERROR));
});
