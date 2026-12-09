<?php
require_once __DIR__ . '/../team/show_datetime.php';

/**
 * Fetch dated, non-canceled team shows and dated non-template tasks from the
 * rolling one-year cutoff through all future dates.
 *
 * @return array<int, array<string, mixed>>
 */
function fetchTeamCalendarItems(PDO $pdo, int $teamId, DateTimeImmutable $now): array
{
    if ($teamId <= 0) {
        return [];
    }

    $zurich = new DateTimeZone('Europe/Zurich');
    $utc = new DateTimeZone('UTC');
    $cutoffLocal = $now->setTimezone($zurich)->setTime(0, 0, 0)->modify('-1 year');
    $cutoffDate = $cutoffLocal->format('Y-m-d');
    $cutoffUtc = $cutoffLocal->setTimezone($utc)->format('Y-m-d H:i:s');

    $showStmt = $pdo->prepare(
        'SELECT id, name, show_date, show_start_utc, show_end_utc, venue_text, state, notes,
                UNIX_TIMESTAMP(updated_at) AS updated_epoch
         FROM team_shows
         WHERE team_id = :team_id
           AND state <> \'canceled\'
           AND (
             (show_date IS NOT NULL AND show_date >= :cutoff_date)
             OR (show_start_utc IS NOT NULL AND show_start_utc >= :cutoff_utc)
           )
         ORDER BY COALESCE(show_start_utc, CONCAT(show_date, \' 00:00:00\')), id'
    );
    $showStmt->execute([
        ':team_id' => $teamId,
        ':cutoff_date' => $cutoffDate,
        ':cutoff_utc' => $cutoffUtc,
    ]);

    $taskStmt = $pdo->prepare(
        'SELECT id, title, due_date, description, is_template,
                UNIX_TIMESTAMP(updated_at) AS updated_epoch
         FROM team_tasks
         WHERE team_id = :team_id
           AND is_template = 0
           AND due_date IS NOT NULL
           AND due_date >= :cutoff_date
         ORDER BY due_date, id'
    );
    $taskStmt->execute([
        ':team_id' => $teamId,
        ':cutoff_date' => $cutoffDate,
    ]);

    $items = [];
    foreach ($showStmt->fetchAll(PDO::FETCH_ASSOC) as $show) {
        if (($show['state'] ?? '') === 'canceled') {
            continue;
        }

        $date = trim((string) ($show['show_date'] ?? ''));
        $startUtc = trim((string) ($show['show_start_utc'] ?? ''));
        $endUtc = trim((string) ($show['show_end_utc'] ?? ''));
        if ($date !== '') {
            if (!validateShowSchedule($date, null, null) || $date < $cutoffDate) {
                continue;
            }
            $startUtc = '';
            $endUtc = '';
        } else {
            $start = showUtcDateTime($startUtc);
            $end = showUtcDateTime($endUtc);
            if ($start === null || $end === null || $end <= $start || $startUtc < $cutoffUtc) {
                continue;
            }
            $date = '';
        }

        $items[] = [
            'kind' => 'show',
            'id' => (int) ($show['id'] ?? 0),
            'teamId' => $teamId,
            'title' => trim((string) ($show['name'] ?? '')) ?: 'Show',
            'description' => (string) ($show['notes'] ?? ''),
            'venue' => trim((string) ($show['venue_text'] ?? '')),
            'state' => (string) ($show['state'] ?? 'provisional'),
            'date' => $date !== '' ? $date : null,
            'startUtc' => $startUtc !== '' ? $startUtc : null,
            'endUtc' => $endUtc !== '' ? $endUtc : null,
            'updatedEpoch' => max(0, (int) ($show['updated_epoch'] ?? 0)),
        ];
    }

    foreach ($taskStmt->fetchAll(PDO::FETCH_ASSOC) as $task) {
        $date = trim((string) ($task['due_date'] ?? ''));
        if (!empty($task['is_template']) || !validateShowSchedule($date, null, null) || $date < $cutoffDate) {
            continue;
        }

        $items[] = [
            'kind' => 'task',
            'id' => (int) ($task['id'] ?? 0),
            'teamId' => $teamId,
            'title' => trim((string) ($task['title'] ?? '')) ?: 'Task',
            'description' => (string) ($task['description'] ?? ''),
            'venue' => '',
            'state' => 'confirmed',
            'date' => $date,
            'startUtc' => null,
            'endUtc' => null,
            'updatedEpoch' => max(0, (int) ($task['updated_epoch'] ?? 0)),
        ];
    }

    return $items;
}
