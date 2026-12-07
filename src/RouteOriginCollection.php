<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Http\Controllers\HealthCheck;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use ReflectionClass;
use WeakMap;

final class RouteOriginCollection extends RouteCollection
{
    /** @var WeakMap<Route, string> */
    private WeakMap $origins;

    public function __construct(RouteCollection $existing)
    {
        $this->origins = new WeakMap;
        foreach ($existing as $route) {
            parent::add($route);
        }
    }

    public function add(Route $route): Route
    {
        $this->origins[$route] = $this->registrationOrigin($route);

        return parent::add($route);
    }

    public function origin(Route $route): string
    {
        return $this->origins[$route] ?? '';
    }

    private function registrationOrigin(Route $route): string
    {
        $framework = dirname((string) new ReflectionClass(RouteCollection::class)->getFileName(), 2).'/';
        $framework = RouteOriginProvider::normalizePath($framework).'/';
        $healthRegistration = RouteOriginProvider::normalizePath(new ReflectionClass(ApplicationBuilder::class)->getFileName());
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = RouteOriginProvider::normalizePath($frame['file'] ?? false);
            if ($file === '' || $file === __FILE__ || $file === __DIR__.'/RouteOriginProvider.php') {
                continue;
            }
            if ($file === $healthRegistration && ltrim((string) $route->getControllerClass(), '\\') === HealthCheck::class) {
                return RouteOriginProvider::ROUTE_SERVICE_PROVIDER_ORIGIN;
            }
            if (str_starts_with($file, $framework.'Routing/')
                || str_starts_with($file, $framework.'Support/Facades/')
                || str_starts_with($file, $framework.'Support/Traits/')
                || str_starts_with($file, $framework.'Macroable/')) {
                continue;
            }

            return $file;
        }

        return '';
    }
}
