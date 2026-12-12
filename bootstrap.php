<?php
declare(strict_types=1);

function database(): PDO
{
    $c = require __DIR__ . '/../config/database.php';
    $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
    return new PDO($dsn, $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function sql(PDO $db, string $query, array $parameters = []): PDOStatement
{
    $statement = $db->prepare($query);
    $statement->execute($parameters);
    return $statement;
}

function installDatabase(PDO $db, bool $seed): void
{
    $files = $seed ? ['schema.sql', 'seed.sql'] : ['schema.sql'];
    foreach ($files as $file) {
        $source = file_get_contents(__DIR__ . '/../database/' . $file);
        foreach (preg_split('/;\s*(?:\R|\z)/', $source, -1, PREG_SPLIT_NO_EMPTY) as $statement) {
            if (trim($statement) !== '') {
                $db->exec($statement);
            }
        }
    }
    $phoneLength = sql($db, "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'phone'")->fetchColumn();
    if ((int)$phoneLength < 16) {
        $db->exec('ALTER TABLE users MODIFY phone VARCHAR(16) NOT NULL');
    }
}

function atomic(PDO $db, callable $operation): mixed
{
    $db->beginTransaction();
    try {
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function input(): array
{
    $body = file_get_contents('php://input', false, null, 0, 65537);
    if ($body === false || !str_starts_with(ltrim($body), '{')) {
        throw new ApiError(400, 'Expected a JSON object.');
    }
    if (strlen($body) > 65536) {
        throw new ApiError(413, 'The request is too large.');
    }
    try {
        return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiError(400, 'Invalid request data.');
    }
}

function field(array $input, string $name, string $label, int $min, int $max): string
{
    $raw = $input[$name] ?? '';
    if (!is_string($raw)) {
        throw new ApiError(422, "$label must be text.");
    }
    $value = trim($raw);
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length < $min || $length > $max) {
        throw new ApiError(422, "$label must contain {$min}–{$max} characters.");
    }
    return $value;
}

function emailAddress(array $input): string
{
    $email = strtolower(field($input, 'email', 'Email', 3, 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError(422, 'Enter a valid email address.');
    }
    return $email;
}

function integer(mixed $value, int $min = 1, int $max = 2147483647): int
{
    $result = is_int($value) || is_string($value)
        ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]])
        : false;
    if ($result === false) {
        throw new ApiError(422, "Enter an integer between $min and $max.");
    }
    return $result;
}

function submittedPassword(array $data, string $key): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) || str_contains($value, "\0") || strlen($value) > 72) {
        throw new ApiError(422, 'The password must be at most 72 bytes.');
    }
    return $value;
}

function newPassword(array $data): string
{
    $password = submittedPassword($data, 'password');
    if (preg_match_all('/./us', $password) < 8) {
        throw new ApiError(422, 'Use at least eight characters for your password.');
    }
    if ($password !== submittedPassword($data, 'password_confirm')) {
        throw new ApiError(422, 'Passwords do not match.');
    }
    return $password;
}

function rowOr404(PDOStatement $statement): array
{
    $row = $statement->fetch();
    if (!$row) {
        throw new ApiError(404, 'The requested record could not be found.');
    }
    return $row;
}

function duplicate(PDOException $exception, string $message): never
{
    if (($exception->errorInfo[1] ?? null) === 1062) {
        throw new ApiError(409, $message);
    }
    throw $exception;
}

function logAction(PDO $db, int $userId, string $action, string $page): void
{
    sql($db, 'INSERT INTO user_actions (user_id, action, page) VALUES (?, ?, ?)', [$userId, $action, $page]);
}
