<?php
require_once __DIR__ . '/../../models/auth/check.php';
require_once __DIR__ . '/../../models/core/database.php';
require_once __DIR__ . '/../../models/core/security_headers.php';
require_once __DIR__ . '/../../models/calendar/subscriptions.php';

setApiSecurityHeaders();
setNoCacheHeaders();

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(405, ['error' => 'Method not allowed.']);
    exit;
}

verifyCsrfToken();

try {
    $pdo = getDatabaseConnection();
    $result = processCalendarSubscriptionAction(
        $pdo,
        (int) ($currentUser['user_id'] ?? 0),
        $_POST
    );
    $respond($result['status'], $result['body']);
} catch (Throwable) {
    $respond(500, ['error' => 'Unable to update calendar subscription.']);
}
