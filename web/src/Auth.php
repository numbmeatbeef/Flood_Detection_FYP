<?php
declare(strict_types=1);

/** Session login and role-based access control (ADMIN, AUTHORITY, PUBLIC). */
final class Auth
{
    public const ROLES = ['ADMIN' => 'Administrator', 'AUTHORITY' => 'Authority', 'PUBLIC' => 'Public'];
    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 120;

    private static ?array $user = null;
    private static bool $loaded = false;

    /** The signed-in user, re-read from the database so deactivation takes effect immediately. */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = $_SESSION['uid'] ?? null;
            if ($id) {
                self::$user = Database::one(
                    'SELECT UserID, FullName, Email, Role, Phone, Organization, EmailAlerts, TelegramChatID FROM dbo.Users WHERE UserID = ? AND IsActive = 1',
                    [(int) $id]
                );
                if (self::$user === null) {
                    unset($_SESSION['uid']);
                }
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['UserID']) ? (int) self::user()['UserID'] : null;
    }

    public static function role(): ?string
    {
        return self::user()['Role'] ?? null;
    }

    public static function is(string ...$roles): bool
    {
        return in_array(self::role(), $roles, true);
    }

    /** Returns null on success or an error message. */
    public static function attempt(string $email, string $password): ?string
    {
        $lockedUntil = $_SESSION['login_locked_until'] ?? 0;
        if ($lockedUntil > time()) {
            return 'Too many attempts. Try again in ' . ($lockedUntil - time()) . ' seconds.';
        }

        $row = Database::one('SELECT UserID, PasswordHash, IsActive, Role, ApprovedAt FROM dbo.Users WHERE Email = ?', [$email]);
        if ($row === null || !password_verify($password, (string) $row['PasswordHash'])) {
            $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
            if ($_SESSION['login_attempts'] >= self::MAX_ATTEMPTS) {
                $_SESSION['login_locked_until'] = time() + self::LOCK_SECONDS;
                $_SESSION['login_attempts'] = 0;
            }
            Logger::log('WARNING', 'auth', 'Failed sign-in', ['email' => $email], null);
            return 'Email or password is incorrect.';
        }
        if (!(int) $row['IsActive']) {
            if ($row['Role'] === 'AUTHORITY' && $row['ApprovedAt'] === null) {
                return 'Your Authority account is waiting for approval by a JPS administrator. You will be able to sign in once it is approved.';
            }
            return 'This account has been deactivated. Contact the administrator.';
        }

        if (password_needs_rehash((string) $row['PasswordHash'], PASSWORD_DEFAULT)) {
            Database::exec('UPDATE dbo.Users SET PasswordHash = ? WHERE UserID = ?',
                [password_hash($password, PASSWORD_DEFAULT), (int) $row['UserID']]);
        }
        self::login((int) $row['UserID']);
        return null;
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = $userId;
        unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
        self::$loaded = false;
        Database::exec('UPDATE dbo.Users SET LastLoginAt = SYSDATETIME() WHERE UserID = ?', [$userId]);
        Logger::log('AUDIT', 'auth', 'Signed in', null, $userId);
    }

    public static function logout(): void
    {
        if (self::id()) {
            Logger::log('AUDIT', 'auth', 'Signed out');
        }
        $_SESSION = [];
        session_regenerate_id(true);
        self::$user = null;
    }

    /** Stop the request unless the user is signed in with one of the given roles. */
    public static function require(string ...$roles): array
    {
        $user = self::user();
        if ($user === null) {
            flash('info', 'Sign in to continue.');
            redirect('login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? ''));
        }
        if ($roles && !in_array($user['Role'], $roles, true)) {
            http_response_code(403);
            render_error_page('No access', 'Your account does not have permission to open this page.');
            exit;
        }
        return $user;
    }

    public static function homePath(?string $role = null): string
    {
        return match ($role ?? self::role()) {
            'ADMIN'     => 'admin/index.php',
            'AUTHORITY' => 'authority/dashboard.php',
            'PUBLIC'    => 'user/home.php',
            default     => 'index.php',
        };
    }

    /** Returns an error message, or null if the password is acceptable. */
    public static function passwordProblem(string $password): ?string
    {
        if (strlen($password) < 8) {
            return 'Use at least 8 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Use at least one letter and one number.';
        }
        return null;
    }
}
