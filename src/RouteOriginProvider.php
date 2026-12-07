<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Closure;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use ReflectionFunction;
use ReflectionObject;
use WeakMap;

final class RouteOriginProvider extends ServiceProvider
{
    public const string ROUTE_SERVICE_PROVIDER_ORIGIN = '__route_service_provider__';

    /** @var WeakMap<object, string>|null */
    private static ?WeakMap $origins = null;

    public function register(): void
    {
        $origins = self::$origins = new WeakMap;
        /** @var WeakMap<ServiceProvider, true> $wrappedProviders */
        $wrappedProviders = new WeakMap;
        /** @var WeakMap<object, true> $wrappedCallbacks */
        $wrappedCallbacks = new WeakMap;
        $activeOrigin = null;

        $record = function (string $origin) use ($origins): void {
            if (! $this->app->bound('router')) {
                return;
            }
            $router = $this->app->make('router');
            if (! is_object($router) || ! method_exists($router, 'getRoutes')) {
                return;
            }
            $routes = $router->getRoutes();
            if (! is_iterable($routes)) {
                return;
            }
            foreach ($routes as $route) {
                if (is_object($route) && ! isset($origins[$route])) {
                    $origins[$route] = $origin;
                }
            }
        };

        $resolveCallbackOrigin = static function (callable $callback): string {
            $reflection = new ReflectionFunction($callback instanceof Closure ? $callback : Closure::fromCallable($callback));
            $closureThis = $reflection->getClosureThis();
            $scopeClass = $reflection->getClosureScopeClass()?->getName();
            if (($closureThis instanceof ServiceProvider && $closureThis::class === 'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider')
                || $scopeClass === 'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider') {
                return self::ROUTE_SERVICE_PROVIDER_ORIGIN;
            }

            return self::normalizePath($reflection->getFileName());
        };

        /** @var Closure(): void $sync */
        $sync = static function (): void {};

        $wrapProviders = function () use ($wrappedProviders, $record, &$activeOrigin, &$sync): void {
            foreach ($this->app->getProviders(ServiceProvider::class) as $provider) {
                if (! $provider instanceof ServiceProvider || $provider === $this || isset($wrappedProviders[$provider])) {
                    continue;
                }
                $wrappedProviders[$provider] = true;
                $origin = $provider::class === 'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider'
                    ? self::ROUTE_SERVICE_PROVIDER_ORIGIN
                    : self::normalizePath(new ReflectionClass($provider)->getFileName());
                $provider->booting(static function () use ($record, &$activeOrigin, $origin): void {
                    if ($activeOrigin !== null) {
                        $record($activeOrigin);
                    }
                    $activeOrigin = $origin;
                });
                $provider->booted(static function () use ($record, &$activeOrigin, $origin, &$sync): void {
                    $record($origin);
                    $activeOrigin = null;
                    $sync();
                });
            }
        };

        $wrapCallbacks = function (string $propertyName) use ($wrappedCallbacks, $resolveCallbackOrigin, $record, &$activeOrigin, &$sync): void {
            for ($ref = new ReflectionObject($this->app); $ref !== false; $ref = $ref->getParentClass()) {
                if (! $ref->hasProperty($propertyName)) {
                    continue;
                }
                $property = $ref->getProperty($propertyName);
                $callbacks = $property->getValue($this->app);
                if (! is_array($callbacks)) {
                    return;
                }
                $changed = false;
                foreach ($callbacks as $index => $callback) {
                    if (! is_callable($callback) || (is_object($callback) && isset($wrappedCallbacks[$callback]))) {
                        continue;
                    }
                    $cbOrigin = $resolveCallbackOrigin($callback);
                    $wrapper = static function (mixed ...$args) use ($callback, $cbOrigin, $record, &$activeOrigin, &$sync): mixed {
                        $previousOrigin = $activeOrigin;
                        $record($previousOrigin ?? '');
                        $activeOrigin = $cbOrigin;
                        try {
                            return $callback(...$args);
                        } finally {
                            $record($cbOrigin);
                            $activeOrigin = $previousOrigin;
                            $sync();
                        }
                    };
                    $wrappedCallbacks[$wrapper] = true;
                    $callbacks[$index] = $wrapper;
                    $changed = true;
                }
                if ($changed) {
                    $property->setValue($this->app, $callbacks);
                }

                return;
            }
        };

        $sync = static function () use ($wrapProviders, $wrapCallbacks): void {
            $wrapProviders();
            $wrapCallbacks('bootingCallbacks');
            $wrapCallbacks('bootedCallbacks');
        };

        $sync();

        $bootHook = static function () use ($record, $sync): void {
            $record('');
            $sync();
        };
        $wrappedCallbacks[$bootHook] = true;
        $this->app->booting($bootHook);
    }

    public static function writeOrigins(object $router, string $destination): void
    {
        if (! method_exists($router, 'getRoutes')) {
            return;
        }
        $routes = $router->getRoutes();
        if (! is_iterable($routes)) {
            return;
        }
        /** @var WeakMap<object, string> $origins */
        $origins = self::$origins ?? new WeakMap;
        /** @var array<string, list<string>> $map */
        $map = [];
        foreach ($routes as $route) {
            if (! is_object($route) || ! method_exists($route, 'methods') || ! method_exists($route, 'uri') || ! method_exists($route, 'domain') || ! method_exists($route, 'getName')) {
                continue;
            }
            $origin = self::resolveRouteOrigin($route, $origins);
            if ($origin === '') {
                continue;
            }
            $methods = $route->methods();
            $uri = $route->uri();
            $domain = $route->domain();
            $name = $route->getName();
            if (! is_array($methods) || ! is_string($uri) || ($domain !== null && ! is_string($domain)) || ($name !== null && ! is_string($name))) {
                continue;
            }
            if (method_exists($route, 'bindingFields')) {
                $bindings = $route->bindingFields();
                if (is_iterable($bindings)) {
                    foreach ($bindings as $parameter => $field) {
                        if (is_string($parameter) && is_string($field)) {
                            $uri = str_replace('{'.$parameter.'}', '{'.$parameter.':'.$field.'}', $uri);
                        }
                    }
                }
            }
            $stringMethods = array_values(array_filter($methods, is_string(...)));
            $key = json_encode([$domain, implode('|', $stringMethods), $uri, RouteSnapshot::normalizeName($name)], JSON_THROW_ON_ERROR);
            if (! in_array($origin, $map[$key] ?? [], true)) {
                $map[$key][] = $origin;
            }
        }
        file_put_contents($destination, json_encode((object) $map, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /** @param WeakMap<object, string> $origins */
    private static function resolveRouteOrigin(object $route, WeakMap $origins): string
    {
        if (method_exists($route, 'getAction')) {
            $uses = $route->getAction('uses');
            if ($uses instanceof Closure) {
                return self::normalizePath(new ReflectionFunction($uses)->getFileName());
            }
            if (is_string($uses) && ! str_contains($uses, 'SerializableClosure')) {
                $controller = method_exists($route, 'getControllerClass')
                    ? $route->getControllerClass()
                    : explode('@', ltrim($uses, '\\'), 2)[0];
                if (is_string($controller)) {
                    $normalized = ltrim($controller, '\\');
                    if ($normalized !== ''
                        && ! in_array($normalized, ['Illuminate\\Routing\\RedirectController', 'Illuminate\\Routing\\ViewController'], true)
                        && class_exists($normalized)) {
                        return self::normalizePath(new ReflectionClass($normalized)->getFileName());
                    }
                }
            }
        }

        return $origins[$route] ?? '';
    }

    private static function normalizePath(string|false $file): string
    {
        if (! is_string($file) || $file === '') {
            return '';
        }

        return str_replace('\\', '/', realpath($file) ?: $file);
    }
}
