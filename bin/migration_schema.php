<?php
declare(strict_types=1);

function migrationSchema(string $name): ?array
{
    $id = ['bigint unsigned', false, null, 'auto_increment'];
    $reference = ['bigint unsigned'];
    $flag = ['tinyint(1)', false, '1'];
    return match ($name) {
        '001_users.sql' => [
            'table' => 'users', 'create' => true,
            'columns' => ['id' => $id, 'username' => ['varchar(64)'], 'password_hash' => ['varchar(255)']],
            'indexes' => ['PRIMARY' => [false, 'id'], 'username' => [false, 'username']],
        ],
        '002_regions.sql' => [
            'table' => 'regions', 'create' => true,
            'columns' => ['id' => $id, 'code' => ['varchar(8)'], 'name' => ['varchar(80)'], 'is_available' => $flag],
            'indexes' => ['PRIMARY' => [false, 'id'], 'code' => [false, 'code']],
        ],
        '003_accounts.sql' => [
            'table' => 'accounts', 'create' => true,
            'columns' => ['id' => $id, 'owner_id' => $reference, 'current_region_id' => $reference,
                'player_name' => ['varchar(60)'], 'level' => ['int unsigned', false, '1'],
                'gold' => ['int unsigned', false, '0']],
            'indexes' => ['PRIMARY' => [false, 'id'], 'player_name' => [false, 'player_name']],
            'foreign' => ['owner_id' => 'users.id', 'current_region_id' => 'regions.id'],
        ],
        '004_account_items.sql' => [
            'table' => 'account_items', 'create' => true,
            'columns' => ['account_id' => $reference, 'item_name' => ['varchar(100)'],
                'quantity' => ['int unsigned', false, '1']],
            'indexes' => ['PRIMARY' => [false, 'account_id', 'item_name']],
            'foreign' => ['account_id' => 'accounts.id'],
        ],
        '005_transfer_routes.sql' => [
            'table' => 'transfer_routes', 'create' => true,
            'columns' => ['source_region_id' => $reference, 'target_region_id' => $reference],
            'indexes' => ['PRIMARY' => [false, 'source_region_id', 'target_region_id']],
            'foreign' => ['source_region_id' => 'regions.id', 'target_region_id' => 'regions.id'],
        ],
        '006_account_transfer_state.sql' => [
            'table' => 'accounts',
            'columns' => ['last_transfer_at' => ['datetime', true], 'transfer_version' => ['int unsigned', false, '0']],
        ],
        '007_transfers.sql' => [
            'table' => 'transfers', 'create' => true,
            'columns' => ['id' => $id, 'account_id' => $reference, 'source_region_id' => $reference,
                'target_region_id' => $reference, 'source_version' => ['int unsigned'],
                'operation_key' => ['char(32)', false, null, '', 'ascii_bin'], 'cost' => ['int unsigned'],
                'gold_after' => ['int unsigned'], 'transferred_at' => ['datetime']],
            'indexes' => ['PRIMARY' => [false, 'id'], 'account_id' => [false, 'account_id', 'operation_key']],
            'foreign' => ['account_id' => 'accounts.id', 'source_region_id' => 'regions.id', 'target_region_id' => 'regions.id'],
        ],
        '008_seasons.sql' => [
            'table' => 'seasons', 'create' => true,
            'columns' => ['id' => $id, 'name' => ['varchar(80)'], 'starts_at' => ['datetime'], 'ends_at' => ['datetime']],
            'indexes' => ['PRIMARY' => [false, 'id'], 'starts_at' => [false, 'starts_at']],
            'check' => 'ends_at>starts_at',
        ],
        '009_account_mmr.sql' => ['table' => 'accounts', 'columns' => ['mmr' => ['int', false, '1500']]],
        '010_transfer_mmr.sql' => [
            'table' => 'transfers', 'columns' => ['mmr_before' => ['int', true], 'mmr_after' => ['int', true]],
        ],
        '011_rankings.sql' => [
            'table' => 'rankings', 'create' => true,
            'columns' => ['id' => $id, 'account_id' => $reference, 'season_id' => $reference, 'region_id' => $reference,
                'provisional_rank' => ['varchar(50)', true], 'confirmed_rank' => ['varchar(50)', true],
                'rank_points' => ['int unsigned', false, '0'], 'placement_games' => ['tinyint unsigned', false, '0'],
                'closed_at' => ['datetime', true]],
            'indexes' => ['PRIMARY' => [false, 'id'],
                'rankings_account_state' => [true, 'account_id', 'season_id', 'region_id', 'closed_at']],
            'foreign' => ['account_id' => 'accounts.id', 'season_id' => 'seasons.id', 'region_id' => 'regions.id'],
            'check' => 'placement_games<=5',
        ],
        '012_transfer_ranking.sql' => [
            'table' => 'transfers', 'columns' => ['season_id' => ['bigint unsigned', true],
                'source_rank' => ['varchar(50)', true], 'target_ranking_id' => ['bigint unsigned', true]],
            'foreign' => ['season_id' => 'seasons.id', 'target_ranking_id' => 'rankings.id'],
        ],
        '013_match_servers.sql' => [
            'table' => 'match_servers', 'create' => true,
            'columns' => ['id' => $id, 'region_id' => $reference, 'name' => ['varchar(100)'], 'is_available' => $flag],
            'indexes' => ['PRIMARY' => [false, 'id'], 'name' => [false, 'name']],
            'foreign' => ['region_id' => 'regions.id'],
        ],
        '014_matches.sql' => [
            'table' => 'matches', 'create' => true,
            'columns' => ['id' => $id, 'account_id' => $reference, 'ranking_id' => $reference,
                'match_server_id' => $reference, 'started_at' => ['datetime'], 'completed_at' => ['datetime', true],
                'outcome' => ["enum('win','loss')", true], 'mmr_after' => ['int', true]],
            'indexes' => ['PRIMARY' => [false, 'id'], 'matches_active' => [true, 'account_id', 'ranking_id', 'completed_at']],
            'foreign' => ['account_id' => 'accounts.id', 'ranking_id' => 'rankings.id', 'match_server_id' => 'match_servers.id'],
        ],
        '016_account_removal.sql' => ['table' => 'accounts', 'columns' => ['deleted_at' => ['datetime', true]]],
        '019_demo_clock.sql' => ['table' => 'users', 'columns' => ['demo_days_elapsed' => ['smallint unsigned', false, '0']]],
        '020_account_avatar.sql' => ['table' => 'accounts', 'columns' => ['avatar_id' => ['tinyint unsigned', true]]],
        '021_login_attempts.sql' => [
            'table' => 'login_attempts', 'create' => true,
            'columns' => ['client_ip' => ['varbinary(16)'], 'window_started_at' => ['datetime'], 'attempts' => ['tinyint unsigned']],
            'indexes' => ['PRIMARY' => [false, 'client_ip']],
        ],
        default => null,
    };
}

// Для отдельных атомарных DDL проверяем результат, если запись в журнале потерялась.
function migrationSchemaExists(PDO $database, string $name): bool
{
    $schema = migrationSchema($name);
    if ($schema === null) {
        return false;
    }
    $table = $schema['table'];
    $create = $schema['create'] ?? false;
    $migration = 'Миграция ' . substr($name, 0, 3);
    $query = $database->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $query->execute([$table]);
    $engine = $query->fetchColumn();
    if ($engine === false && $create) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException("$migration: ожидалась таблица InnoDB $table.");
    }
    $query = $database->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
         FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $query->execute([$table]);
    $columns = [];
    foreach ($query->fetchAll(PDO::FETCH_NUM) as [$column, $type, $nullable, $default, $extra, $collation]) {
        $columns[$column] = [$type, $nullable === 'YES', $default, $extra, $collation];
    }
    if (!$create && !array_intersect_key($columns, $schema['columns'])) {
        return false;
    }
    foreach ($schema['columns'] as $column => $definition) {
        $expected = [$definition[0], $definition[1] ?? false, $definition[2] ?? null, $definition[3] ?? ''];
        if (isset($definition[4])) {
            $expected[] = $definition[4];
        }
        if (!isset($columns[$column]) || array_slice($columns[$column], 0, count($expected)) !== $expected) {
            throw new RuntimeException("$migration: неправильное определение $table.$column.");
        }
    }

    if (isset($schema['indexes'])) {
        $query = $database->prepare(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND SUB_PART IS NULL
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $query->execute([$table]);
        $indexes = [];
        foreach ($query->fetchAll(PDO::FETCH_NUM) as [$index, $nonUnique, $column]) {
            $indexes[$index] ??= [(bool) $nonUnique];
            $indexes[$index][] = $column;
        }
        foreach ($schema['indexes'] as $index => $definition) {
            if (($indexes[$index] ?? null) !== $definition) {
                throw new RuntimeException("$migration: неправильное определение индекса $table.$index.");
            }
        }
    }
    if (isset($schema['foreign'])) {
        $query = $database->prepare(
            "SELECT k.COLUMN_NAME, CONCAT(k.REFERENCED_TABLE_NAME, '.', k.REFERENCED_COLUMN_NAME)
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_SCHEMA = DATABASE()
                AND r.UPDATE_RULE IN ('NO ACTION', 'RESTRICT') AND r.DELETE_RULE IN ('NO ACTION', 'RESTRICT')"
        );
        $query->execute([$table]);
        $foreign = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($schema['foreign'] as $column => $reference) {
            if (($foreign[$column] ?? null) !== $reference) {
                throw new RuntimeException("$migration: неправильный внешний ключ $table.$column.");
            }
        }
    }
    if (isset($schema['check'])) {
        $query = $database->prepare(
            "SELECT c.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS c
             JOIN information_schema.TABLE_CONSTRAINTS t
                ON t.CONSTRAINT_SCHEMA = c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME = c.CONSTRAINT_NAME
             WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ? AND t.ENFORCED = 'YES'"
        );
        $query->execute([$table]);
        $checks = array_map(static fn (string $clause): string => preg_replace('/[\s`()]/', '', $clause),
            $query->fetchAll(PDO::FETCH_COLUMN));
        if (!in_array($schema['check'], $checks, true)) {
            throw new RuntimeException("$migration: отсутствует ожидаемое ограничение таблицы $table.");
        }
    }
    return true;
}
