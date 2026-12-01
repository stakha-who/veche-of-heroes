<?php
declare(strict_types=1);

const LOGIN_ATTEMPT_LIMIT = 10;
const LOGIN_WINDOW_SECONDS = 60;

function userMaySignIn(PDO $database, int $userId): bool
{
    if (getenv('APP_DEMO') === '1') {
        return true;
    }
    $query = $database->prepare("SELECT 1 FROM users WHERE id = ? AND username NOT IN ('demo', 'guest')");
    $query->execute([$userId]);
    return $query->fetchColumn() !== false;
}

function reserveLoginAttempt(PDO $database, string $address, DateTimeImmutable $now): int
{
    $ip = inet_pton($address) ?: inet_pton('0.0.0.0');
    $now = $now->setTimezone(new DateTimeZone('UTC'));
    $time = $now->format('Y-m-d H:i:s');
    $cutoff = $now->modify('-' . LOGIN_WINDOW_SECONDS . ' seconds')->format('Y-m-d H:i:s');

    $database->beginTransaction();
    try {
        // Запись IP блокируется до чтения счётчика, в том числе при параллельном входе.
        $record = $database->prepare(
            'INSERT INTO login_attempts (client_ip, window_started_at, attempts) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE
                attempts = IF(window_started_at <= ?, 1, LEAST(attempts + 1, ?)),
                window_started_at = IF(window_started_at <= ?, ?, window_started_at)'
        );
        $record->execute([$ip, $time, $cutoff, LOGIN_ATTEMPT_LIMIT + 1, $cutoff, $time]);
        $query = $database->prepare('SELECT attempts, window_started_at FROM login_attempts WHERE client_ip = ?');
        $query->execute([$ip]);
        $attempt = $query->fetch();
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    if ((int) $attempt['attempts'] <= LOGIN_ATTEMPT_LIMIT) {
        return 0;
    }
    $start = new DateTimeImmutable($attempt['window_started_at'], new DateTimeZone('UTC'));
    return max(1, $start->getTimestamp() + LOGIN_WINDOW_SECONDS - $now->getTimestamp());
}
