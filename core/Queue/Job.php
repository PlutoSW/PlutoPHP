<?php
namespace Pluto\Queue;

interface Job
{
    public function handle(array $payload): void;
}
