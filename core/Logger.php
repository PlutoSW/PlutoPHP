<?php

namespace Pluto;

use RuntimeException;

class Logger
{
    public function __construct(private string $path) {}

    public function log(string $level, string $message, array $context = []): void
    {
        if (!in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
            throw new \InvalidArgumentException("Invalid log level: {$level}");
        }
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create log directory: {$directory}");
        }
        $entry = json_encode([
            'time' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($this->path, $entry . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Cannot write log: {$this->path}");
        }
    }
}
