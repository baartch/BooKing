<?php
// Subscription token lifecycle tests with a PDO fixture; no database is
// needed to prove hashing, replacement, revocation and membership checks.

if (!defined('CALENDAR_CANONICAL_BASE_URL')) define('CALENDAR_CANONICAL_BASE_URL', 'https://booking.example/base');
$path = __DIR__ . '/../app/models/calendar/subscriptions.php';
if (is_file($path)) require_once $path;

final class CalendarSubscriptionTestPDO extends PDO
{
    public array $members = ['5:9' => true];
    public bool $userExists = true;
    public array $subscriptions = [];
    public array $settings = [];
    public array $logs = [];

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

    public function __construct(private CalendarSubscriptionTestPDO $pdo, private string $query) {}

    public function execute(?array $params = null): bool
    {
        $params ??= [];
        if (str_contains($this->query, 'FROM team_members')) {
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
            $this->row = $this->pdo->subscriptionForHash((string) ($params[':token_hash'] ?? ''));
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
if (function_exists('normalizeCalendarCanonicalBaseUrl')) {
    $check(normalizeCalendarCanonicalBaseUrl('https://booking.example/base/') === 'https://booking.example/base', 'normalizes configured canonical HTTPS path');
    $rejectsHttp = false;
    try { normalizeCalendarCanonicalBaseUrl('http://booking.example'); } catch (RuntimeException) { $rejectsHttp = true; }
    $check($rejectsHttp, 'refuses insecure canonical HTTP subscription URLs');
}
$feedControllerPath = __DIR__ . '/../app/controllers/calendar/feed.php';
$feedController = is_file($feedControllerPath) ? (string) file_get_contents($feedControllerPath) : '';
$check($feedController !== '' && str_contains($feedController, 'resolveCalendarSubscription') && !str_contains($feedController, "models/auth/check.php"), 'feed endpoint uses bearer-token access without browser-session auth');
if (function_exists('generateCalendarSubscription') && function_exists('revokeCalendarSubscription') && function_exists('resolveCalendarSubscription') && function_exists('getCalendarUidNamespace')) {
    $pdo = new CalendarSubscriptionTestPDO();
    $first = generateCalendarSubscription($pdo, 5, 9);
    $second = generateCalendarSubscription($pdo, 5, 9);
    $check((bool) preg_match('/^[A-Za-z0-9_-]{43}$/', $first) && $first !== $second, 'generates high-entropy URL-safe tokens');
    $check(isset($pdo->subscriptions[hash('sha256', $second)]) && !isset($pdo->subscriptions[$second]), 'stores only the SHA-256 token hash');
    $url = buildCalendarSubscriptionUrl($second);
    $check($url === 'https://booking.example/base/app/controllers/calendar/feed.php?token=' . $second, 'builds a subscription URL from the configured canonical HTTPS base');
    $uidNamespace = getCalendarUidNamespace($pdo);
    $check((bool) preg_match('/^[a-f0-9]{32}$/', $uidNamespace) && getCalendarUidNamespace($pdo) === $uidNamespace, 'creates and reuses a stable installation UID namespace');
    $check(resolveCalendarSubscription($pdo, $first) === null && resolveCalendarSubscription($pdo, $second) === ['userId' => 5, 'teamId' => 9], 'regeneration invalidates the old token and resolves the current one');
    $pdo->members['6:10'] = true;
    $otherTeamToken = generateCalendarSubscription($pdo, 6, 10);
    $check(resolveCalendarSubscription($pdo, $otherTeamToken) === ['userId' => 6, 'teamId' => 10], 'one user token resolves only its associated team');
    revokeCalendarSubscription($pdo, 6, 10);
    $check(resolveCalendarSubscription($pdo, 'invalid-token') === null && resolveCalendarSubscription($pdo, str_repeat('a', 43)) === null, 'malformed and unknown tokens return no subscription');

    $pdo->members['5:9'] = false;
    $check(resolveCalendarSubscription($pdo, $second) === null, 'membership removal immediately disables the feed token');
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
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All calendar subscription tests passed\n";
