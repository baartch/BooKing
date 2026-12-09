<?php
require_once __DIR__ . '/../team/show_datetime.php';

/** Serialize calendar events as RFC 5545 iCalendar text. */
function renderTeamICalendar(array $items, string $teamName, string $uidNamespace, string $baseUrl): string
{
    $baseUrl = rtrim($baseUrl, '/');
    $baseParts = parse_url($baseUrl);
    if (preg_match('/[\x00-\x20\x7F]/', $baseUrl) || !is_array($baseParts) || strtolower((string) ($baseParts['scheme'] ?? '')) !== 'https'
        || trim((string) ($baseParts['host'] ?? '')) === ''
        || isset($baseParts['user']) || isset($baseParts['pass'])) {
        throw new InvalidArgumentException('Calendar links require a canonical HTTPS base URL.');
    }
    if (!preg_match('/^[A-Za-z0-9.-]{1,128}$/', $uidNamespace)) {
        throw new InvalidArgumentException('Calendar UID namespace is invalid.');
    }

    $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $stamp = $nowUtc->format('Ymd\THis\Z');
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//BooKing//Team Calendar//EN',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'X-WR-CALNAME:' . escapeIcalText($teamName),
    ];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $kind = (string) ($item['kind'] ?? '');
        $id = (int) ($item['id'] ?? 0);
        if (!in_array($kind, ['show', 'task'], true) || $id <= 0) {
            continue;
        }

        $date = trim((string) ($item['date'] ?? ''));
        $startUtc = trim((string) ($item['startUtc'] ?? ''));
        $endUtc = trim((string) ($item['endUtc'] ?? ''));
        if ($date !== '') {
            if (!validateShowSchedule($date, null, null)) {
                continue;
            }
            $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
            if (!$startDate || showDateTimeParseHasErrors(DateTimeImmutable::getLastErrors())) {
                continue;
            }
            $endDate = $startDate->modify('+1 day');
            $startProperty = 'DTSTART;VALUE=DATE:' . $startDate->format('Ymd');
            $endProperty = 'DTEND;VALUE=DATE:' . $endDate->format('Ymd');
        } else {
            $start = showUtcDateTime($startUtc);
            $end = showUtcDateTime($endUtc);
            if ($start === null || $end === null || $end <= $start) {
                continue;
            }
            $startProperty = 'DTSTART:' . $start->format('Ymd\THis\Z');
            $endProperty = 'DTEND:' . $end->format('Ymd\THis\Z');
        }

        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            $title = $kind === 'show' ? 'Show' : 'Task';
        }
        $state = (string) ($item['state'] ?? '');
        $status = $kind === 'show' && $state === 'provisional' ? 'TENTATIVE' : 'CONFIRMED';
        $detailQuery = http_build_query([
            'tab' => $kind === 'show' ? 'shows' : 'tasks',
            'team_id' => (int) ($item['teamId'] ?? 0),
            $kind === 'show' ? 'show_id' : 'task_id' => $id,
        ]);
        $detailUrl = $baseUrl . '/app/controllers/team/index.php?' . $detailQuery;
        $updatedEpoch = max(0, (int) ($item['updatedEpoch'] ?? 0));
        $lastModified = $updatedEpoch > 0
            ? (new DateTimeImmutable('@' . $updatedEpoch))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z')
            : '19700101T000000Z';

        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . $kind . '-' . $id . '@' . $uidNamespace;
        $lines[] = 'DTSTAMP:' . $stamp;
        $lines[] = 'LAST-MODIFIED:' . $lastModified;
        $lines[] = $startProperty;
        $lines[] = $endProperty;
        $lines[] = 'SUMMARY:' . escapeIcalText($title);
        $lines[] = 'STATUS:' . $status;
        if ($kind === 'show' && $state !== '') {
            $lines[] = 'X-BOOKING-STATE:' . escapeIcalText($state);
        }
        $venue = trim((string) ($item['venue'] ?? ''));
        if ($kind === 'show' && $venue !== '') {
            $lines[] = 'LOCATION:' . escapeIcalText($venue);
        }
        $description = (string) ($item['description'] ?? '');
        if ($description !== '') {
            $lines[] = 'DESCRIPTION:' . escapeIcalText($description);
        }
        $lines[] = 'URL:' . $detailUrl;
        $lines[] = 'END:VEVENT';
    }

    $lines[] = 'END:VCALENDAR';
    $folded = array_map('foldIcalLine', $lines);
    return implode("\r\n", $folded) . "\r\n";
}

function escapeIcalText(string $value): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace("\n", '\\n', $value);
    return str_replace([';', ','], ['\\;', '\\,'], $value);
}

/** Fold a content line at 75 octets without splitting a UTF-8 character. */
function foldIcalLine(string $line): string
{
    if (preg_match('//u', $line) !== 1) {
        $validUtf8 = @iconv('UTF-8', 'UTF-8//IGNORE', $line);
        $line = $validUtf8 === false ? '' : $validUtf8;
    }
    $characters = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === false) {
        $characters = str_split($line);
    }

    $folded = [];
    $current = '';
    $length = 0;
    foreach ($characters as $character) {
        $characterLength = strlen($character);
        if ($current !== '' && $length + $characterLength > 75) {
            $folded[] = $current;
            $current = ' ' . $character;
            $length = 1 + $characterLength;
            continue;
        }
        $current .= $character;
        $length += $characterLength;
    }
    $folded[] = $current;
    return implode("\r\n", $folded);
}
