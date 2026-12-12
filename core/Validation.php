<?php

namespace Pluto;

use InvalidArgumentException;

/**
 * Validate input without modifying it. Rules are pipe-delimited strings or arrays.
 * Supported rules: required, nullable, string, integer, numeric, boolean, array,
 * email, url, min, max, in, confirmed and regex. Min/max measure strings and
 * arrays by length and numeric values by magnitude when numeric/integer is set.
 */
class Validation
{
    private array $errors = [];
    private bool $validated = false;

    public function __construct(private array $data, private array $rules, private ?Lang $lang = null) {}

    public function passes(): bool
    {
        $this->errors = [];
        foreach ($this->rules as $field => $rules) {
            $rules = is_array($rules) ? $rules : explode('|', $rules);
            $parsed = [];
            foreach ($rules as $rule) {
                if (!is_string($rule) || $rule === '') {
                    throw new InvalidArgumentException('Validation rules must be non-empty strings.');
                }
                [$name, $argument] = array_pad(explode(':', $rule, 2), 2, null);
                if (!in_array($name, ['required', 'nullable', 'string', 'integer', 'numeric', 'boolean', 'array', 'email', 'url', 'min', 'max', 'in', 'confirmed', 'regex'], true)) {
                    throw new InvalidArgumentException("Unknown validation rule: $name");
                }
                if (in_array($name, ['min', 'max'], true) && ($argument === null || !is_numeric($argument) || !is_finite((float) $argument) || (float) $argument < 0)) {
                    throw new InvalidArgumentException("Invalid argument for validation rule: $name");
                }
                if (in_array($name, ['in', 'regex'], true) && ($argument === null || $argument === '')) {
                    throw new InvalidArgumentException("Missing argument for validation rule: $name");
                }
                if ($name === 'regex' && @preg_match($argument, '') === false) {
                    throw new InvalidArgumentException('Invalid validation regex.');
                }
                $parsed[] = [$name, $argument];
            }
            $names = array_column($parsed, 0);
            [$exists, $value] = $this->value((string) $field);
            $empty = !$exists || $value === null || $value === '' || $value === [];
            if (in_array('required', $names, true) && $empty) {
                $this->addError($field, 'required');
                continue;
            }
            if (!$exists || ($value === null && in_array('nullable', $names, true))) {
                continue;
            }
            foreach ($parsed as [$name, $argument]) {
                if ($name === 'required' || $name === 'nullable') {
                    continue;
                }
                $numericSize = in_array('numeric', $names, true) || in_array('integer', $names, true);
                $size = $numericSize
                    ? (is_numeric($value) && is_finite((float) $value) ? (float) $value : null)
                    : (is_string($value) ? (function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : (preg_match_all('/./us', $value, $matches) === false ? null : count($matches[0]))) : (is_array($value) ? count($value) : null));
                $valid = match ($name) {
                    'string' => is_string($value),
                    'integer' => (is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1)),
                    'numeric' => (is_int($value) || is_float($value) || is_string($value)) && is_numeric($value) && is_finite((float) $value),
                    'boolean' => in_array($value, [true, false, 0, 1, '0', '1'], true),
                    'array' => is_array($value),
                    'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                    'url' => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false,
                    'min' => $size !== null && $size >= (float) $argument,
                    'max' => $size !== null && $size <= (float) $argument,
                    'in' => (is_string($value) || is_int($value)) && in_array((string) $value, explode(',', $argument), true),
                    'confirmed' => $this->value((string) $field . '_confirmation') === [true, $value],
                    'regex' => is_string($value) && preg_match($argument, $value) === 1,
                };
                if (!$valid) {
                    $this->addError($field, $name, $argument);
                }
            }
        }
        $this->validated = true;
        return $this->errors === [];
    }

    public function fails(): bool
    {
        return !$this->passes();
    }

    public function errors(): array
    {
        if (!$this->validated) {
            $this->passes();
        }
        return $this->errors;
    }

    private function value(string $field): array
    {
        $value = $this->data;
        foreach (explode('.', $field) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return [false, null];
            }
            $value = $value[$part];
        }
        return [true, $value];
    }

    private function addError(string $field, string $rule, ?string $argument = null): void
    {
        $key = 'validation.' . $rule;
        $lang = $this->lang ?? Lang::getInstance();
        $message = $lang?->get($key, ['field' => $field, 'min' => $argument ?? '', 'max' => $argument ?? '', 'values' => $argument ?? '']) ?? $key;
        if ($message === $key) {
            $messages = require __DIR__ . '/languages/en.php';
            $message = strtr($messages[$key] ?? $key, [':field' => $field, ':min' => $argument ?? '', ':max' => $argument ?? '', ':values' => $argument ?? '']);
        }
        $this->errors[$field][] = $message;
    }
}
