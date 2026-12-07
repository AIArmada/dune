<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use WeakMap;

final class RouteOriginProvider extends ServiceProvider
{
    public const string ROUTE_SERVICE_PROVIDER_ORIGIN = '__route_service_provider__';

    /** @var WeakMap<object, string>|null */
    private static ?WeakMap $origins = null;

    public function register(): void
    {
        self::$origins = new WeakMap;
        $this->app->booting(function (): void {
            if (! $this->app->bound('router')) {
                return;
            }
            $router = $this->app->make('router');
            if (! is_object($router) || ! method_exists($router, 'getRoutes')) {
                return;
            }
            $origins = self::$origins ??= new WeakMap;
            $activeOrigin = null;
            $record = static function (string $origin) use ($router, $origins): void {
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
            $record('');
            foreach ($this->app->getProviders(ServiceProvider::class) as $provider) {
                if (! $provider instanceof ServiceProvider) {
                    continue;
                }
                if ($provider::class === 'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider') {
                    $origin = self::ROUTE_SERVICE_PROVIDER_ORIGIN;
                } else {
                    $file = new ReflectionClass($provider)->getFileName();
                    $normalized = is_string($file) ? (realpath($file) ?: $file) : '';
                    $origin = str_replace('\\', '/', $normalized);
                }
                $provider->booting(static function () use ($record, &$activeOrigin, $origin): void {
                    if ($activeOrigin !== null) {
                        $record($activeOrigin);
                    }
                    $activeOrigin = $origin;
                });
                $provider->booted(static function () use ($record, &$activeOrigin, $origin): void {
                    $record($origin);
                    $activeOrigin = null;
                });
            }
        });
    }

    public static function writeOrigins(object $router, string $destination): void
    {
        $origins = self::$origins;
        if ($origins === null || ! method_exists($router, 'getRoutes')) {
            return;
        }
        $routes = $router->getRoutes();
        if (! is_iterable($routes)) {
            return;
        }
        /** @var array<string, list<string>> $map */
        $map = [];
        foreach ($routes as $route) {
            if (! is_object($route) || ! isset($origins[$route]) || ! method_exists($route, 'methods') || ! method_exists($route, 'uri') || ! method_exists($route, 'domain') || ! method_exists($route, 'getName')) {
                continue;
            }
            $origin = $origins[$route];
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
            $key = json_encode([$domain, implode('|', $stringMethods), $uri, $name], JSON_THROW_ON_ERROR);
            if (! in_array($origin, $map[$key] ?? [], true)) {
                $map[$key][] = $origin;
            }
        }
        file_put_contents($destination, json_encode((object) $map, JSON_THROW_ON_ERROR), LOCK_EX);
    }
}
