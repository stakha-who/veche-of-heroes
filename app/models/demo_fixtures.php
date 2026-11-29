<?php
declare(strict_types=1);

function demoAccountFixtures(string $username): array
{
    return match ($username) {
        'demo' => [
            ['Яромир', 'EUW', 27, 3000, 1800, null, ['Изумруд II', 45], ['Обережный пояс' => 1, 'Ратный клинок' => 1]],
            ['Велимир', 'EUNE', 21, 2600, 1650, null, ['Золото II', 6], ['Сосновое копьё' => 1]],
            ['Любомир', 'ASIA', 36, 4300, 1920, ['EUW', '-91 days', 'Изумруд I', 20], ['Алмаз IV', 24], ['Серебряная гривна' => 1]],
            ['Добрыня', 'KR', 31, 4200, 1730, null, ['Платина II', 40], ['Липовый щит' => 1]],
            ['Мирослава', 'RU', 24, 4200, 1680, null, null, ['Берестяной оберег' => 2]],
            ['Ратибор', 'EUW', 12, 1200, 1500, null, null, []],
            ['Весна', 'EUW', 17, 4000, 1500, ['EUNE', '-1 day', null, null], null, []],
            ['Зоряна', 'EUW', 18, 4000, 1500, null, null, []],
        ],
        'guest' => [
            ['Лада', 'EUNE', 9, 3200, 1500, null, null, []],
        ],
        default => [],
    };
}

function addDemoAccount(
    PDO $database,
    int $ownerId,
    array $fixture,
    array $regionIds,
    DateTimeImmutable $now,
    ?int $accountId = null
): int {
    [$player, $code, $level, $gold, $mmr, $previousTransfer, $rank, $items] = $fixture;
    $transferTime = $previousTransfer === null ? null : $now->modify($previousTransfer[1]);
    $lastTransfer = $transferTime?->format('Y-m-d H:i:s');
    if ($accountId === null) {
        $add = $database->prepare(
            'INSERT INTO accounts (owner_id, player_name, current_region_id, level, gold, mmr, last_transfer_at, transfer_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $add->execute([$ownerId, $player, $regionIds[$code], $level, $gold, $mmr, $lastTransfer, $transferTime === null ? 0 : 1]);
        $accountId = (int) $database->lastInsertId();
    } else {
        $restore = $database->prepare(
            'UPDATE accounts SET current_region_id = ?, level = ?, gold = ?, mmr = ?, last_transfer_at = ?,
                deleted_at = NULL, transfer_version = transfer_version + 1
             WHERE id = ? AND owner_id = ?'
        );
        $restore->execute([$regionIds[$code], $level, $gold, $mmr, $lastTransfer, $accountId, $ownerId]);
    }

    $addItem = $database->prepare('INSERT INTO account_items (account_id, item_name, quantity) VALUES (?, ?, ?)');
    foreach ($items as $name => $quantity) {
        $addItem->execute([$accountId, $name, $quantity]);
    }

    $season = activeSeason($database, $now);
    $addRank = $database->prepare(
        'INSERT INTO rankings (account_id, season_id, region_id, confirmed_rank, rank_points, placement_games, closed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if ($rank !== null && $season !== null) {
        $addRank->execute([$accountId, $season['id'], $regionIds[$code], $rank[0], $rank[1], PLACEMENT_GAMES, null]);
    }

    if ($player === 'Зоряна') {
        $before = $database->prepare('SELECT id FROM seasons WHERE ends_at <= ? ORDER BY ends_at DESC LIMIT 1');
        $before->execute([$now->format('Y-m-d H:i:s')]);
        $previousId = $before->fetchColumn();
        if ($previousId !== false) {
            $addRank->execute([$accountId, $previousId, $regionIds[$code], 'Золото I', 30, PLACEMENT_GAMES, $now->format('Y-m-d H:i:s')]);
        }
    }
    if ($transferTime !== null) {
        [$sourceCode, , $sourceRank, $sourcePoints] = $previousTransfer;
        $transferSeason = activeSeason($database, $transferTime);
        if ($sourceRank !== null && $transferSeason !== null) {
            $addRank->execute([$accountId, $transferSeason['id'], $regionIds[$sourceCode], $sourceRank,
                $sourcePoints, PLACEMENT_GAMES, $lastTransfer]);
        }
        $transferSeasonId = $transferSeason === null ? null : (int) $transferSeason['id'];
        saveDemoTransfer($database, $accountId, $fixture, $regionIds, $lastTransfer, $transferSeasonId);
    }
    return $accountId;
}

function saveDemoTransfer(
    PDO $database,
    int $accountId,
    array $fixture,
    array $regionIds,
    string $transferredAt,
    ?int $seasonId
): void {
    [, $targetCode, , $gold, $mmr, [$sourceCode, , $sourceRank]] = $fixture;
    $save = $database->prepare(
        'INSERT INTO transfers
            (account_id, source_region_id, target_region_id, source_version, operation_key, cost, gold_after,
             transferred_at, mmr_before, mmr_after, season_id, source_rank)
         VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $save->execute([$accountId, $regionIds[$sourceCode], $regionIds[$targetCode], bin2hex(random_bytes(16)),
        TRANSFER_PRICE, $gold, $transferredAt, $mmr + transferMmrLoss(), $mmr, $seasonId, $sourceRank]);
}

function restoreDemoTransferHistory(
    PDO $database,
    array $account,
    array $fixture,
    array $regionIds,
    DateTimeImmutable $now
): void {
    $accountId = (int) $account['id'];
    [$sourceCode, $offset, $sourceRank, $sourcePoints] = $fixture[5];
    if ($sourceRank === null) {
        restoreDemoTransferWithoutRank($database, $account, $fixture, $regionIds, $now);
        return;
    }
    // Ранее при загрузке демопрофиля исходный ранг закрывался датой загрузки без записи переноса.
    $find = $database->prepare(
        'SELECT r.id, r.closed_at
         FROM rankings r
         WHERE r.account_id = ? AND r.region_id = ? AND r.confirmed_rank = ?
            AND r.rank_points = ? AND r.placement_games IN (?, 5)
            AND r.provisional_rank IS NULL AND r.closed_at IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM matches m WHERE m.ranking_id = r.id)
            AND NOT EXISTS (
                SELECT 1 FROM transfers t WHERE t.account_id = r.account_id
                    AND (t.transferred_at < r.closed_at
                        OR (t.transferred_at = r.closed_at AND t.source_region_id = r.region_id))
            )
         ORDER BY r.id LIMIT 1'
    );
    $find->execute([$accountId, $regionIds[$sourceCode], $sourceRank, $sourcePoints, PLACEMENT_GAMES]);
    $archive = $find->fetch();
    if ($archive === false) {
        return;
    }

    $transferTime = (new DateTimeImmutable($archive['closed_at'], new DateTimeZone('UTC')))->modify($offset);
    $transferredAt = $transferTime->format('Y-m-d H:i:s');
    $season = activeSeason($database, $transferTime);
    $seasonId = $season === null ? null : (int) $season['id'];
    $update = $database->prepare(
        'UPDATE rankings SET closed_at = ?, season_id = COALESCE(?, season_id) WHERE id = ?'
    );
    $update->execute([$transferredAt, $seasonId, $archive['id']]);
    saveDemoTransfer($database, $accountId, $fixture, $regionIds, $transferredAt, $seasonId);
}

function restoreDemoTransferWithoutRank(
    PDO $database,
    array $account,
    array $fixture,
    array $regionIds,
    DateTimeImmutable $now
): void {
    [, $initialCode, $level, $gold, $mmr, [, $offset]] = $fixture;
    if ((int) $account['current_region_id'] !== (int) $regionIds[$initialCode] || $account['deleted_at'] !== null) {
        return;
    }
    $accountId = (int) $account['id'];
    $history = $database->prepare('SELECT 1 FROM transfers WHERE account_id = ? LIMIT 1');
    $history->execute([$accountId]);
    if ($history->fetchColumn() !== false) {
        return;
    }

    $transferredAt = $account['last_transfer_at'];
    if ($transferredAt === null) {
        // У демопрофиля без начальной даты восстанавливаем сценарий только в стартовом состоянии.
        $matches = $database->prepare('SELECT 1 FROM matches WHERE account_id = ? LIMIT 1');
        $matches->execute([$accountId]);
        if ((int) $account['level'] !== $level || (int) $account['gold'] !== $gold
            || (int) $account['mmr'] !== $mmr || $matches->fetchColumn() !== false) {
            return;
        }
        $transferredAt = $now->modify($offset)->format('Y-m-d H:i:s');
        $update = $database->prepare(
            'UPDATE accounts SET last_transfer_at = ?, transfer_version = transfer_version + 1 WHERE id = ?'
        );
        $update->execute([$transferredAt, $accountId]);
    }

    $transferTime = new DateTimeImmutable($transferredAt, new DateTimeZone('UTC'));
    $season = activeSeason($database, $transferTime);
    $seasonId = $season === null ? null : (int) $season['id'];
    saveDemoTransfer($database, $accountId, $fixture, $regionIds, $transferredAt, $seasonId);
}

function resetDemoAccounts(PDO $database, int $ownerId, DateTimeImmutable $now): void
{
    $database->beginTransaction();
    try {
        $user = $database->prepare('SELECT username FROM users WHERE id = ? FOR UPDATE');
        $user->execute([$ownerId]);
        $fixtures = demoAccountFixtures((string) $user->fetchColumn());
        if (!$fixtures) {
            throw new DomainException('У этого пользователя нет стартовых демонстрационных аккаунтов.');
        }

        $owned = $database->prepare('SELECT player_name, id FROM accounts WHERE owner_id = ? FOR UPDATE');
        $owned->execute([$ownerId]);
        $remaining = $owned->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['matches', 'transfers', 'rankings', 'account_items'] as $table) {
            $delete = $database->prepare(
                "DELETE data FROM $table AS data JOIN accounts AS a ON a.id = data.account_id WHERE a.owner_id = ?"
            );
            $delete->execute([$ownerId]);
        }

        $regions = $database->query('SELECT code, id FROM regions')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($fixtures as $fixture) {
            $name = $fixture[0];
            $id = isset($remaining[$name]) ? (int) $remaining[$name] : null;
            addDemoAccount($database, $ownerId, $fixture, $regions, $now, $id);
            unset($remaining[$name]);
        }

        $deleteAccount = $database->prepare('DELETE FROM accounts WHERE id = ? AND owner_id = ?');
        foreach ($remaining as $id) {
            $deleteAccount->execute([$id, $ownerId]);
        }
        $clearDemoTime = $database->prepare('UPDATE users SET demo_days_elapsed = 0 WHERE id = ?');
        $clearDemoTime->execute([$ownerId]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
