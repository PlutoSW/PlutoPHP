<?php

namespace Pluto;

use Closure;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

class Container
{
    private array $bindings = [];
    private array $instances = [];
    private array $resolving = [];

    public function bind(string $id, Closure|string $concrete, bool $singleton = false): void
    {
        $this->bindings[$id] = [$concrete, $singleton];
        unset($this->instances[$id]);
    }

    public function instance(string $id, object $instance): void
    {
        $this->instances[$id] = $instance;
    }

    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        if (isset($this->resolving[$id])) {
            throw new RuntimeException("Circular dependency: {$id}");
        }
        $this->resolving[$id] = true;
        try {
            [$concrete, $singleton] = $this->bindings[$id] ?? [$id, false];
            if ($concrete instanceof Closure) {
                $object = $concrete($this);
            } else {
                if (!class_exists($concrete)) {
                    throw new RuntimeException("Service not found: {$concrete}");
                }
                $class = new ReflectionClass($concrete);
                if (!$class->isInstantiable()) {
                    throw new RuntimeException("Service is not instantiable: {$concrete}");
                }
                $arguments = [];
                foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();
                    if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                        $arguments[] = $this->get($type->getName());
                    } elseif ($parameter->isDefaultValueAvailable()) {
                        $arguments[] = $parameter->getDefaultValue();
                    } else {
                        throw new RuntimeException("Cannot resolve {$concrete}::\${$parameter->getName()}");
                    }
                }
                $object = $class->newInstanceArgs($arguments);
            }
            if (!is_object($object)) {
                throw new RuntimeException("Service factory must return an object: {$id}");
            }
            if ($singleton) {
                $this->instances[$id] = $object;
            }
            return $object;
        } finally {
            unset($this->resolving[$id]);
        }
    }
}
