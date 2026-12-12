<?php

namespace Pluto;

use RuntimeException;

/** Session-backed synchronizer token. Start the session before using these helpers. */
class Csrf
{
    private const KEY = '_csrf_token';

    public static function token(): string
    {
        self::requireSession();
        if (!isset($_SESSION[self::KEY]) || !is_string($_SESSION[self::KEY]) || !preg_match('/\A[0-9a-f]{64}\z/', $_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::KEY];
    }

    public static function verify(mixed $token): bool
    {
        self::requireSession();
        $stored = $_SESSION[self::KEY] ?? null;
        return is_string($stored) && preg_match('/\A[0-9a-f]{64}\z/', $stored) === 1
            && is_string($token) && hash_equals($stored, $token);
    }

    public static function regenerate(): string
    {
        self::requireSession();
        unset($_SESSION[self::KEY]);
        return self::token();
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_token" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    private static function requireSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('CSRF protection requires an active session.');
        }
    }
}
