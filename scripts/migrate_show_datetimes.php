<?php
require_once __DIR__ . '/../app/models/team/show_datetime.php';

/**
 * Build a no-write conversion plan for legacy Zurich show datetimes.
 * Any invalid/inconsistent row suppresses the whole update list.
 *
 * @return array{updates: array<int, array<string, mixed>>, errors: int[]}
 */
function buildLegacyShowDatetimeMigrationPlan(array $rows): array
{
    $updates = [];
    $errors = [];

    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $date = isset($row['show_date']) ? (string) $row['show_date'] : null;
        $time = isset($row['show_time']) ? (string) $row['show_time'] : null;
        $startUtc = isset($row['show_start_utc']) ? (string) $row['show_start_utc'] : null;
        $endUtc = isset($row['show_end_utc']) ? (string) $row['show_end_utc'] : null;

        if ($id <= 0) {
            $errors[] = $id;
            continue;
        }

        if ($date === null && $startUtc !== null && $endUtc !== null
            && validateShowSchedule(null, $startUtc, $endUtc)) {
            // Already migrated or created in the new representation.
            continue;
        }

        if ($date !== null && $time === null && $startUtc === null && $endUtc === null
            && validateShowSchedule($date, null, null)) {
            // All-day shows are already represented correctly.
            continue;
        }

        if ($date !== null && $time !== null && $startUtc === null && $endUtc === null) {
            try {
                $start = parseShowLocalDateTime($date . ' ' . $time, 'Europe/Zurich');
                $end = $start->modify('+2 hours');
                $updates[] = [
                    'id' => $id,
                    'show_date' => $date,
                    'show_time' => $time,
                    'show_start_utc' => $start->format('Y-m-d H:i:s'),
                    'show_end_utc' => $end->format('Y-m-d H:i:s'),
                ];
            } catch (InvalidArgumentException) {
                $errors[] = $id;
            }
            continue;
        }

        $errors[] = $id;
    }

    if ($errors !== []) {
        $updates = [];
    }

    return ['updates' => $updates, 'errors' => $errors];
}

/** Read-only check; safe against the pre-migration schema. */
function inspectLegacyShowDateTimes(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT id, show_date, show_time FROM team_shows ORDER BY id');
    $stmt->execute();
    return buildLegacyShowDatetimeMigrationPlan($stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Convert every legacy timed row atomically after the additive schema migration. */
function migrateLegacyShowDateTimes(PDO $pdo): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, show_date, show_time, show_start_utc, show_end_utc
             FROM team_shows
             ORDER BY id
             FOR UPDATE'
        );
        $stmt->execute();
        $plan = buildLegacyShowDatetimeMigrationPlan($stmt->fetchAll(PDO::FETCH_ASSOC));
        if ($plan['errors'] !== []) {
            throw new RuntimeException('Invalid or inconsistent show IDs: ' . implode(', ', $plan['errors']));
        }

        $update = $pdo->prepare(
            'UPDATE team_shows
             SET show_start_utc = :show_start_utc,
                 show_end_utc = :show_end_utc,
                 show_date = NULL
             WHERE id = :id
               AND show_date = :show_date
               AND show_time = :show_time
               AND show_start_utc IS NULL
               AND show_end_utc IS NULL'
        );
        foreach ($plan['updates'] as $row) {
            $update->execute([
                ':show_start_utc' => $row['show_start_utc'],
                ':show_end_utc' => $row['show_end_utc'],
                ':id' => $row['id'],
                ':show_date' => $row['show_date'],
                ':show_time' => $row['show_time'],
            ]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Show changed during backfill; no rows were committed.');
            }
        }

        $pdo->commit();
        return ['updated' => count($plan['updates'])];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $mode = $argv[1] ?? '';
    if (!in_array($mode, ['--check', '--apply'], true) || count($argv) !== 2) {
        fwrite(STDERR, "Usage: php scripts/migrate_show_datetimes.php --check|--apply\n");
        exit(2);
    }

    require_once __DIR__ . '/../app/models/core/database.php';
    try {
        $pdo = getDatabaseConnection();
        if ($mode === '--check') {
            $plan = inspectLegacyShowDateTimes($pdo);
            if ($plan['errors'] !== []) {
                fwrite(STDERR, 'Review required for show IDs: ' . implode(', ', $plan['errors']) . "\n");
                exit(1);
            }
            echo count($plan['updates']) . " timed show(s) are ready for Zurich-to-UTC migration. No data changed.\n";
            exit(0);
        }

        $result = migrateLegacyShowDateTimes($pdo);
        echo 'Migrated ' . $result['updated'] . " timed show(s) to UTC.\n";
    } catch (Throwable $error) {
        fwrite(STDERR, 'Show datetime migration failed: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
