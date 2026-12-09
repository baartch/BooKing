<?php
// Read-only calendar feed data and iCalendar serialization tests.

$feedPath = __DIR__ . '/../app/models/calendar/feed.php';
$icalPath = __DIR__ . '/../app/models/calendar/ical.php';
if (is_file($feedPath)) require_once $feedPath;
if (is_file($icalPath)) require_once $icalPath;

final class CalendarIcalTestPDO extends PDO
{
    public array $showRows = [];
    public array $taskRows = [];
    public array $queries = [];

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CalendarIcalTestStatement($this, $query);
    }

    public function rowsFor(string $query): array
    {
        return str_contains($query, 'FROM team_shows') ? $this->showRows : $this->taskRows;
    }
}

final class CalendarIcalTestStatement extends PDOStatement
{
    private array $rows = [];
    private mixed $column = false;

    public function __construct(private CalendarIcalTestPDO $pdo, private string $query) {}

    public function execute(?array $params = null): bool
    {
        if (str_contains($this->query, 'WHERE NOT (')) {
            $this->rows = [];
            $this->column = false;
            return true;
        }
        $this->pdo->queries[] = ['sql' => $this->query, 'params' => $params ?? []];
        $this->rows = $this->pdo->rowsFor($this->query);
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->column;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if ($condition) {
        echo "✓ {$label}\n";
    } else {
        echo "✗ {$label}\n";
        $failures++;
    }
};

$check(function_exists('fetchTeamCalendarItems'), 'team-scoped calendar feed query exists');
$check(function_exists('renderTeamICalendar'), 'iCalendar serializer exists');
$calendarFeedSource = (string) file_get_contents(__DIR__ . '/../app/models/calendar/feed.php');
$check(str_contains($calendarFeedSource, 'assertTeamShowDatetimeMigrationComplete'), 'private feed blocks unconverted show rows');
if (function_exists('fetchTeamCalendarItems') && function_exists('renderTeamICalendar')) {
    $pdo = new CalendarIcalTestPDO();
    $pdo->showRows = [
        ['id' => 1, 'name' => 'All-day cutoff', 'show_date' => '2026-12-09', 'show_start_utc' => null, 'show_end_utc' => null, 'venue_text' => 'Town Hall', 'state' => 'definitely', 'notes' => 'All day', 'updated_epoch' => 1828310400],
        ['id' => 2, 'name' => 'Hörbücher, Live; \\ Matinee', 'show_date' => null, 'show_start_utc' => '2026-12-08 23:00:00', 'show_end_utc' => '2026-12-09 01:00:00', 'venue_text' => 'Zürich, Saal; 1', 'state' => 'provisional', 'notes' => "Doors open\nBring, snacks;\\ please", 'updated_epoch' => 1828310400],
        ['id' => 3, 'name' => 'Canceled', 'show_date' => '2027-01-01', 'show_start_utc' => null, 'show_end_utc' => null, 'venue_text' => null, 'state' => 'canceled', 'notes' => null, 'updated_epoch' => 1828310400],
        ['id' => 4, 'name' => 'Too old', 'show_date' => '2026-12-08', 'show_start_utc' => null, 'show_end_utc' => null, 'venue_text' => null, 'state' => 'definitely', 'notes' => null, 'updated_epoch' => 1828310400],
        ['id' => 5, 'name' => 'Far future', 'show_date' => '2045-01-01', 'show_start_utc' => null, 'show_end_utc' => null, 'venue_text' => null, 'state' => 'definitely', 'notes' => null, 'updated_epoch' => 1828310400],
        ['id' => 6, 'name' => 'Zürich ' . str_repeat('é', 40), 'show_date' => '2046-01-01', 'show_start_utc' => null, 'show_end_utc' => null, 'venue_text' => null, 'state' => 'definitely', 'notes' => null, 'updated_epoch' => 1828310400],
        ['id' => 7, 'name' => 'Too old timed', 'show_date' => null, 'show_start_utc' => '2026-12-08 22:59:00', 'show_end_utc' => '2026-12-08 23:30:00', 'venue_text' => null, 'state' => 'definitely', 'notes' => null, 'updated_epoch' => 1828310400],
    ];
    $pdo->taskRows = [
        ['id' => 11, 'title' => 'Task at cutoff', 'due_date' => '2026-12-09', 'description' => 'Keep, this; \\ safe', 'is_template' => 0, 'updated_epoch' => 1828310400],
        ['id' => 12, 'title' => 'Undated', 'due_date' => null, 'description' => null, 'is_template' => 0, 'updated_epoch' => 1828310400],
        ['id' => 13, 'title' => 'Template', 'due_date' => '2027-01-01', 'description' => null, 'is_template' => 1, 'updated_epoch' => 1828310400],
        ['id' => 14, 'title' => 'Too old task', 'due_date' => '2026-12-08', 'description' => null, 'is_template' => 0, 'updated_epoch' => 1828310400],
        ['id' => 15, 'title' => 'Future task', 'due_date' => '2045-01-01', 'description' => null, 'is_template' => 0, 'updated_epoch' => 1828310400],
    ];

    $now = new DateTimeImmutable('2027-12-09T00:00:00Z');
    $items = fetchTeamCalendarItems($pdo, 7, $now);
    $check(array_column($items, 'id') === [1, 2, 5, 6, 11, 15], 'includes cutoff and far-future items while excluding canceled, timed/date old, undated and template rows');
    $check(count($pdo->queries) === 2 && str_contains($pdo->queries[0]['sql'], 'team_id = :team_id') && str_contains($pdo->queries[1]['sql'], 'team_id = :team_id') && $pdo->queries[0]['params'][':team_id'] === 7 && $pdo->queries[1]['params'][':team_id'] === 7, 'queries scope both event kinds to the requested team');
    $check(($pdo->queries[0]['params'][':cutoff_date'] ?? null) === '2026-12-09' && ($pdo->queries[0]['params'][':cutoff_utc'] ?? null) === '2026-12-08 23:00:00', 'timed cutoff uses the UTC instant for Zurich midnight');
    $check(($items[0]['date'] ?? null) === '2026-12-09' && ($items[1]['startUtc'] ?? null) === '2026-12-08 23:00:00', 'all-day date remains date-only and timed event retains UTC values');
    fetchTeamCalendarItems($pdo, 7, new DateTimeImmutable('2028-02-29T00:00:00Z'));
    $check(($pdo->queries[2]['params'][':cutoff_date'] ?? null) === '2027-02-28' && ($pdo->queries[2]['params'][':cutoff_utc'] ?? null) === '2027-02-27 23:00:00', 'leap-day cutoff clamps to the prior February month end in Zurich');

    $calendar = renderTeamICalendar($items, 'Brass, Zürich', 'booking-installation-123', 'https://booking.example');
    $unfoldedCalendar = preg_replace("/\\r\\n[ \\t]/", '', $calendar) ?? $calendar;
    $check(str_starts_with($calendar, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n") && str_ends_with($calendar, "END:VCALENDAR\r\n"), 'emits a complete CRLF-delimited VCALENDAR');
    $check(str_contains($calendar, 'X-WR-CALNAME:Brass\\, Zürich') && str_contains($calendar, 'UID:show-2@booking-installation-123'), 'escapes calendar name and gives show a stable namespaced UID');
    $check(str_contains($calendar, 'UID:task-11@booking-installation-123') && substr_count($calendar, 'UID:') === count($items), 'show and task UIDs are distinct and stable');
    $check(str_contains($calendar, 'DTSTART;VALUE=DATE:20261209' . "\r\n" . 'DTEND;VALUE=DATE:20261210'), 'all-day event uses a next-day exclusive date end');
    $check(str_contains($calendar, 'DTSTART:20261208T230000Z' . "\r\n" . 'DTEND:20261209T010000Z'), 'timed cross-midnight event uses UTC start and end');
    $check(str_contains($calendar, 'STATUS:CONFIRMED') && str_contains($calendar, 'STATUS:TENTATIVE'), 'definite and provisional shows map to iCalendar status');
    $check(str_contains($calendar, 'LOCATION:Zürich\\, Saal\\; 1') && str_contains($calendar, 'SUMMARY:Hörbücher\\, Live\\; \\\\ Matinee'), 'venue and show name are escaped as iCalendar text');
    $check(str_contains($calendar, 'DESCRIPTION:Doors open\\nBring\\, snacks\\;\\\\ please') && str_contains($calendar, 'DTSTAMP:') && str_contains($calendar, 'LAST-MODIFIED:'), 'description escapes text and events have UTC revision timestamps');
    $check(str_contains($unfoldedCalendar, 'URL:https://booking.example/app/controllers/team/index.php?') && str_contains($unfoldedCalendar, 'show_id=2') && str_contains($unfoldedCalendar, 'task_id=11'), 'show and task events link back to absolute BooKing details');
    $check(str_contains($unfoldedCalendar, 'SUMMARY:Zürich ' . str_repeat('é', 40)), 'long multibyte summary survives UTF-8-safe folding and unfolding');

    $lines = explode("\r\n", rtrim($calendar, "\r\n"));
    $validFoldedLines = true;
    foreach ($lines as $line) {
        if (strlen($line) > 75 || preg_match('//u', $line) !== 1) {
            $validFoldedLines = false;
            break;
        }
    }
    $check($validFoldedLines, 'folds serialized lines at UTF-8 boundaries to at most 75 octets');
    $oldItem = $items[0];
    $oldItem['updatedEpoch'] = 0;
    $edgeCalendar = renderTeamICalendar([$oldItem], 'Team', 'booking-installation-123', 'https://booking.example/a,b;semi');
    $edgeUnfolded = preg_replace("/\\r\\n[ \\t]/", '', $edgeCalendar) ?? $edgeCalendar;
    $check(str_contains($edgeUnfolded, 'LAST-MODIFIED:19700101T000000Z'), 'missing revision timestamp uses a stable value');
    $check(str_contains($edgeUnfolded, 'URL:https://booking.example/a,b;semi/app/controllers/team/index.php?'), 'URL property preserves URI punctuation rather than text-escaping it');
    $rejectsControlUrl = false;
    try { renderTeamICalendar([$oldItem], 'Team', 'booking-installation-123', "https://booking.example/ok\r\nX-Evil: yes"); } catch (InvalidArgumentException) { $rejectsControlUrl = true; }
    $check($rejectsControlUrl, 'rejects canonical URLs containing line breaks before iCalendar URL emission');
    $dirtyItem = $items[0];
    $dirtyItem['description'] = 'safe' . chr(0) . 'value' . chr(1);
    $dirtyCalendar = renderTeamICalendar([$dirtyItem], 'Team', 'booking-installation-123', 'https://booking.example');
    $check(!str_contains($dirtyCalendar, chr(0)) && !str_contains($dirtyCalendar, chr(1)), 'removes forbidden control characters from text properties');
    $again = renderTeamICalendar($items, 'Brass, Zürich', 'booking-installation-123', 'https://booking.example');
    preg_match_all('/^UID:(.+)$/m', $calendar, $uidMatches);
    preg_match_all('/^UID:(.+)$/m', $again, $uidAgainMatches);
    $check($uidMatches[1] === $uidAgainMatches[1], 'event UIDs remain stable across feed refreshes');
    $editedItems = $items;
    $editedItems[1]['title'] = 'Renamed show';
    $editedItems[1]['startUtc'] = '2026-12-09 00:00:00';
    $editedItems[1]['endUtc'] = '2026-12-09 02:00:00';
    $editedCalendar = renderTeamICalendar($editedItems, 'Brass, Zürich', 'booking-installation-123', 'https://booking.example');
    preg_match_all('/^UID:(.+)$/m', $editedCalendar, $editedUidMatches);
    $check($uidMatches[1] === $editedUidMatches[1], 'event UIDs remain stable after a show edit');
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All calendar iCalendar tests passed\n";
