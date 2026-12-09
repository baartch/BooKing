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
    // Validate configuration before the token lookup; no DB query is needed to detect this setup error.
    $baseUrl = getCalendarCanonicalBaseUrl();
    $pdo = getDatabaseConnection();
    $response = buildTeamCalendarSubscriptionResponse(
        $pdo,
        $token,
        $baseUrl,
        new DateTimeImmutable('now', new DateTimeZone('UTC'))
    );
    http_response_code($response['status']);
    header('Content-Type: ' . $response['contentType']);
    if ($response['status'] === 200) {
        header('Content-Disposition: inline; filename="team-calendar.ics"');
    }
    echo $response['body'];
} catch (Throwable) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Calendar feed unavailable.\n";
}
