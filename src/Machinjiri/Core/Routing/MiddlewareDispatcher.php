<?php

namespace Mlangeni\Machinjiri\Core\Routing;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use Mlangeni\Machinjiri\Core\Http\HttpRequest;
use Mlangeni\Machinjiri\Core\Http\HttpResponse;
use Mlangeni\Machinjiri\Core\Kernel\Base\Middleware;
use Mlangeni\Machinjiri\Core\Routing\Contracts\MiddlewareDispatcherInterface;
use Throwable;

class MiddlewareDispatcher implements MiddlewareDispatcherInterface
{
    private const MIDDLEWARE_NAMESPACE = "App\\Http\\Middleware\\";

    public function __construct(
        protected HttpRequest $request,
        protected HttpResponse $response
    ) {}

    public function dispatch(array $middlewares, callable $core, array $params): mixed
    {
        $handler = $core;
        $terminable = [];

        for ($i = count($middlewares) - 1; $i >= 0; $i--) {
            $current = $middlewares[$i];
            if (is_string($current)) {
                $current = $this->resolveMiddleware($current);
            } elseif ($current instanceof Middleware) {
                $instance = $current;
                $current = [$instance, 'handle'];
            }
            if (is_array($current) && isset($current[0]) && $current[0] instanceof Middleware) {
                $terminable[] = $current[0];
            } elseif ($current instanceof Middleware) {
                $terminable[] = $current;
            }
            $handler = function ($params) use ($current, $handler) {
                return $current($this->request, $this->response, $handler, $params);
            };
        }

        try {
            $result = $handler($params);
        } catch (Throwable $exception) {
            $this->terminateAll($terminable);
            throw $exception;
        }

        $this->terminateAll($terminable);
        return $result;
    }

    private function terminateAll(array $terminable): void
    {
        foreach ($terminable as $middleware) {
            try {
                $middleware->terminate($this->request, $this->response);
            } catch (Throwable $exception) {
                error_log(
                    sprintf(
                        'Middleware termination failed for %s: %s',
                        get_class($middleware),
                        $exception->getMessage()
                    )
                );
            }
        }
    }

    protected function resolveMiddleware(string $name): callable
    {
        $class = self::MIDDLEWARE_NAMESPACE . $name;
        if (!class_exists($class)) {
            throw new MachinjiriException("Middleware class '{$class}' not found");
        }
        $instance = new $class();
        if (!method_exists($instance, 'handle')) {
            throw new MachinjiriException("Middleware '{$class}' must implement handle() method");
        }
        return [$instance, 'handle'];
    }
}