<?php
require_once __DIR__ . '/../team/show_datetime.php';

/** Return the rolling cutoff at the same calendar date in the prior year. */
function teamCalendarCutoff(DateTimeImmutable $now): array
{
    $zone = new DateTimeZone('Europe/Zurich');
    $localNow = $now->setTimezone($zone);
    $year = (int) $localNow->format('Y') - 1;
    $month = (int) $localNow->format('m');
    $day = (int) $localNow->format('d');
    while ($day > 1 && !checkdate($month, $day, $year)) {
        $day--;
    }
    $localCutoff = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), $zone);
    return [
        'date' => $localCutoff->format('Y-m-d'),
        'utc' => $localCutoff->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    ];
}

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

    assertTeamShowDatetimeMigrationComplete($pdo, $teamId);

    $cutoff = teamCalendarCutoff($now);
    $cutoffDate = $cutoff['date'];
    $cutoffUtc = $cutoff['utc'];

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

/** Build the public feed response without exposing token-dependent details. */
function buildTeamCalendarSubscriptionResponse(PDO $pdo, string $token, string $canonicalBaseUrl, DateTimeImmutable $now): array
{
    $notFound = ['status' => 404, 'contentType' => 'text/plain; charset=utf-8', 'body' => "Calendar not found.\n"];
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        return $notFound;
    }

    try {
        $baseUrl = normalizeCalendarCanonicalBaseUrl($canonicalBaseUrl);
        $subscription = resolveCalendarSubscription($pdo, $token);
        if ($subscription === null) {
            return $notFound;
        }

        $teamStmt = $pdo->prepare('SELECT name FROM teams WHERE id = :team_id LIMIT 1');
        $teamStmt->execute([':team_id' => $subscription['teamId']]);
        $teamName = (string) ($teamStmt->fetchColumn() ?: 'Team calendar');
        $items = fetchTeamCalendarItems($pdo, $subscription['teamId'], $now);
        $namespace = getCalendarUidNamespace($pdo);
        return [
            'status' => 200,
            'contentType' => 'text/calendar; charset=utf-8',
            'body' => renderTeamICalendar($items, $teamName, $namespace, $baseUrl),
        ];
    } catch (Throwable) {
        return ['status' => 500, 'contentType' => 'text/plain; charset=utf-8', 'body' => "Calendar feed unavailable.\n"];
    }
}
