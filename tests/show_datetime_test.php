<?php
// Show datetime tests: strict local-time conversion and mutually exclusive
// date-only versus timed show schedules.

$helperPath = __DIR__ . '/../app/models/team/show_datetime.php';
if (is_file($helperPath)) {
    require_once $helperPath;
}
require_once __DIR__ . '/../app/models/update/migrations.php';

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if ($condition) {
        echo "✓ {$label}\n";
    } else {
        echo "✗ {$label}\n";
        $failures++;
    }
};

$throwsInvalidArgument = static function (callable $operation): bool {
    try {
        $operation();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
};

$check(function_exists('showDateTimeParseHasErrors'), 'date-time parse error compatibility helper exists');
if (function_exists('showDateTimeParseHasErrors')) {
    $check(!showDateTimeParseHasErrors(false), 'PHP 8.2 no-error result is accepted');
    $check(!showDateTimeParseHasErrors(['warning_count' => 0, 'error_count' => 0]), 'PHP 8.0/8.1 no-error result is accepted');
    $check(showDateTimeParseHasErrors(['warning_count' => 1, 'error_count' => 0]), 'date-time parse warnings are detected');
    $check(showDateTimeParseHasErrors(['warning_count' => 0, 'error_count' => 1]), 'date-time parse errors are detected');
}
$check(function_exists('parseShowLocalDateTime'), 'local show datetime parser exists');
$check(function_exists('validateShowSchedule'), 'show schedule validator exists');
if (function_exists('parseShowLocalDateTime')) {
    $zurich = parseShowLocalDateTime('2027-05-10 18:00', 'Europe/Zurich');
    $newYork = parseShowLocalDateTime('2027-05-10 18:00', 'America/New_York');
    $check($zurich->format('Y-m-d H:i:s') === '2027-05-10 16:00:00' && $zurich->getTimezone()->getName() === 'UTC', 'Zurich local time converts to UTC');
    $check($newYork->format('Y-m-d H:i:s') === '2027-05-10 22:00:00' && $newYork->getTimezone()->getName() === 'UTC', 'New York local time converts to UTC');
    $check($throwsInvalidArgument(static fn () => parseShowLocalDateTime('2027-05-10 18:00', 'Invalid/Zone')), 'unknown time zone is rejected');
    $check($throwsInvalidArgument(static fn () => parseShowLocalDateTime('2027-05-10 18:00', '+02:00')), 'numeric offsets are rejected where an IANA zone is required');
    $check($throwsInvalidArgument(static fn () => parseShowLocalDateTime('2027-02-30 18:00', 'Europe/Zurich')), 'invalid calendar date is rejected');
    $check($throwsInvalidArgument(static fn () => parseShowLocalDateTime('2027-03-28 02:30', 'Europe/Zurich')), 'nonexistent Zurich daylight-saving time is rejected');
    $check($throwsInvalidArgument(static fn () => parseShowLocalDateTime('2027-10-31 02:30', 'Europe/Zurich')), 'ambiguous Zurich daylight-saving time is rejected');
}
if (function_exists('validateShowSchedule')) {
    $check(validateShowSchedule('2027-05-10', null, null), 'date-only show schedule is valid');
    $check(validateShowSchedule(null, '2027-05-10 16:00:00', '2027-05-10 18:00:00'), 'ordered timed show schedule is valid');
    $check(!validateShowSchedule('2027-05-10', '2027-05-10 16:00:00', '2027-05-10 18:00:00'), 'date-only and timed representations cannot coexist');
    $check(!validateShowSchedule(null, '2027-05-10 16:00:00', null), 'timed show requires an end');
    $check(!validateShowSchedule(null, '2027-05-10 18:00:00', '2027-05-10 16:00:00'), 'timed show end must follow start');
}
$check(function_exists('showDateInTimeZone'), 'show date formatter exists');
if (function_exists('showDateInTimeZone')) {
    $timedShow = ['show_date' => null, 'show_start_utc' => '2027-05-10 00:30:00'];
    $check(showDateInTimeZone($timedShow, 'Europe/Zurich') === '2027-05-10', 'timed show date follows Zurich local day');
    $check(showDateInTimeZone($timedShow, 'America/New_York') === '2027-05-09', 'timed show date follows another viewer local day');
    $check(showDateInTimeZone(['show_date' => '2027-05-10', 'show_start_utc' => null], 'America/New_York') === '2027-05-10', 'all-day show date never shifts by viewer time zone');
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All show datetime tests passed\n";
