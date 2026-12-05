<?php

declare(strict_types=1);
use Pest\Contracts\HasPrintableTestCaseName;

register_shutdown_function(static function (): void {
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
    file_put_contents($destination, json_encode((object) $files, JSON_THROW_ON_ERROR));
});
