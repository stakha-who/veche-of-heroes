<?php
declare(strict_types=1);

check('Вход ограничен по IP, счётчик открывается после окончания интервала', function () use ($database, $now): void {
    $address = '192.0.2.10';
    for ($attempt = 0; $attempt < LOGIN_ATTEMPT_LIMIT; $attempt++) {
        sameValue(0, reserveLoginAttempt($database, $address, $now));
    }
    sameValue(LOGIN_WINDOW_SECONDS, reserveLoginAttempt($database, $address, $now));
    sameValue(1, reserveLoginAttempt($database, $address, $now->modify('+59 seconds')));
    sameValue(0, reserveLoginAttempt($database, '2001:db8::10', $now->modify('+59 seconds')));
    sameValue(0, reserveLoginAttempt($database, $address, $now->modify('+60 seconds')));
});

check('При отключении деморежима входы и старые сессии демопользователей закрыты', function () use ($database, $ownerId): void {
    $users = $database->query("SELECT id FROM users WHERE username IN ('demo', 'guest')")->fetchAll(PDO::FETCH_COLUMN);
    sameValue(2, count($users));
    $demo = getenv('APP_DEMO');
    $session = $_SESSION ?? [];
    try {
        foreach ($users as $userId) {
            $userId = (int) $userId;
            $_SESSION = ['user_id' => $userId];
            putenv('APP_DEMO=1');
            sameValue($userId, currentUserId());
            putenv('APP_DEMO=0');
            sameValue(false, userMaySignIn($database, $userId));
            sameValue(null, currentUserId());
            sameValue([], $_SESSION);
        }
        $_SESSION = ['user_id' => $ownerId];
        sameValue($ownerId, currentUserId());
    } finally {
        $_SESSION = $session;
        putenv($demo === false ? 'APP_DEMO' : 'APP_DEMO=' . $demo);
    }
});
