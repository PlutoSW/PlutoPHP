<?php
namespace Pluto\Queue;

interface Store
{
    /** Atomically apply a callback to the queue state and return its result. */
    public function update(callable $callback): mixed;
}
