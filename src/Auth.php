<?php
declare(strict_types=1);

namespace DataResQ;

use PDO;

final class Auth
{
    public function __construct(private PDO $pdo) {}

    public function login(string $email, string $password): bool
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || strlen($password) > 256) {
            return false;
        }
        $statement = $this->pdo->prepare('SELECT id, name, email, password_hash, failed_attempts, locked_until FROM dbo.users WHERE email = ?');
        $statement->execute([$email]);
        $user = $statement->fetch();
        $statement->closeCursor();
        // A fixed cost hash also runs for unknown users to reduce timing differences.
        $hash = $user['password_hash'] ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid = password_verify($password, $hash);
        if (!$user) {
            return false;
        }
        // Use SQL Server's UTC clock for the lockout decision.
        $check = $this->pdo->prepare('SELECT id FROM dbo.users WHERE id = ? AND (locked_until IS NULL OR locked_until <= SYSUTCDATETIME())');
        $check->execute([$user['id']]);
        $unlocked = $check->fetchColumn() !== false;
        $check->closeCursor();
        if (!$unlocked) {
            return false;
        }
        if (!$valid) {
            $update = $this->pdo->prepare('UPDATE dbo.users SET failed_attempts = CASE WHEN locked_until IS NOT NULL AND locked_until <= SYSUTCDATETIME() THEN 1 ELSE failed_attempts + 1 END,
                locked_until = CASE WHEN (CASE WHEN locked_until IS NOT NULL AND locked_until <= SYSUTCDATETIME() THEN 1 ELSE failed_attempts + 1 END) >= 5
                    THEN DATEADD(MINUTE, 15, SYSUTCDATETIME()) ELSE NULL END WHERE id = ?');
            $update->execute([$user['id']]);
            $update->closeCursor();
            return false;
        }
        $update = $this->pdo->prepare('UPDATE dbo.users SET failed_attempts = 0, locked_until = NULL, last_login_at = SYSUTCDATETIME() WHERE id = ?');
        $update->execute([$user['id']]);
        $update->closeCursor();
        session_regenerate_id(true);
        $_SESSION = ['user' => ['id' => $user['id'], 'name' => $user['name'], 'email' => $user['email']], 'last_seen' => time()];
        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => '/',
                'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }
}
