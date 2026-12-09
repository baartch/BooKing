<?php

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

    try {
        $timeZone = new DateTimeZone($zone);
    } catch (Throwable $error) {
        throw new InvalidArgumentException('Invalid time zone.', 0, $error);
    }

    $normalized = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    $utcZone = new DateTimeZone('UTC');
    $wallClock = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, $utcZone);
    if (!$wallClock || DateTimeImmutable::getLastErrors() !== false) {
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

/** Parse a canonical UTC DATETIME string, returning null when malformed. */
function showUtcDateTime(string $value): ?DateTimeImmutable
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return null;
    }

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if (!$dateTime || DateTimeImmutable::getLastErrors() !== false || $dateTime->format('Y-m-d H:i:s') !== $value) {
        return null;
    }
    return $dateTime;
}
