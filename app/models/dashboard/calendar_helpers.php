<?php
require_once __DIR__ . '/../team/show_datetime.php';

function resolveDashboardCalendarTeam(array $teams, int $requestedTeamId): ?array
{
    if ($requestedTeamId <= 0) {
        return null;
    }

    foreach ($teams as $team) {
        if ((int) ($team['id'] ?? 0) === $requestedTeamId) {
            return $team;
        }
    }

    return null;
}

function parseDashboardCalendarDateRange(string $start, string $end): ?array
{
    $startDate = substr($start, 0, 10);
    $endDate = substr($end, 0, 10);
    foreach ([$start, $end] as $value) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:T.*)?$/', $value)) {
            return null;
        }
        $date = substr($value, 0, 10);
        if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            return null;
        }
        if (strlen($value) > 10) {
            try {
                new DateTimeImmutable($value);
            } catch (Throwable $error) {
                return null;
            }
        }
    }

    if ($endDate <= $startDate) {
        return null;
    }

    return [$startDate, $endDate];
}

function parseDashboardCalendarRequest(array $query): ?array
{
    $teamValue = $query['team_id'] ?? null;
    $startValue = $query['start'] ?? null;
    $endValue = $query['end'] ?? null;
    $timeZoneValue = $query['timezone'] ?? 'Europe/Zurich';
    if ((!is_string($teamValue) && !is_int($teamValue)) || !is_string($startValue) || !is_string($endValue) || !is_string($timeZoneValue)) {
        return null;
    }

    $teamId = filter_var($teamValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $range = parseDashboardCalendarDateRange($startValue, $endValue);
    if (!isValidIanaTimeZone($timeZoneValue)) {
        return null;
    }
    if ($teamId === false || $range === null) {
        return null;
    }

    return ['teamId' => (int) $teamId, 'range' => $range, 'timeZone' => $timeZoneValue];
}

function fetchDashboardCalendarEvents(PDO $pdo, array $teams, int $requestedTeamId, array $range, string $timeZone = 'Europe/Zurich'): ?array
{
    $team = resolveDashboardCalendarTeam($teams, $requestedTeamId);
    if ($team === null || count($range) !== 2) {
        return null;
    }

    if (!isValidIanaTimeZone($timeZone)) {
        return null;
    }
    $zone = new DateTimeZone($timeZone);

    [$startDate, $endDate] = $range;

    assertTeamShowDatetimeMigrationComplete($pdo, $requestedTeamId);
    $startUtc = (new DateTimeImmutable($startDate . ' 00:00:00', $zone))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $endUtc = (new DateTimeImmutable($endDate . ' 00:00:00', $zone))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $showStmt = $pdo->prepare(
        'SELECT id, name, show_date, show_start_utc, show_end_utc, state, notes
         FROM team_shows
         WHERE team_id = :team_id
           AND state <> \'canceled\'
           AND (
             (show_date IS NOT NULL AND show_date >= :start_date AND show_date < :end_date)
             OR (show_start_utc IS NOT NULL AND show_end_utc > :start_utc AND show_start_utc < :end_utc)
           )
         ORDER BY COALESCE(show_start_utc, CONCAT(show_date, \' 00:00:00\')), id'
    );
    $showStmt->execute([
        ':team_id' => $requestedTeamId,
        ':start_date' => $startDate,
        ':end_date' => $endDate,
        ':start_utc' => $startUtc,
        ':end_utc' => $endUtc,
    ]);

    $taskStmt = $pdo->prepare(
        'SELECT id, title, due_date, description, is_template
         FROM team_tasks
         WHERE team_id = :team_id
           AND is_template = 0
           AND due_date IS NOT NULL
           AND due_date >= :start_date
           AND due_date < :end_date
         ORDER BY due_date, id'
    );
    $taskStmt->execute([
        ':team_id' => $requestedTeamId,
        ':start_date' => $startDate,
        ':end_date' => $endDate,
    ]);

    return buildDashboardCalendarEvents($showStmt->fetchAll(), $taskStmt->fetchAll(), $team);
}

function buildDashboardCalendarFeedResponse(PDO $pdo, array $teams, int $requestedTeamId, array $range, string $timeZone = 'Europe/Zurich'): array
{
    try {
        $events = fetchDashboardCalendarEvents($pdo, $teams, $requestedTeamId, $range, $timeZone);
    } catch (Throwable $error) {
        return ['status' => 500, 'body' => ['error' => 'Failed to load calendar events.']];
    }

    if ($events === null) {
        return ['status' => 403, 'body' => ['error' => 'You do not have access to this team.']];
    }

    return ['status' => 200, 'body' => $events];
}

function buildDashboardCalendarEvents(array $shows, array $tasks, array $team): array
{
    $teamId = (int) ($team['id'] ?? 0);
    $teamName = (string) ($team['name'] ?? '');
    $events = [];

    foreach ($shows as $show) {
        if (($show['state'] ?? '') === 'canceled') {
            continue;
        }

        $showId = (int) ($show['id'] ?? 0);
        $name = trim((string) ($show['name'] ?? ''));
        $isAllDay = !empty($show['show_date']);
        if ($isAllDay) {
            $start = (string) $show['show_date'];
            $end = null;
        } else {
            $startUtc = showUtcDateTime((string) ($show['show_start_utc'] ?? ''));
            $endUtc = showUtcDateTime((string) ($show['show_end_utc'] ?? ''));
            if ($startUtc === null || $endUtc === null || $endUtc <= $startUtc) {
                continue;
            }
            $start = $startUtc->format('Y-m-d\\TH:i:s\\Z');
            $end = $endUtc->format('Y-m-d\\TH:i:s\\Z');
        }

        $event = [
            'id' => 'show-' . $showId,
            'title' => $name !== '' ? $name : 'Show',
            'start' => $start,
            'allDay' => $isAllDay,
            'extendedProps' => [
                'kind' => 'show',
                'teamId' => $teamId,
                'teamName' => $teamName,
                'description' => (string) ($show['notes'] ?? ''),
                'detailUrl' => BASE_PATH . '/app/controllers/team/index.php?' . http_build_query([
                    'tab' => 'shows',
                    'team_id' => $teamId,
                    'show_id' => $showId,
                ]),
            ],
        ];
        if ($end !== null) {
            $event['end'] = $end;
        }
        $events[] = $event;
    }

    foreach ($tasks as $task) {
        if (!empty($task['is_template']) || empty($task['due_date'])) {
            continue;
        }

        $taskId = (int) ($task['id'] ?? 0);
        $events[] = [
            'id' => 'task-' . $taskId,
            'title' => (string) ($task['title'] ?? ''),
            'start' => (string) $task['due_date'],
            'allDay' => true,
            'extendedProps' => [
                'kind' => 'task',
                'teamId' => $teamId,
                'teamName' => $teamName,
                'description' => (string) ($task['description'] ?? ''),
                'detailUrl' => BASE_PATH . '/app/controllers/team/index.php?' . http_build_query([
                    'tab' => 'tasks',
                    'team_id' => $teamId,
                    'task_id' => $taskId,
                ]),
            ],
        ];
    }

    return $events;
}
