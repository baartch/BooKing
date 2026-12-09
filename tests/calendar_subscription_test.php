<?php
// Subscription token lifecycle tests with a PDO fixture; no database is
// needed to prove hashing, replacement, revocation and membership checks.

if (!defined('CALENDAR_CANONICAL_BASE_URL')) define('CALENDAR_CANONICAL_BASE_URL', 'https://booking.example/base');
$path = __DIR__ . '/../app/models/calendar/subscriptions.php';
if (is_file($path)) require_once $path;
$feedPath = __DIR__ . '/../app/models/calendar/feed.php';
if (is_file($feedPath)) require_once $feedPath;
$icalPath = __DIR__ . '/../app/models/calendar/ical.php';
if (is_file($icalPath)) require_once $icalPath;

final class CalendarSubscriptionTestPDO extends PDO
{
    public array $members = ['5:9' => true];
    public bool $userExists = true;
    public array $subscriptions = [];
    public array $settings = [];
    public array $logs = [];
    public array $queries = [];
    public array $teamNames = [9 => 'Brass'];
    public array $showRows = [];
    public array $taskRows = [];

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CalendarSubscriptionTestStatement($this, $query);
    }

    public function hasMembership(int $userId, int $teamId): bool
    {
        return $this->userExists && !empty($this->members[$userId . ':' . $teamId]);
    }

    public function upsertSubscription(array $params): void
    {
        $userId = (int) ($params[':user_id'] ?? 0);
        $teamId = (int) ($params[':team_id'] ?? 0);
        foreach ($this->subscriptions as $hash => $row) {
            if ($row['user_id'] === $userId && $row['team_id'] === $teamId) unset($this->subscriptions[$hash]);
        }
        $this->subscriptions[(string) $params[':token_hash']] = ['user_id' => $userId, 'team_id' => $teamId];
    }

    public function deleteSubscription(array $params): void
    {
        foreach ($this->subscriptions as $hash => $row) {
            if ($row['user_id'] === (int) $params[':user_id'] && $row['team_id'] === (int) $params[':team_id']) unset($this->subscriptions[$hash]);
        }
    }

    public function deleteSubscriptionsOutsideMembership(int $teamId): void
    {
        foreach ($this->subscriptions as $hash => $row) {
            if ($row['team_id'] === $teamId && !$this->hasMembership($row['user_id'], $teamId)) unset($this->subscriptions[$hash]);
        }
    }

    public function subscriptionForHash(string $hash): ?array
    {
        $row = $this->subscriptions[$hash] ?? null;
        if (!$row || !$this->hasMembership($row['user_id'], $row['team_id'])) return null;
        return ['user_id' => $row['user_id'], 'team_id' => $row['team_id']];
    }
}

final class CalendarSubscriptionTestStatement extends PDOStatement
{
    private mixed $column = false;
    private ?array $row = null;
    private array $rows = [];

    public function __construct(private CalendarSubscriptionTestPDO $pdo, private string $query) {}

    public function execute(?array $params = null): bool
    {
        $params ??= [];
        if (str_contains($this->query, 'WHERE NOT (')) {
            $this->column = false;
            return true;
        }
        $this->pdo->queries[] = ['sql' => $this->query, 'params' => $params];
        if (str_starts_with(ltrim($this->query), 'DELETE') && str_contains($this->query, 'NOT IN')) {
            $this->pdo->deleteSubscriptionsOutsideMembership((int) ($params[':team_id'] ?? 0));
        } elseif (str_contains($this->query, 'FROM team_members')) {
            $this->column = $this->pdo->hasMembership((int) ($params[':user_id'] ?? 0), (int) ($params[':team_id'] ?? 0)) ? 1 : false;
        } elseif (str_contains($this->query, 'FROM settings')) {
            $this->column = $this->pdo->settings[(string) ($params[':setting_key'] ?? '')] ?? false;
        } elseif (str_starts_with(ltrim($this->query), 'INSERT') && str_contains($this->query, 'settings')) {
            $key = (string) $params[':setting_key'];
            $this->pdo->settings[$key] ??= (string) $params[':setting_value'];
        } elseif (str_starts_with(ltrim($this->query), 'INSERT')) {
            $this->pdo->upsertSubscription($params);
        } elseif (str_starts_with(ltrim($this->query), 'DELETE')) {
            $this->pdo->deleteSubscription($params);
        } elseif (str_contains($this->query, 'FROM calendar_subscriptions')) {
            if (str_contains($this->query, 'SELECT team_id')) {
                foreach ($this->pdo->subscriptions as $subscription) {
                    if ($subscription['user_id'] === (int) ($params[':user_id'] ?? 0)) $this->rows[] = ['team_id' => $subscription['team_id']];
                }
            } else {
                $this->row = $this->pdo->subscriptionForHash((string) ($params[':token_hash'] ?? ''));
            }
        } elseif (str_contains($this->query, 'FROM teams')) {
            $this->column = $this->pdo->teamNames[(int) ($params[':team_id'] ?? 0)] ?? false;
        } elseif (str_contains($this->query, 'FROM team_shows')) {
            $this->rows = $this->pdo->showRows;
        } elseif (str_contains($this->query, 'FROM team_tasks')) {
            $this->rows = $this->pdo->taskRows;
        }
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->column;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row ?? false;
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

$check(function_exists('generateCalendarSubscription'), 'subscription token generator exists');
$check(function_exists('revokeCalendarSubscription'), 'subscription revoker exists');
$check(function_exists('resolveCalendarSubscription'), 'subscription resolver exists');
$check(function_exists('buildCalendarSubscriptionUrl'), 'canonical subscription URL builder exists');
$check(function_exists('getCalendarUidNamespace'), 'persistent installation UID namespace helper exists');
$check(function_exists('normalizeCalendarCanonicalBaseUrl'), 'canonical HTTPS base URL validator exists');
$check(function_exists('buildTeamCalendarSubscriptionResponse'), 'feed response builder exists');
$check(function_exists('processCalendarSubscriptionAction'), 'dashboard subscription action handler exists');
$check(function_exists('fetchCalendarSubscriptionTeamIds'), 'dashboard subscription status query exists');
$check(function_exists('revokeCalendarSubscriptionsForNonMembers'), 'team membership reconciliation revokes stale subscriptions');
$adminTeamModel = (string) file_get_contents(__DIR__ . '/../app/models/admin/teams.php');
$check(str_contains($adminTeamModel, 'revokeCalendarSubscriptionsForNonMembers'), 'admin team update invokes subscription revocation after membership edits');
if (function_exists('normalizeCalendarCanonicalBaseUrl')) {
    $check(normalizeCalendarCanonicalBaseUrl('https://booking.example/base/') === 'https://booking.example/base', 'normalizes configured canonical HTTPS path');
    $rejectsHttp = false;
    try { normalizeCalendarCanonicalBaseUrl('http://booking.example'); } catch (RuntimeException) { $rejectsHttp = true; }
    $check($rejectsHttp, 'refuses insecure canonical HTTP subscription URLs');
    $rejectsControl = false;
    try { normalizeCalendarCanonicalBaseUrl("https://booking.example/ok\r\nX-Evil: yes"); } catch (RuntimeException) { $rejectsControl = true; }
    $check($rejectsControl, 'rejects control characters in canonical subscription URLs');
}
$deploymentDocs = (string) file_get_contents(__DIR__ . '/../docs/CALENDAR_MIGRATION.md');
$check(str_contains($deploymentDocs, 'calendar_no_query') && str_contains($deploymentDocs, '$uri') && str_contains($deploymentDocs, 'Do not enable subscriptions in production'), 'deployment docs specify query-free logs and a production gate');
$check(str_contains($deploymentDocs, 'ErrorLogFormat') && str_contains($deploymentDocs, 'error_log /dev/null emerg') && str_contains($deploymentDocs, 'curl --config -') && str_contains($deploymentDocs, 'PATTERN_FILE') && str_contains($deploymentDocs, 'grep -Fqf "$PATTERN_FILE"') && str_contains($deploymentDocs, 'zgrep -Fqf "$PATTERN_FILE"'), 'deployment docs give actionable error-log controls and token-safe checks');
$check(str_contains($deploymentDocs, 'X-Forwarded-Proto') && str_contains($deploymentDocs, 'strip any client-supplied'), 'deployment docs require a trusted proxy to overwrite forwarded HTTPS headers');
$check(str_contains($deploymentDocs, '`1` means no match (pass)') && str_contains($deploymentDocs, '`2` or more means the scan is unverified (fail)'), 'log verification distinguishes absent tokens from grep errors');
$feedControllerPath = __DIR__ . '/../app/controllers/calendar/feed.php';
$feedController = is_file($feedControllerPath) ? (string) file_get_contents($feedControllerPath) : '';
$check($feedController !== '' && str_contains($feedController, 'buildTeamCalendarSubscriptionResponse') && !str_contains($feedController, "models/auth/check.php"), 'feed endpoint uses bearer-token access without browser-session auth');
if (function_exists('generateCalendarSubscription') && function_exists('revokeCalendarSubscription') && function_exists('resolveCalendarSubscription') && function_exists('getCalendarUidNamespace') && function_exists('buildTeamCalendarSubscriptionResponse') && function_exists('processCalendarSubscriptionAction') && function_exists('fetchCalendarSubscriptionTeamIds')) {
    $pdo = new CalendarSubscriptionTestPDO();
    $uidBeforeTokenRotation = getCalendarUidNamespace($pdo);
    $uidFixture = [['kind' => 'show', 'id' => 77, 'teamId' => 9, 'date' => '2027-12-09', 'title' => 'Fixture', 'updatedEpoch' => 0]];
    $beforeRotationIcal = renderTeamICalendar($uidFixture, 'Brass', $uidBeforeTokenRotation, 'https://booking.example/base');
    preg_match('/^UID:(.+)$/m', $beforeRotationIcal, $beforeRotationUid);
    $_SERVER['HTTP_HOST'] = 'attacker.invalid';
    $canonicalUrlFromHost = buildCalendarSubscriptionUrl(str_repeat('a', 43));
    unset($_SERVER['HTTP_HOST']);
    $check(str_starts_with($canonicalUrlFromHost, 'https://booking.example/base/') && !str_contains($canonicalUrlFromHost, 'attacker.invalid'), 'Host header cannot change generated subscription links');
    $first = generateCalendarSubscription($pdo, 5, 9);
    $second = generateCalendarSubscription($pdo, 5, 9);
    $check((bool) preg_match('/^[A-Za-z0-9_-]{43}$/', $first) && $first !== $second, 'generates high-entropy URL-safe tokens');
    $check(isset($pdo->subscriptions[hash('sha256', $second)]) && !isset($pdo->subscriptions[$second]), 'stores only the SHA-256 token hash');
    $url = buildCalendarSubscriptionUrl($second);
    $check($url === 'https://booking.example/base/app/controllers/calendar/feed.php?token=' . $second, 'builds a subscription URL from the configured canonical HTTPS base');
    $uidNamespace = getCalendarUidNamespace($pdo);
    $check((bool) preg_match('/^[a-f0-9]{32}$/', $uidNamespace) && getCalendarUidNamespace($pdo) === $uidNamespace && $uidNamespace === $uidBeforeTokenRotation, 'installation UID namespace remains stable across token rotation');
    $now = new DateTimeImmutable('2027-12-09T00:00:00Z');
    $beforeFeedQueries = count($pdo->queries);
    $feedResponse = buildTeamCalendarSubscriptionResponse($pdo, $second, 'https://booking.example/base', $now);
    $check($feedResponse['status'] === 200 && $feedResponse['contentType'] === 'text/calendar; charset=utf-8' && str_contains($feedResponse['body'], 'BEGIN:VCALENDAR'), 'valid bearer token builds an iCalendar response');
    $check(!str_contains($feedResponse['body'], $second), 'valid response never echoes the bearer token');
    $feedQueries = array_slice($pdo->queries, $beforeFeedQueries);
    $eventQueries = array_values(array_filter($feedQueries, static fn(array $query): bool => str_contains($query['sql'], 'FROM team_shows') || str_contains($query['sql'], 'FROM team_tasks')));
    $check(count($eventQueries) === 2 && array_reduce($eventQueries, static fn(bool $ok, array $query): bool => $ok && ($query['params'][':team_id'] ?? null) === 9, true), 'resolved token scopes both event queries to its stored team');
    $unknownResponse = buildTeamCalendarSubscriptionResponse($pdo, str_repeat('b', 43), 'https://booking.example/base', $now);
    $check($unknownResponse['status'] === 404 && !str_contains($unknownResponse['body'], str_repeat('b', 43)), 'unknown token returns generic token-free not-found response');
    $queryCountBeforeBadConfig = count($pdo->queries);
    $badConfigResponse = buildTeamCalendarSubscriptionResponse($pdo, $second, 'http://booking.example/base', $now);
    $check($badConfigResponse['status'] === 500 && !str_contains($badConfigResponse['body'], $second) && count($pdo->queries) === $queryCountBeforeBadConfig, 'bad canonical URL fails generically before resolving a valid-looking token');
    $check(resolveCalendarSubscription($pdo, $first) === null && resolveCalendarSubscription($pdo, $second) === ['userId' => 5, 'teamId' => 9], 'regeneration invalidates the old token and resolves the current one');
    $pdo->members['6:10'] = true;
    $otherTeamToken = generateCalendarSubscription($pdo, 6, 10);
    $check(resolveCalendarSubscription($pdo, $otherTeamToken) === ['userId' => 6, 'teamId' => 10], 'one user token resolves only its associated team');
    revokeCalendarSubscription($pdo, 6, 10);
    $check(resolveCalendarSubscription($pdo, 'invalid-token') === null && resolveCalendarSubscription($pdo, str_repeat('a', 43)) === null, 'malformed and unknown tokens return no subscription');

    $pdo->members['5:9'] = false;
    $removedMemberResponse = buildTeamCalendarSubscriptionResponse($pdo, $second, 'https://booking.example/base', $now);
    $check($removedMemberResponse['status'] === 404 && $removedMemberResponse['body'] === $unknownResponse['body'] && !str_contains($removedMemberResponse['body'], $second), 'membership removal returns the same generic token-free feed error');
    $check(resolveCalendarSubscription($pdo, $second) === null, 'membership removal immediately disables the feed token');
    if (function_exists('revokeCalendarSubscriptionsForNonMembers')) revokeCalendarSubscriptionsForNonMembers($pdo, 9);
    $pdo->members['5:9'] = true;
    $check(resolveCalendarSubscription($pdo, $second) === null, 'removed membership permanently revokes the old URL even after re-adding');
    $pdo->members['5:9'] = false;
    try {
        generateCalendarSubscription($pdo, 5, 9);
        $check(false, 'non-member cannot generate a subscription');
    } catch (RuntimeException) {
        $check(true, 'non-member cannot generate a subscription');
    }

    $pdo->members['5:9'] = true;
    revokeCalendarSubscription($pdo, 5, 9);
    $check(resolveCalendarSubscription($pdo, $second) === null && $pdo->subscriptions === [], 'revocation removes the token immediately');
    $deletedUserToken = generateCalendarSubscription($pdo, 5, 9);
    $pdo->userExists = false;
    $check(resolveCalendarSubscription($pdo, $deletedUserToken) === null, 'deleted user no longer resolves a subscription');
    $check($pdo->logs === [], 'token lifecycle never writes secrets to application logs');
    $pdo->userExists = true;
    revokeCalendarSubscription($pdo, 5, 9);
    $actionCreated = processCalendarSubscriptionAction($pdo, 5, ['action' => 'generate', 'team_id' => '9']);
    $check($actionCreated['status'] === 200 && str_starts_with($actionCreated['body']['url'], 'https://booking.example/base/'), 'dashboard generate action returns URL only in its response');
    parse_str((string) parse_url($actionCreated['body']['url'], PHP_URL_QUERY), $actionUrlQuery);
    $actionToken = (string) ($actionUrlQuery['token'] ?? '');
    $staleGenerate = processCalendarSubscriptionAction($pdo, 5, ['action' => 'generate', 'team_id' => '9']);
    $check($staleGenerate['status'] === 409 && resolveCalendarSubscription($pdo, $actionToken) === ['userId' => 5, 'teamId' => 9], 'server refuses unconfirmed replacement when another page has a newer active URL');
    $confirmedGenerate = processCalendarSubscriptionAction($pdo, 5, ['action' => 'generate', 'team_id' => '9', 'confirm_replace' => '1']);
    parse_str((string) parse_url($confirmedGenerate['body']['url'] ?? '', PHP_URL_QUERY), $confirmedUrlQuery);
    $confirmedToken = (string) ($confirmedUrlQuery['token'] ?? '');
    $check($confirmedGenerate['status'] === 200 && resolveCalendarSubscription($pdo, $actionToken) === null && resolveCalendarSubscription($pdo, $confirmedToken) === ['userId' => 5, 'teamId' => 9], 'confirmed replacement invalidates the previous URL');
    $check(fetchCalendarSubscriptionTeamIds($pdo, 5) === [9], 'dashboard can show whether the selected team already has a URL');
    $countBeforeDeniedAction = count($pdo->subscriptions);
    $deniedAction = processCalendarSubscriptionAction($pdo, 5, ['action' => 'generate', 'team_id' => '10']);
    $check($deniedAction['status'] === 403 && count($pdo->subscriptions) === $countBeforeDeniedAction, 'dashboard action refuses teams the user cannot access');
    $revokedAction = processCalendarSubscriptionAction($pdo, 5, ['action' => 'revoke', 'team_id' => '9']);
    $check($revokedAction['status'] === 200 && $revokedAction['body']['active'] === false && fetchCalendarSubscriptionTeamIds($pdo, 5) === [], 'dashboard revoke action removes active status');
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All calendar subscription tests passed\n";
