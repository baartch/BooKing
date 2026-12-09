<?php
require_once __DIR__ . '/../../models/core/database.php';
require_once __DIR__ . '/../../models/core/security_headers.php';
require_once __DIR__ . '/../../models/calendar/subscriptions.php';
require_once __DIR__ . '/../../models/calendar/feed.php';
require_once __DIR__ . '/../../models/calendar/ical.php';

setApiSecurityHeaders();
setNoCacheHeaders();
header('X-Robots-Tag: noindex, nofollow');

$respondNotFound = static function (): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Calendar not found.\n";
    exit;
};

$token = $_GET['token'] ?? null;
if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token) || !isSecureConnection()) {
    $respondNotFound();
}

try {
    $pdo = getDatabaseConnection();
    $subscription = resolveCalendarSubscription($pdo, $token);
    if ($subscription === null) {
        $respondNotFound();
    }

    $teamStmt = $pdo->prepare('SELECT name FROM teams WHERE id = :team_id LIMIT 1');
    $teamStmt->execute([':team_id' => $subscription['teamId']]);
    $teamName = (string) ($teamStmt->fetchColumn() ?: 'Team calendar');
    $items = fetchTeamCalendarItems($pdo, $subscription['teamId'], new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $namespace = getCalendarUidNamespace($pdo);
    $baseUrl = getCalendarCanonicalBaseUrl();
    $body = renderTeamICalendar($items, $teamName, $namespace, $baseUrl);

    http_response_code(200);
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="team-calendar.ics"');
    echo $body;
} catch (Throwable) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Calendar feed unavailable.\n";
}
