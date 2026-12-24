<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Session;
use App\Core\Support\Uuid;

final class AuthService
{
    private const MAX_FAILED = 5;
    private const LOCK_MINUTES = 15;

    public function __construct(
        private Database $db,
        private Session $session,
        private WorkspaceService $workspaces,
        private AuditLogger $audit,
        private NotificationService $notifications,
    ) {
    }

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    public function register(string $name, string $email, string $password, string $role = 'user'): array
    {
        $email = mb_strtolower(trim($email));
        if ($this->db->fetchValue('SELECT id FROM users WHERE email = ?', [$email])) {
            throw ValidationException::withMessage('email', 'An account with this email already exists.');
        }
        $roleId = (int) $this->db->fetchValue('SELECT id FROM roles WHERE slug = ?', [$role]);
        if ($roleId === 0) {
            throw new \RuntimeException("Role '{$role}' is not seeded.");
        }
        $user = $this->db->transaction(function () use ($name, $email, $password, $roleId) {
            $now = now();
            $id = $this->db->insert('users', [
                'uuid' => Uuid::v7(), 'role_id' => $roleId, 'name' => trim($name), 'email' => $email,
                'password_hash' => self::hashPassword($password), 'status' => 'active', 'locale' => 'en', 'timezone' => 'Africa/Nairobi',
                'preferences' => [], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ws = $this->workspaces->create($id, trim($name) . "'s workspace", true);
            $this->db->update('users', ['current_workspace_id' => $ws['id']], ['id' => $id]);
            return $this->db->fetch('SELECT * FROM users WHERE id = ?', [$id]);
        });
        $this->audit->log('user.registered', (int) $user['id'], 'user', (int) $user['id']);
        $this->notifications->notify((int) $user['id'], 'welcome', 'Welcome to ' . config('app.name', 'Viddeo'), 'Start by creating a design or video from the Create button.', '/dashboard');
        return $user;
    }

    /** Verifies credentials with lockout. Returns the user row on success. */
    public function attempt(string $email, string $password, string $ip): array
    {
        $email = mb_strtolower(trim($email));
        $user = $this->db->fetch('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL', [$email]);
        $generic = ValidationException::withMessage('email', 'These credentials do not match our records.');
        if ($user === null) {
            password_verify($password, '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHRzb21lc2FsdA$0000000000000000000000000000000000000000000');
            throw $generic;
        }
        if ($user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time()) {
            throw ValidationException::withMessage('email', 'Too many failed attempts. Try again in a few minutes.');
        }
        if (!password_verify($password, $user['password_hash'])) {
            $failed = (int) $user['failed_login_count'] + 1;
            $this->db->update('users', [
                'failed_login_count' => $failed >= self::MAX_FAILED ? 0 : $failed,
                'locked_until' => $failed >= self::MAX_FAILED ? gmdate('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null,
            ], ['id' => $user['id']]);
            $this->audit->log('auth.failed', (int) $user['id'], 'user', (int) $user['id'], [], [], null, ['ip' => $ip]);
            throw $generic;
        }
        if ($user['status'] !== 'active') {
            throw ValidationException::withMessage('email', 'This account is not active. Contact support.');
        }
        $update = ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now(), 'last_login_ip' => $ip];
        if (password_needs_rehash($user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            $update['password_hash'] = self::hashPassword($password);
        }
        $this->db->update('users', $update, ['id' => $user['id']]);
        return $user;
    }

    public function login(array $user): void
    {
        $this->session->regenerate();
        $this->session->put('user_id', (int) $user['id']);
        $this->session->put('login_at', time());
        $this->audit->log('auth.login', (int) $user['id'], 'user', (int) $user['id']);
    }

    public function logout(?array $user): void
    {
        if ($user !== null) {
            $this->audit->log('auth.logout', (int) $user['id'], 'user', (int) $user['id']);
        }
        $this->session->invalidate();
    }

    public function findActiveUser(int $id): ?array
    {
        return $this->db->fetch("SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND u.status = 'active' AND u.deleted_at IS NULL", [$id]);
    }

    public function userFromApiToken(string $plain): ?array
    {
        $row = $this->db->fetch(
            'SELECT id, user_id FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
            [hash('sha256', $plain), now()]
        );
        if ($row === null) {
            return null;
        }
        $this->db->update('api_tokens', ['last_used_at' => now()], ['id' => $row['id']]);
        return $this->findActiveUser((int) $row['user_id']);
    }

    /** @return array{token:string, prefix:string} plain token shown once */
    public function createApiToken(int $userId, string $name, ?string $expiresAt = null): array
    {
        $plain = 'vd_' . Uuid::token(32);
        $this->db->insert('api_tokens', [
            'user_id' => $userId, 'name' => mb_substr($name, 0, 100), 'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 12), 'abilities' => ['*'], 'expires_at' => $expiresAt, 'created_at' => now(),
        ]);
        $this->audit->log('api_token.created', $userId, 'user', $userId);
        return ['token' => $plain, 'prefix' => substr($plain, 0, 12)];
    }

    public function changePassword(array $user, string $current, string $new): void
    {
        if (!password_verify($current, $user['password_hash'])) {
            throw ValidationException::withMessage('current_password', 'Current password is incorrect.');
        }
        $this->db->update('users', ['password_hash' => self::hashPassword($new), 'updated_at' => now()], ['id' => $user['id']]);
        $this->db->query('UPDATE user_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [now(), $user['id']]);
        $this->session->regenerate();
        $this->session->put('user_id', (int) $user['id']);
        $this->audit->log('auth.password_changed', (int) $user['id'], 'user', (int) $user['id']);
    }
}
