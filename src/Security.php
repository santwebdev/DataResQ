<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;

final class Security
{
    public static function startSession(Config $config): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('dataresq_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/',
            'secure' => $config->get('APP_ENV', 'local') === 'production',
            'httponly' => true, 'samesite' => 'Strict']);
        // Keep the explicit no-store header sent by the web entry point.
        session_cache_limiter('');
        session_start();
        $timeout = $config->integer('SESSION_TIMEOUT_MINUTES', 30, 1, 480) * 60;
        if (isset($_SESSION['last_seen']) && time() - (int) $_SESSION['last_seen'] > $timeout) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last_seen'] = time();
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function validCsrf(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }

    public static function uuidValid(string $value): bool
    {
        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $value) === 1;
    }

    public static function passwordValid(string $password): bool
    {
        return strlen($password) >= 12 && strlen($password) <= 72 && !str_contains($password, "\0");
    }

    public static function postString(array $input, string $key): string
    {
        if (!isset($input[$key]) || !is_string($input[$key])) {
            throw new DomainException('Invalid form submission.');
        }
        return $input[$key];
    }
}
