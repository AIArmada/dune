<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Closure;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\ViewController;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use ReflectionFunction;
use RuntimeException;

final class RouteOriginProvider extends ServiceProvider
{
    public const string ROUTE_SERVICE_PROVIDER_ORIGIN = '__route_service_provider__';

    public function register(): void
    {
        $router = $this->app->make('router');
        if (! $router instanceof Router || ! $router->getRoutes() instanceof RouteCollection) {
            throw new RuntimeException('Cannot instrument Laravel route registration.');
        }
        $router->setRoutes(new RouteOriginCollection($router->getRoutes()));
    }

    public static function writeOrigins(Router $router, string $destination): void
    {
        $routes = $router->getRoutes();
        if (! $routes instanceof RouteOriginCollection) {
            throw new RuntimeException('Missing instrumented Laravel route collection.');
        }
        $map = [];
        foreach ($routes as $route) {
            $uri = $route->uri();
            foreach ($route->bindingFields() as $parameter => $field) {
                $uri = str_replace('{'.$parameter.'}', '{'.$parameter.':'.$field.'}', $uri);
            }
            $key = RouteSnapshot::provenanceSignature($route->domain(), implode('|', $route->methods()), $uri, $route->getName());
            $map[$key][] = [
                'registration' => $routes->origin($route),
                'handler' => self::resolveHandlerOrigin($route),
            ];
        }
        if (is_link($destination) || file_put_contents($destination, json_encode(['schema' => 1, 'routes' => (object) $map], JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write route origin evidence.');
        }
    }

    private static function resolveHandlerOrigin(Route $route): string
    {
        $uses = $route->getAction('uses');
        if ($uses instanceof Closure) {
            return self::normalizePath(new ReflectionFunction($uses)->getFileName());
        }
        if (is_string($uses) && ! str_contains($uses, 'SerializableClosure')) {
            $controller = $route->getControllerClass();
            if (is_string($controller)) {
                $normalized = ltrim($controller, '\\');
                if ($normalized !== ''
                    && ! in_array($normalized, [RedirectController::class, ViewController::class], true)
                    && class_exists($normalized)) {
                    return self::normalizePath(new ReflectionClass($normalized)->getFileName());
                }
            }
        }

        return '';
    }

    public static function normalizePath(string|false $file): string
    {
        if (! is_string($file) || $file === '') {
            return '';
        }

        return str_replace('\\', '/', realpath($file) ?: $file);
    }
}
