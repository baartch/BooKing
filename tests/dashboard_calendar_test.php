<?php
if (!defined('BASE_PATH')) {
    define('BASE_PATH', (string) (getenv('DASHBOARD_CALENDAR_TEST_BASE_PATH') ?: ''));
}
if (!function_exists('renderPageStart')) {
    function renderPageStart(string $title, array $options = []): void
    {
        $GLOBALS['dashboardCalendarPageOptions'] = $options;
    }
    function renderPageEnd(array $options = []): void {}
}
if (!function_exists('getCsrfToken')) {
    function getCsrfToken(): string { return 'dashboard-calendar-csrf'; }
}
require_once __DIR__ . '/../app/models/dashboard/calendar_helpers.php';
require_once __DIR__ . '/../app/models/dashboard/email_helpers.php';

final class DashboardCalendarTestPDO extends PDO
{
    public array $queries = [];
    public array $showRows = [];
    public array $taskRows = [];
    public bool $throwOnPrepare = false;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->throwOnPrepare) {
            throw new RuntimeException('sensitive database details');
        }
        return new DashboardCalendarTestPDOStatement($this, $query);
    }

    public function rowsFor(string $query): array
    {
        return str_contains($query, 'FROM team_shows') ? $this->showRows : $this->taskRows;
    }
}

final class DashboardCalendarTestPDOStatement extends PDOStatement
{
    private mixed $column = false;

    public function __construct(private DashboardCalendarTestPDO $pdo, private string $query) {}

    public function execute(?array $params = null): bool
    {
        if (str_contains($this->query, 'WHERE NOT (')) {
            $this->column = false;
            return true;
        }
        $this->pdo->queries[] = ['sql' => $this->query, 'params' => $params ?? []];
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->column;
    }


    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->pdo->rowsFor($this->query);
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

$team = ['id' => 7, 'name' => 'Brass Ensemble'];
$events = buildDashboardCalendarEvents(
    [
        ['id' => 11, 'name' => 'Spring Concert', 'show_date' => null, 'show_start_utc' => '2027-05-14 17:30:00', 'show_end_utc' => '2027-05-14 19:30:00', 'state' => 'definitely', 'notes' => 'Doors at seven'],
        ['id' => 12, 'name' => 'Canceled Concert', 'show_date' => '2027-05-15', 'show_start_utc' => null, 'show_end_utc' => null, 'state' => 'canceled', 'notes' => 'Canceled'],
        ['id' => 13, 'name' => null, 'show_date' => '2027-05-16', 'show_start_utc' => null, 'show_end_utc' => null, 'state' => 'provisional', 'notes' => null], 
    ],
    [
        ['id' => 21, 'title' => 'Book venue', 'due_date' => '2027-05-12', 'description' => 'Call the hall', 'is_template' => 0],
        ['id' => 22, 'title' => 'No due date', 'due_date' => null, 'description' => null, 'is_template' => 0],
        ['id' => 23, 'title' => 'Task template', 'due_date' => '2027-05-13', 'description' => null, 'is_template' => 1],
    ],
    $team
);

$check(count($events) === 3, 'omits canceled shows, tasks without due dates, and templates');
$check($events[0]['id'] === 'show-11' && $events[0]['start'] === '2027-05-14T17:30:00Z' && $events[0]['end'] === '2027-05-14T19:30:00Z', 'timed show event carries UTC start and end');
$check($events[0]['title'] === 'Spring Concert' && $events[0]['extendedProps']['description'] === 'Doors at seven', 'show event includes name and notes for its preview');
$check($events[0]['extendedProps']['detailUrl'] === BASE_PATH . '/app/controllers/team/index.php?tab=shows&team_id=7&show_id=11', 'show event links to team show detail');
$check($events[1]['start'] === '2027-05-16' && $events[1]['allDay'] === true && $events[1]['title'] === 'Show', 'untimed show is an all-day event with a fallback name');
$check($events[1]['extendedProps']['description'] === '', 'normalizes nullable show notes to an empty preview value');
$check($events[2]['start'] === '2027-05-12' && $events[2]['allDay'] === true, 'task event uses all-day due date');
$check($events[2]['title'] === 'Book venue' && $events[2]['extendedProps']['description'] === 'Call the hall', 'task event includes title and description for its preview');
$check($events[2]['extendedProps']['detailUrl'] === BASE_PATH . '/app/controllers/team/index.php?tab=tasks&team_id=7&task_id=21', 'task event links to team task detail');
$check(resolveDashboardCalendarTeam([['id' => 7, 'name' => 'Brass Ensemble']], 7)['name'] === 'Brass Ensemble', 'accepts a team in the user membership list');
$check(resolveDashboardCalendarTeam([['id' => 7, 'name' => 'Brass Ensemble']], 8) === null, 'rejects a team outside the user membership list');
$check(parseDashboardCalendarDateRange('2027-05-01T00:00:00Z', '2027-06-01T00:00:00Z') === ['2027-05-01', '2027-06-01'], 'parses FullCalendar date range as an inclusive start and exclusive end');
$check(parseDashboardCalendarDateRange('2027-02-30', '2027-03-01') === null, 'rejects invalid calendar dates');
$check(parseDashboardCalendarDateRange('2027-05-01T99:00:00Z', '2027-06-01') === null, 'rejects malformed datetime values');
$check(parseDashboardCalendarDateRange('2027-06-01', '2027-05-01') === null, 'rejects reversed date ranges');
$request = parseDashboardCalendarRequest(['team_id' => '7', 'start' => '2027-05-01T00:00:00-07:00', 'end' => '2027-06-01T00:00:00-07:00', 'timezone' => 'America/Los_Angeles']);
$check($request === ['teamId' => 7, 'range' => ['2027-05-01', '2027-06-01'], 'timeZone' => 'America/Los_Angeles'], 'parses range in the detected browser zone without shifting all-day bounds');
$check(parseDashboardCalendarRequest(['team_id' => '7', 'start' => '2027-05-01', 'end' => '2027-06-01', 'timezone' => 'Invalid/Zone']) === null, 'rejects an invalid browser time zone');
$check(parseDashboardCalendarRequest(['team_id' => '7', 'start' => '2027-05-01', 'end' => '2027-06-01', 'timezone' => '+02:00']) === null, 'requires an IANA browser time zone rather than a fixed offset');
$check(parseDashboardCalendarRequest(['team_id' => ['7'], 'start' => '2027-05-01', 'end' => '2027-06-01']) === null, 'rejects array-valued team IDs');
$check(parseDashboardCalendarRequest(['team_id' => '7junk', 'start' => '2027-05-01', 'end' => '2027-06-01']) === null, 'rejects malformed team IDs rather than coercing them');
$check(parseDashboardCalendarRequest(['team_id' => '7', 'start' => ['2027-05-01'], 'end' => '2027-06-01']) === null, 'rejects array-valued date params');
$check(parseDashboardCalendarRequest(['team_id' => '0', 'start' => '2027-05-01', 'end' => '2027-06-01']) === null, 'rejects non-positive team IDs');

$unauthorizedPdo = new DashboardCalendarTestPDO();
$check(fetchDashboardCalendarEvents($unauthorizedPdo, [['id' => 7, 'name' => 'Brass']], 8, ['2027-05-01', '2027-06-01']) === null, 'does not return events for an unauthorized team');
$check($unauthorizedPdo->queries === [], 'rejects unauthorized teams before issuing event queries');

$authorizedPdo = new DashboardCalendarTestPDO();
$authorizedPdo->showRows = [['id' => 11, 'name' => 'Spring Concert', 'show_date' => null, 'show_start_utc' => '2027-05-14 17:30:00', 'show_end_utc' => '2027-05-14 19:30:00', 'state' => 'definitely', 'notes' => 'Doors at seven']];
$authorizedPdo->taskRows = [['id' => 21, 'title' => 'Book venue', 'due_date' => '2027-05-12', 'description' => 'Call the hall', 'is_template' => 0]];
$authorizedEvents = fetchDashboardCalendarEvents($authorizedPdo, [['id' => 7, 'name' => 'Brass']], 7, ['2027-05-01', '2027-06-01']);
$check(count($authorizedEvents ?? []) === 2, 'loads the authorized team show and task events');
$expectedShowParams = [':team_id' => 7, ':start_date' => '2027-05-01', ':end_date' => '2027-06-01', ':start_utc' => '2027-04-30 22:00:00', ':end_utc' => '2027-05-31 22:00:00'];
$expectedTaskParams = [':team_id' => 7, ':start_date' => '2027-05-01', ':end_date' => '2027-06-01'];
$check(count($authorizedPdo->queries) === 2 && $authorizedPdo->queries[0]['params'] === $expectedShowParams && $authorizedPdo->queries[1]['params'] === $expectedTaskParams, 'binds local-date task range and UTC timed-show boundaries');
$check(str_contains($authorizedPdo->queries[0]['sql'], "state <> 'canceled'") && str_contains($authorizedPdo->queries[0]['sql'], 'show_start_utc < :end_utc') && str_contains($authorizedPdo->queries[0]['sql'], 'show_end_utc > :start_utc') && str_contains($authorizedPdo->queries[1]['sql'], 'is_template = 0') && str_contains($authorizedPdo->queries[1]['sql'], 'due_date IS NOT NULL'), 'queries select timed range overlaps and exclude canceled shows, templates, and undated tasks');
$emptyPdo = new DashboardCalendarTestPDO();
$check(fetchDashboardCalendarEvents($emptyPdo, [['id' => 7, 'name' => 'Brass']], 7, ['2027-05-01', '2027-06-01']) === [], 'returns an empty event list for a valid team with no dated entries');
$failingPdo = new DashboardCalendarTestPDO();
$failingPdo->throwOnPrepare = true;
$failedFeed = buildDashboardCalendarFeedResponse($failingPdo, [['id' => 7, 'name' => 'Brass']], 7, ['2027-05-01', '2027-06-01']);
$check($failedFeed === ['status' => 500, 'body' => ['error' => 'Failed to load calendar events.']], 'converts database exceptions into a generic feed error without leaking details');

$dashboardController = (string) file_get_contents(__DIR__ . '/../app/controllers/dashboard/index.php');
$eventsController = (string) file_get_contents(__DIR__ . '/../app/controllers/dashboard/calendar-events.php');
$calendarHelpers = (string) file_get_contents(__DIR__ . '/../app/models/dashboard/calendar_helpers.php');
$subscriptionControllerPath = __DIR__ . '/../app/controllers/dashboard/calendar-subscription.php';
$subscriptionController = is_file($subscriptionControllerPath) ? (string) file_get_contents($subscriptionControllerPath) : '';
$renderDashboard = static function (
    array $teams,
    string $error = '',
    array $emails = [],
    string $emailError = '',
    array $subscriptionTeamIds = []
): array {
    $calendarTeams = $teams;
    $calendarError = $error;
    $unreadEmails = $emails;
    $unreadEmailsError = $emailError;
    $calendarSubscriptionTeamIds = $subscriptionTeamIds;
    $currentUser = ['display_name' => 'Calendar Test', 'username' => 'calendar-test'];
    ob_start();
    require __DIR__ . '/../app/views/dashboard/index.php';
    return [(string) ob_get_clean(), $GLOBALS['dashboardCalendarPageOptions'] ?? []];
};
$singleTeamDashboard = $renderDashboard([['id' => 7, 'name' => 'Brass']]);
$subscriptionStart = strpos($singleTeamDashboard[0], 'data-calendar-subscription');
$calendarStart = strpos($singleTeamDashboard[0], 'data-dashboard-calendar');
$check($subscriptionStart !== false && $calendarStart !== false && $subscriptionStart > $calendarStart, 'subscription controls render below the dashboard calendar');
$check(str_contains($singleTeamDashboard[0], 'name="team_id" value="7"') && !str_contains($singleTeamDashboard[0], 'data-subscription-team-select'), 'single-team user gets that team selected automatically');
$check(str_contains($singleTeamDashboard[0], 'Thunderbird') && str_contains($singleTeamDashboard[0], 'data-subscription-copy') && str_contains($singleTeamDashboard[0], 'data-subscription-revoke'), 'controls explain Thunderbird, copy URLs and allow revocation');
$check(!str_contains($singleTeamDashboard[0], 'https://booking.example/base/app/controllers/calendar/feed.php?token='), 'dashboard reload does not reveal a previously generated token');
$check(str_contains(implode(' ', $singleTeamDashboard[1]['extraScripts'] ?? []), 'calendar-subscription.js'), 'dashboard loads external subscription-control TypeScript output');
$activeSubscriptionDashboard = $renderDashboard([['id' => 7, 'name' => 'Brass']], '', [], '', [7]);
$check(str_contains($activeSubscriptionDashboard[0], 'data-subscription-team-status data-team-id="7" data-active="true"'), 'dashboard exposes active subscription status without exposing its token');
$check(str_contains($subscriptionController, 'verifyCsrfToken') && str_contains($subscriptionController, 'processCalendarSubscriptionAction'), 'subscription controller requires CSRF and delegates membership-checked actions');
$check(str_contains($dashboardController, 'fetchCalendarSubscriptionTeamIds'), 'dashboard loads subscription status without the secret URL');
$check(str_contains($dashboardController, 'fetchUserTeams'), 'dashboard loads only teams the current user belongs to');
$check(str_contains($dashboardController, 'fetchAccessibleMailboxes') && str_contains($dashboardController, 'fetchDashboardUnreadEmails'), 'dashboard loads unread messages only from accessible mailboxes');
$check(str_contains($singleTeamDashboard[0], 'data-calendar-events-url') && str_contains(implode(' ', $singleTeamDashboard[1]['extraScripts'] ?? []), 'fullcalendar@7.1.4'), 'dashboard renders the calendar shell and pinned FullCalendar scripts');
$check(!str_contains($singleTeamDashboard[0], 'data-calendar-team-toggle') && str_contains($singleTeamDashboard[0], 'data-calendar-team'), 'single-team view has no team toggle control');
$check(str_contains($singleTeamDashboard[0], 'data-calendar-dialog') && str_contains($singleTeamDashboard[0], 'data-calendar-dialog-link'), 'dashboard renders the event preview dialog and detail link');
$dateTimezone = date_default_timezone_get();
date_default_timezone_set('America/Los_Angeles');
$emailDashboard = $renderDashboard(
    [['id' => 7, 'name' => 'Brass']],
    '',
    [
        [
            'id' => 42,
            'mailbox_id' => 7,
            'mailbox_label' => 'Brass & <Team>',
            'mailbox_initial' => 'Å',
            'from_email' => 'info<sender@example.com',
            'subject' => '<script>alert(1)</script>',
            'received_at' => '2026-12-12 15:43:00',
            'received_at_epoch' => 1797118980,
            'created_at' => '2026-12-12 15:43:00',
            'created_at_epoch' => 1797118980,
        ],
        [
            'id' => 43,
            'mailbox_id' => 7,
            'mailbox_label' => 'Brass & <Team>',
            'mailbox_initial' => 'Å',
            'from_email' => 'team@example.com',
            'subject' => '',
            'received_at' => null,
            'received_at_epoch' => null,
            'created_at' => '2026-12-11 09:00:00',
            'created_at_epoch' => 1797008400,
        ],
    ]
);
date_default_timezone_set($dateTimezone);
$calendarColumnPosition = strpos($emailDashboard[0], 'data-calendar-column');
$emailCardPosition = strpos($emailDashboard[0], 'data-unread-email-card');
$check($calendarColumnPosition !== false && $emailCardPosition !== false && $calendarColumnPosition < $emailCardPosition, 'renders calendar and unread email card in left-to-right columns');
$check(str_contains($emailDashboard[0], 'columns') && str_contains($emailDashboard[0], 'is-full-mobile is-half-tablet'), 'uses responsive Bulma half-width columns that stack on mobile');
$mailHeaders = ['Mailbox', 'Sender', 'Subject', 'Date'];
$mailHeaderPositions = array_map(static function (string $header) use ($emailDashboard): int|false {
    if (preg_match('/<th>\s*' . preg_quote($header, '/') . '\s*<\/th>/', $emailDashboard[0], $matches, PREG_OFFSET_CAPTURE) !== 1) {
        return false;
    }
    return $matches[0][1];
}, $mailHeaders);
$check(count($mailHeaderPositions) === 4 && !in_array(false, $mailHeaderPositions, true) && $mailHeaderPositions[0] < $mailHeaderPositions[1] && $mailHeaderPositions[1] < $mailHeaderPositions[2] && $mailHeaderPositions[2] < $mailHeaderPositions[3], 'renders mailbox, sender, subject, and date columns in order');
$check(str_contains($emailDashboard[0], 'datetime="2026-12-12T23:43:00+00:00"') && str_contains($emailDashboard[0], 'data-dashboard-email-date'), 'renders the preserved received instant as browser-localizable UTC');
$check(str_contains($emailDashboard[0], 'datetime="2026-12-11T17:00:00+00:00"'), 'uses the database timestamp instant when received date is absent');
$check(str_contains($emailDashboard[0], 'Brass &amp; &lt;Team&gt;') && str_contains($emailDashboard[0], 'role="img" aria-label="Brass &amp; &lt;Team&gt;"') && str_contains($emailDashboard[0], '>Å<'), 'escapes the mailbox label and exposes it accessibly beside its complete UTF-8 initial');
$check(str_contains($emailDashboard[0], 'info&lt;sender@example.com') && str_contains($emailDashboard[0], '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($emailDashboard[0], '<script>alert(1)</script>'), 'renders sender and subject as escaped text');
$check(str_contains($emailDashboard[0], 'No subject'), 'uses a readable fallback for a missing subject');
$mailLink = BASE_PATH . '/app/controllers/communication/index.php?tab=email&amp;mailbox_id=7&amp;folder=inbox&amp;message_id=42';
$check(str_contains($emailDashboard[0], 'data-row-link="' . $mailLink . '"') && str_contains($emailDashboard[0], 'href="' . $mailLink . '"'), 'links message rows to their inbox mailbox and message in the mail view');
$check(str_contains($emailDashboard[0], 'dashboard-unread-email-table') && in_array(BASE_PATH . '/app/public/css/dashboard-unread-emails.css', $emailDashboard[1]['extraStyles'] ?? [], true), 'scopes the unread table and loads its overflow stylesheet');
$check(str_contains(implode(' ', $emailDashboard[1]['extraScripts'] ?? []), '/app/public/js/list-panel.js') && str_contains(implode(' ', $emailDashboard[1]['extraScripts'] ?? []), '/app/public/js/dashboard-email.js'), 'loads row navigation and local date formatting independently of calendar availability');
$multipleTeamDashboard = $renderDashboard([['id' => 7, 'name' => 'Brass <One>'], ['id' => 8, 'name' => 'Strings']]);
$check(substr_count($multipleTeamDashboard[0], 'data-calendar-team-toggle') === 2, 'multiple-team view renders one toggle per team');
$check(str_contains($multipleTeamDashboard[0], 'data-subscription-team-select') && str_contains($multipleTeamDashboard[0], 'value="7"') && str_contains($multipleTeamDashboard[0], 'value="8"'), 'multiple-team subscription requires choosing one team');
$check(str_contains($multipleTeamDashboard[0], 'Brass &lt;One&gt;'), 'team labels and attributes are HTML escaped');
$emptyDashboard = $renderDashboard([]);
$check(!str_contains($emptyDashboard[0], 'data-dashboard-calendar') && str_contains($emptyDashboard[0], 'Join a team') && str_contains($emptyDashboard[0], 'data-unread-email-card'), 'zero-team dashboard preserves the calendar empty state and unread mail card');
$check(!str_contains(implode(' ', $emptyDashboard[1]['extraScripts'] ?? []), 'fullcalendar@') && !in_array(BASE_PATH . '/app/public/css/dashboard-calendar.css', $emptyDashboard[1]['extraStyles'] ?? [], true), 'dashboard does not load calendar assets when there are no teams');
$check(str_contains($emptyDashboard[0], 'No unread emails.'), 'shows a useful empty state for unread email');
$errorDashboard = $renderDashboard([], 'Unable to load your teams for the calendar.');
$check(str_contains($errorDashboard[0], 'role="alert"') && str_contains($errorDashboard[0], 'Unable to load your teams') && str_contains($errorDashboard[0], 'data-unread-email-card'), 'calendar error remains visible without suppressing the unread mail card');
$mailErrorDashboard = $renderDashboard([['id' => 7, 'name' => 'Brass']], '', [], 'Unable to load unread emails.');
$check(str_contains($mailErrorDashboard[0], 'Unable to load unread emails.') && str_contains($mailErrorDashboard[0], 'data-calendar-events-url') && str_contains(implode(' ', $mailErrorDashboard[1]['extraScripts'] ?? []), 'fullcalendar@7.1.4'), 'mail error does not suppress calendar markup or assets');
$check(str_contains($eventsController, 'fetchUserTeams') && str_contains($eventsController, 'buildDashboardCalendarFeedResponse'), 'event feed applies the current user membership before event queries');
$check(str_contains($calendarHelpers, 'assertTeamShowDatetimeMigrationComplete'), 'dashboard feed refuses to render shows before the datetime backfill completes');

if ($failures > 0) {
    echo "{$failures} dashboard calendar test(s) failed\n";
    exit(1);
}
echo "All dashboard calendar tests passed\n";
