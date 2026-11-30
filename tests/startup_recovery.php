<?php
declare(strict_types=1);

require __DIR__ . '/../app/database.php';
require __DIR__ . '/../app/models/rankings.php';
require __DIR__ . '/../app/models/seasons.php';
require __DIR__ . '/../app/models/transfers.php';
require __DIR__ . '/../app/models/transfer_service.php';
require __DIR__ . '/../app/models/demo_fixtures.php';

if (getenv('APP_TEST') !== '1' || getenv('APP_DEMO') !== '1') {
    fwrite(STDERR, "Запусти проверку на новой тестовой базе с APP_TEST=1 и APP_DEMO=1.\n");
    exit(2);
}

$database = connectDatabase();
if ($database->query('SHOW TABLES')->fetch() !== false) {
    fwrite(STDERR, "Для проверки восстановления нужна пустая тестовая база.\n");
    exit(2);
}

function runStartupScript(string $file): array
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/' . $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if ($process === false) {
        throw new RuntimeException('Не удалось запустить ' . $file);
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
}

function assertStartupState(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status === 0, $output);

$entries = $database->query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$database->exec("INSERT INTO regions (code, name) VALUES ('TEST', 'Проверка сохранности данных')");
$database->exec('DELETE FROM schema_migrations');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status === 0, $output);
assertStartupState($database->query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN) === $entries,
    'Повторный запуск не восстановил все записи журнала.');
assertStartupState($database->query("SELECT name FROM regions WHERE code = 'TEST'")->fetchColumn() === 'Проверка сохранности данных',
    'Повторный запуск изменил данные существующей таблицы.');
$database->exec("DELETE FROM regions WHERE code = 'TEST'");
echo "OK   Повторный запуск восстанавливает журнал всех миграций и сохраняет данные\n";

$database->exec("DELETE FROM schema_migrations WHERE name IN ('002_regions.sql', '010_transfer_mmr.sql')");
$database->exec('ALTER TABLE regions DROP INDEX code');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status !== 0 && str_contains($output, 'индекса regions.code'),
    'Без ожидаемого уникального индекса миграция 002 должна завершиться ошибкой.');
$database->exec('ALTER TABLE regions ADD UNIQUE (code)');
$database->exec('ALTER TABLE transfers DROP COLUMN mmr_after');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status !== 0 && str_contains($output, 'transfers.mmr_after'),
    'Частично совпадающая схема не должна приниматься для миграции 010.');
assertStartupState($database->query("SELECT name FROM schema_migrations WHERE name = '010_transfer_mmr.sql'")->fetchColumn() === false,
    'Частичная миграция попала в журнал.');
$database->exec('ALTER TABLE transfers ADD COLUMN mmr_after INT NULL');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status === 0, $output);
echo "OK   Повреждённая или частичная схема не отмечается как применённая\n";

// Воспроизводим сбой после изменения схемы и до записи в журнал.
$database->exec("DELETE FROM schema_migrations WHERE name IN ('017_item_catalog.sql', '019_demo_clock.sql')");
$database->exec("DELETE FROM item_catalog WHERE name = 'Ратный клинок'");
$database->exec('ALTER TABLE users MODIFY COLUMN demo_days_elapsed SMALLINT NOT NULL DEFAULT 0');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status !== 0 && str_contains($output, 'Миграция 019:'), '019 должна отклонить столбец с другим типом.');
$applied = $database->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
assertStartupState(in_array('017_item_catalog.sql', $applied, true), '017 отсутствует в журнале после повторного выполнения.');
assertStartupState(!in_array('019_demo_clock.sql', $applied, true), '019 попала в журнал после ошибки.');
assertStartupState((int) $database->query('SELECT COUNT(*) FROM item_catalog')->fetchColumn() === 12,
    'В каталоге должны быть все 12 стартовых позиций.');
assertStartupState($database->query("SELECT name FROM item_catalog WHERE name = 'Ратный клинок'")->fetchColumn() !== false,
    '017 не восстановила отсутствующий предмет.');
echo "OK   017 заполняет уже существующий каталог\n";

$database->exec('ALTER TABLE users MODIFY COLUMN demo_days_elapsed SMALLINT UNSIGNED NOT NULL DEFAULT 0');
[$status, $output] = runStartupScript('migrate.php');
assertStartupState($status === 0, $output);
assertStartupState($database->query("SELECT name FROM schema_migrations WHERE name = '019_demo_clock.sql'")->fetchColumn() !== false,
    '019 не отметила уже созданный корректный столбец.');
echo "OK   019 проверяет определение столбца и завершает повторный запуск\n";

// Яромир записывается первым. Отказ на втором предмете проверяет откат всего профиля.
$database->exec("ALTER TABLE account_items ADD CONSTRAINT test_initial_items CHECK (item_name <> 'Ратный клинок')");
try {
    [$status, $output] = runStartupScript('seed.php');
    assertStartupState($status !== 0 && str_contains($output, 'test_initial_items'), 'Ожидался сбой при записи предмета.');
    assertStartupState((int) $database->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 0,
        'После сбоя в базе остался незавершённый профиль.');
    assertStartupState((int) $database->query('SELECT COUNT(*) FROM account_items')->fetchColumn() === 0,
        'После сбоя в базе остался первый предмет.');
} finally {
    $database->exec('ALTER TABLE account_items DROP CHECK test_initial_items');
}

[$status, $output] = runStartupScript('seed.php');
assertStartupState($status === 0, $output);
$yaromir = $database->query("SELECT id, gold FROM accounts WHERE player_name = 'Яромир'")->fetch();
assertStartupState($yaromir !== false && (int) $yaromir['gold'] === 3000, 'Повторный запуск не восстановил кошелёк Яромира.');
$items = $database->prepare('SELECT item_name FROM account_items WHERE account_id = ? AND quantity = 1 ORDER BY item_name');
$items->execute([$yaromir['id']]);
assertStartupState($items->fetchAll(PDO::FETCH_COLUMN) === ['Обережный пояс', 'Ратный клинок'], 'Яромир получил неполный инвентарь.');
$rank = $database->prepare('SELECT confirmed_rank, rank_points FROM rankings WHERE account_id = ? AND closed_at IS NULL');
$rank->execute([$yaromir['id']]);
$ranking = $rank->fetch();
assertStartupState($ranking !== false && $ranking['confirmed_rank'] === 'Изумруд II' && (int) $ranking['rank_points'] === 45,
    'После повтора не восстановлен стартовый ранг Яромира.');
echo "OK   Повторная загрузка создаёт полный и согласованный демопрофиль\n";

function assertDemoTransferHistory(PDO $database): void
{
    $accounts = $database->query('SELECT id, player_name, last_transfer_at FROM accounts')->fetchAll();
    assertStartupState(count($accounts) === 9, 'Нужно проверить все девять демопрофилей.');
    $foreignRanks = $database->query(
        'SELECT a.player_name FROM accounts a JOIN rankings r ON r.account_id = a.id
         WHERE r.region_id <> a.current_region_id
            AND NOT EXISTS (
                SELECT 1 FROM transfers t WHERE t.account_id = a.id
                    AND r.region_id IN (t.source_region_id, t.target_region_id)
            )'
    );
    assertStartupState($foreignRanks->fetchColumn() === false, 'Обнаружен ранг другого региона без переноса.');

    $routes = ['Любомир' => ['EUW', 'ASIA'], 'Весна' => ['EUNE', 'EUW']];
    foreach ($accounts as $account) {
        $history = transferHistory($database, (int) $account['id']);
        $route = $routes[$account['player_name']] ?? null;
        if ($route === null) {
            assertStartupState($history === [] && $account['last_transfer_at'] === null,
                'Появился лишний перенос у аккаунта ' . $account['player_name']);
            continue;
        }
        assertStartupState(count($history) === 1
            && [$history[0]['source_code'], $history[0]['target_code']] === $route
            && $history[0]['transferred_at'] === $account['last_transfer_at'],
            'Неверная стартовая история аккаунта ' . $account['player_name']);
    }
}

assertDemoTransferHistory($database);
echo "OK   История регионов и переносов согласована у всех девяти демопрофилей\n";

$account = $database->query("SELECT * FROM accounts WHERE player_name = 'Любомир'")->fetch();
$accountId = (int) $account['id'];
$ownerId = (int) $account['owner_id'];
$euw = (int) $database->query("SELECT id FROM regions WHERE code = 'EUW'")->fetchColumn();
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$seasonId = (int) requireSeason($database, $now)['id'];
$baseline = transferHistory($database, $accountId)[0];

// Воспроизводим старый демопрофиль с пятью матчами калибровки до обновления истории.
$database->prepare('DELETE FROM transfers WHERE account_id = ?')->execute([$accountId]);
$database->prepare('UPDATE rankings SET closed_at = DATE_ADD(closed_at, INTERVAL 91 DAY), season_id = ?, placement_games = 5
    WHERE account_id = ? AND region_id = ?')->execute([$seasonId, $accountId, $euw]);
$return = performTransfer($database, $accountId, $ownerId, (int) $account['current_region_id'],
    (int) $account['transfer_version'], $euw, bin2hex(random_bytes(16)), $seasonId, 'Алмаз IV', $now);

for ($run = 0; $run < 2; $run++) {
    [$status, $output] = runStartupScript('seed.php');
    assertStartupState($status === 0, $output);
}
$history = transferHistory($database, $accountId);
assertStartupState(count($history) === 2 && $history[0]['source_code'] === 'ASIA' && $history[0]['target_code'] === 'EUW'
    && $history[1] === $baseline, 'Повторная загрузка не восстановила историю переноса без дублей.');
$current = $database->query("SELECT gold, mmr, current_region_id, last_transfer_at FROM accounts WHERE id = $accountId")->fetch();
assertStartupState((int) $current['gold'] === (int) $return['gold_after']
    && (int) $current['mmr'] === (int) $return['mmr_after']
    && (int) $current['current_region_id'] === $euw && $current['last_transfer_at'] === $return['transferred_at'],
    'Восстановление истории изменило состояние существующего профиля.');
echo "OK   Дозаполнение старой истории сохраняет последующий перенос и состояние профиля\n";

resetDemoAccounts($database, $ownerId, $now);
assertDemoTransferHistory($database);
echo "OK   Откат возвращает согласованную стартовую историю без лишних переносов\n";

$springId = (int) $database->query("SELECT id FROM accounts WHERE player_name = 'Весна'")->fetchColumn();
$springBaseline = transferHistory($database, $springId);
$removeHistory = $database->prepare('DELETE FROM transfers WHERE account_id = ?');
$removeHistory->execute([$springId]);
[$status, $output] = runStartupScript('seed.php');
assertStartupState($status === 0, $output);
assertStartupState(transferHistory($database, $springId) === $springBaseline,
    'Дата переноса Весны должна сохраниться при обновлении старой базы.');

$removeHistory->execute([$springId]);
$database->prepare('UPDATE accounts SET last_transfer_at = NULL WHERE id = ?')->execute([$springId]);
for ($run = 0; $run < 2; $run++) {
    [$status, $output] = runStartupScript('seed.php');
    assertStartupState($status === 0, $output);
}
assertDemoTransferHistory($database);
echo "OK   Весна получает одну стартовую запись при обновлении обеих прежних версий демобазы\n";
