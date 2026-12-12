<?php
declare(strict_types=1);

final class DatabaseSessions implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private ?string $lock = null;

    public function __construct(private PDO $db) {}

    public function open(string $path, string $name): bool { return true; }

    public function close(): bool
    {
        if ($this->lock !== null) {
            sql($this->db, 'SELECT RELEASE_LOCK(?)', [$this->lock]);
            $this->lock = null;
        }
        return true;
    }

    public function validateId(string $id): bool
    {
        return (bool)sql($this->db, 'SELECT 1 FROM user_sessions WHERE id = ? AND expires_at > NOW()', [hash('sha256', $id)])->fetchColumn();
    }

    public function read(string $id): string|false
    {
        $key = hash('sha256', $id);
        if ((int)sql($this->db, 'SELECT GET_LOCK(?, 5)', [$key])->fetchColumn() !== 1) {
            return false;
        }
        $this->lock = $key;
        return (string)sql($this->db, 'SELECT session_data FROM user_sessions WHERE id = ? AND expires_at > NOW()', [$key])->fetchColumn();
    }

    public function write(string $id, string $data): bool
    {
        sql($this->db, 'INSERT INTO user_sessions
            (id, user_id, session_token, ip_address, user_agent, session_data, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 2 HOUR))
            ON DUPLICATE KEY UPDATE user_id = ?, session_data = ?, expires_at = DATE_ADD(NOW(), INTERVAL 2 HOUR)', [
                hash('sha256', $id), $_SESSION['user_id'] ?? null, hash('sha256', 'token:' . $id),
                substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
                substr(preg_replace('/[^\x20-\x7E]/', '', $_SERVER['HTTP_USER_AGENT'] ?? '') ?? '', 0, 255),
                $data, $_SESSION['user_id'] ?? null, $data,
            ]);
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        sql($this->db, 'UPDATE user_sessions SET expires_at = DATE_ADD(NOW(), INTERVAL 2 HOUR) WHERE id = ?', [hash('sha256', $id)]);
        return true;
    }

    public function destroy(string $id): bool
    {
        sql($this->db, 'DELETE FROM user_sessions WHERE id = ?', [hash('sha256', $id)]);
        return true;
    }

    public function gc(int $maxLifetime): int|false
    {
        return sql($this->db, 'DELETE FROM user_sessions WHERE expires_at <= NOW()')->rowCount();
    }
}

function startSession(PDO $db): void
{
    session_name('FATEH_AUTO_SID');
    session_set_save_handler(new DatabaseSessions($db), true);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => secureRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'gc_probability' => 1, 'gc_divisor' => 100])) {
        throw new ApiError(503, 'Could not start a session. Please retry.');
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function sessionUser(PDO $db): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    $user = sql($db, 'SELECT id, name, email, phone, role, created_at, last_login FROM users WHERE id = ? AND active = 1', [$_SESSION['user_id']])->fetch();
    if (!$user) {
        unset($_SESSION['user_id'], $_SESSION['cart'], $_SESSION['history'], $_SESSION['viewed']);
        session_regenerate_id(true);
        return null;
    }
    return $user;
}

function requireUser(?array $user): int
{
    if (!$user) {
        throw new ApiError(401, 'Sign in to continue.');
    }
    return (int)$user['id'];
}

function requireAdmin(?array $user): int
{
    $id = requireUser($user);
    if ($user['role'] !== 'admin') {
        throw new ApiError(403, 'Administrator access is required.');
    }
    return $id;
}

function remember(string $key, string|int $value, int $limit): void
{
    $history = array_filter($_SESSION[$key] ?? [], fn($entry) => $entry !== $value);
    array_unshift($history, $value);
    $_SESSION[$key] = array_slice($history, 0, $limit);
}
