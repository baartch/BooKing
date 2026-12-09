<?php

function isValidIanaTimeZone(string $timeZone): bool
{
    static $identifiers = null;
    $identifiers ??= DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
    return $timeZone === 'UTC' || in_array($timeZone, $identifiers, true);
}

/** Accept both PHP 8.0/8.1 array and PHP 8.2+ false success results. */
function showDateTimeParseHasErrors($errors): bool
{
    return is_array($errors)
        && ((int) ($errors['warning_count'] ?? 0) > 0 || (int) ($errors['error_count'] ?? 0) > 0);
}

/**
 * Convert a local wall-clock value in an IANA time zone into a UTC instant.
 * Ambiguous and nonexistent local times are rejected instead of guessed.
 */
function parseShowLocalDateTime(string $local, string $zone): DateTimeImmutable
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/', $local, $matches)) {
        throw new InvalidArgumentException('Invalid local date and time.');
    }

    $year = (int) $matches[1];
    $month = (int) $matches[2];
    $day = (int) $matches[3];
    $hour = (int) $matches[4];
    $minute = (int) $matches[5];
    $second = (int) ($matches[6] ?? 0);
    if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
        throw new InvalidArgumentException('Invalid local date and time.');
    }

    if (!isValidIanaTimeZone($zone)) {
        throw new InvalidArgumentException('Invalid time zone.');
    }
    $timeZone = new DateTimeZone($zone);

    $normalized = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    $utcZone = new DateTimeZone('UTC');
    $wallClock = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, $utcZone);
    if (!$wallClock || showDateTimeParseHasErrors(DateTimeImmutable::getLastErrors())) {
        throw new InvalidArgumentException('Invalid local date and time.');
    }

    $wallTimestamp = $wallClock->getTimestamp();
    $transitions = $timeZone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);
    $offsets = [];
    if ($transitions === false) {
        $offsets[] = $timeZone->getOffset($wallClock);
    } else {
        foreach ($transitions as $transition) {
            $offsets[] = (int) $transition['offset'];
        }
    }

    $candidates = [];
    foreach (array_unique($offsets) as $offset) {
        $timestamp = $wallTimestamp - (int) $offset;
        $candidate = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timeZone);
        if ($candidate->format('Y-m-d H:i:s') === $normalized) {
            $candidates[$timestamp] = $timestamp;
        }
    }

    if (count($candidates) !== 1) {
        throw new InvalidArgumentException('Local time is nonexistent or ambiguous in this time zone.');
    }

    return (new DateTimeImmutable('@' . reset($candidates)))->setTimezone($utcZone);
}


/**
 * Normalize submitted show form fields into the persisted date-only or UTC form.
 *
 * @return array{valid: bool, date: ?string, startUtc: ?string, endUtc: ?string, errors: string[]}
 */
function normalizeShowScheduleInput(array $input, bool $allowOriginalPreservation = false): array
{
    $date = trim((string) ($input['show_date'] ?? ''));
    $startTime = trim((string) ($input['show_start_time'] ?? ''));
    $endDate = trim((string) ($input['show_end_date'] ?? ''));
    $endTime = trim((string) ($input['show_end_time'] ?? ''));
    $timeZone = trim((string) ($input['browser_timezone'] ?? ''));

    if (!validateShowSchedule($date, null, null) && $date !== '') {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['Date is invalid.']];
    }
    if ($date === '') {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['Date is required and must be valid.']];
    }

    if ($startTime === '' && $endDate === '' && $endTime === '') {
        return ['valid' => true, 'date' => $date, 'startUtc' => null, 'endUtc' => null, 'errors' => []];
    }

    if ($startTime === '' || $endDate === '' || $endTime === '') {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['Timed shows require a start and end date and time.']];
    }
    if (!validateShowSchedule($endDate, null, null)) {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['End date is invalid.']];
    }
    if ($timeZone === '') {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['A valid browser time zone is required for timed shows.']];
    }

    $preservedOriginal = false;
    try {
        $startUtc = parseShowLocalDateTime($date . ' ' . $startTime, $timeZone)->format('Y-m-d H:i:s');
        $endUtc = parseShowLocalDateTime($endDate . ' ' . $endTime, $timeZone)->format('Y-m-d H:i:s');
    } catch (InvalidArgumentException) {
        $originalStart = showUtcDateTime((string) ($input['original_start_utc'] ?? ''));
        $originalEnd = showUtcDateTime((string) ($input['original_end_utc'] ?? ''));
        if (!$allowOriginalPreservation || !isValidIanaTimeZone($timeZone)
            || $originalStart === null || $originalEnd === null
            || !validateShowSchedule(null, $originalStart->format('Y-m-d H:i:s'), $originalEnd->format('Y-m-d H:i:s'))) {
            return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['Show time is invalid or ambiguous in the selected time zone.']];
        }

        $zone = new DateTimeZone($timeZone);
        $postedStart = $date . ' ' . (strlen($startTime) === 5 ? $startTime . ':00' : $startTime);
        $postedEnd = $endDate . ' ' . (strlen($endTime) === 5 ? $endTime . ':00' : $endTime);
        if ($originalStart->setTimezone($zone)->format('Y-m-d H:i:s') !== $postedStart
            || $originalEnd->setTimezone($zone)->format('Y-m-d H:i:s') !== $postedEnd) {
            return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['Show time is invalid or ambiguous in the selected time zone.']];
        }
        $startUtc = $originalStart->format('Y-m-d H:i:s');
        $endUtc = $originalEnd->format('Y-m-d H:i:s');
        $preservedOriginal = true;
    }

    if (!validateShowSchedule(null, $startUtc, $endUtc)) {
        return ['valid' => false, 'date' => null, 'startUtc' => null, 'endUtc' => null, 'errors' => ['End must be later than start.']];
    }

    return ['valid' => true, 'date' => null, 'startUtc' => $startUtc, 'endUtc' => $endUtc, 'preservedOriginal' => $preservedOriginal, 'errors' => []];
}

/** Preserve recovery time for timed edits, but clear it when a show becomes all-day. */
function showLegacyTimeForUpdate(?string $existingShowTime, array $schedule): ?string
{
    if (empty($schedule['valid'])) {
        return $existingShowTime;
    }
    return ($schedule['startUtc'] ?? null) === null ? null : $existingShowTime;
}
/**
 * Check that a show is represented either as one calendar date or as a
 * complete UTC start/end pair, but never both.
 */
function validateShowSchedule(?string $date, ?string $startUtc, ?string $endUtc): bool
{
    if ($date !== null && $startUtc === null && $endUtc === null) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches)) {
            return false;
        }
        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    if ($date !== null || $startUtc === null || $endUtc === null) {
        return false;
    }

    $start = showUtcDateTime($startUtc);
    $end = showUtcDateTime($endUtc);
    return $start !== null && $end !== null && $end > $start;
}

/** Refuse reads/writes while any show still has the legacy local-only schedule. */
function assertTeamShowDatetimeMigrationComplete(PDO $pdo, ?int $teamId = null): void
{
    $sql =
        'SELECT id
         FROM team_shows
         WHERE NOT (
           (show_date IS NOT NULL AND show_time IS NULL AND show_start_utc IS NULL AND show_end_utc IS NULL)
           OR (show_date IS NULL AND show_start_utc IS NOT NULL AND show_end_utc IS NOT NULL AND show_end_utc > show_start_utc)
         )';
    $params = [];
    if ($teamId !== null && $teamId > 0) {
        $sql .= ' AND team_id = :team_id';
        $params[':team_id'] = $teamId;
    }
    $sql .= ' LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetchColumn() !== false) {
        throw new RuntimeException('Show datetime migration is incomplete; run scripts/migrate_show_datetimes.php --apply before using show calendars.');
    }
}

/** Parse a canonical UTC DATETIME string, returning null when malformed. */
function showUtcDateTime(string $value): ?DateTimeImmutable
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return null;
    }

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if (!$dateTime || showDateTimeParseHasErrors(DateTimeImmutable::getLastErrors()) || $dateTime->format('Y-m-d H:i:s') !== $value) {
        return null;
    }
    return $dateTime;
}

/** Return a show calendar date in the requested viewer zone. */
function showDateInTimeZone(array $show, string $timeZone = 'Europe/Zurich'): string
{
    $date = trim((string) ($show['show_date'] ?? ''));
    if ($date !== '') {
        return $date;
    }

    $startUtc = showUtcDateTime((string) ($show['show_start_utc'] ?? ''));
    if ($startUtc === null) {
        return '';
    }
    if (!isValidIanaTimeZone($timeZone)) {
        throw new InvalidArgumentException('Invalid time zone.');
    }
    return $startUtc->setTimezone(new DateTimeZone($timeZone))->format('Y-m-d');
}

/** Return a local date-and-time range for a timed show, or null if invalid. */
function formatShowDateTimeRange(array $show, string $timeZone = 'Europe/Zurich'): ?string
{
    $startUtc = showUtcDateTime((string) ($show['show_start_utc'] ?? ''));
    $endUtc = showUtcDateTime((string) ($show['show_end_utc'] ?? ''));
    if ($startUtc === null || $endUtc === null || $endUtc <= $startUtc) {
        return null;
    }

    if (!isValidIanaTimeZone($timeZone)) {
        throw new InvalidArgumentException('Invalid time zone.');
    }
    $zone = new DateTimeZone($timeZone);
    $start = $startUtc->setTimezone($zone);
    $end = $endUtc->setTimezone($zone);
    $date = $start->format('Y-m-d');
    if ($end->format('Y-m-d') !== $date) {
        $date .= ' – ' . $end->format('Y-m-d');
    }
    return $date . ' ' . $start->format('H:i') . '–' . $end->format('H:i');
}
