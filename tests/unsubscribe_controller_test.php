<?php

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};

$controllerPath = __DIR__ . '/../app/controllers/email/unsubscribe.php';
$controller = is_file($controllerPath) ? (string) file_get_contents($controllerPath) : '';
$viewData = (string) file_get_contents(__DIR__ . '/../app/controllers/email/view_data.php');

$requiredFiles = [
    'auth/check.php',
    'core/database.php',
    'communication/email_helpers.php',
    'communication/unsubscribe_helpers.php',
    'core/form_helpers.php'
];
foreach ($requiredFiles as $requiredFile) {
    $check(str_contains($controller, $requiredFile), 'controller loads ' . $requiredFile);
}
$check(
    str_contains($controller, '$_SERVER[\'REQUEST_METHOD\'] !== \'POST\'')
        && str_contains($controller, 'http_response_code(405)'),
    'controller rejects non-POST requests'
);
$methodGuardPosition = strpos($controller, '$_SERVER[\'REQUEST_METHOD\'] !== \'POST\'');
$csrfPosition = strpos($controller, 'verifyCsrfToken();');
$userProcessingPosition = strpos($controller, '$userId =');
$check(
    $methodGuardPosition !== false && $csrfPosition !== false && $userProcessingPosition !== false
        && $methodGuardPosition < $csrfPosition && $csrfPosition < $userProcessingPosition,
    'controller verifies CSRF before processing'
);

$postFields = ['email_id', 'mailbox_id', 'folder', 'sort', 'filter', 'page'];
foreach ($postFields as $field) {
    $check(str_contains($controller, '$_POST[\'' . $field . '\']'), 'controller reads POST ' . $field);
}

$accessPosition = strpos($controller, 'ensureMailboxAccess(');
$messagePosition = strpos($controller, 'fetchEmailMessageForMailbox(');
$sendPosition = strpos($controller, 'sendOneClickUnsubscribeRequest(');
$check(
    $accessPosition !== false && $messagePosition !== false && $sendPosition !== false
        && $accessPosition < $messagePosition && $messagePosition < $sendPosition,
    'checks mailbox and message access before sending one-click request'
);
$check(
    str_contains($controller, 'extractUnsubscribeInfo((string) ($message[\'raw_headers\'] ?? \'\'))')
        && str_contains($controller, 'empty($info[\'oneClick\'])')
        && str_contains($controller, 'empty($info[\'http\'])'),
    'requires a one-click HTTPS unsubscribe action from stored raw headers'
);
$check(
    str_contains($controller, '\'message_id\' => $emailId')
        && str_contains($controller, "BASE_PATH . '/app/controllers/communication/index.php?'")
        && str_contains($controller, 'http_build_query($redirectParams)'),
    'redirects back to the message with the standard view params'
);
$check(
    str_contains($controller, 'if ($mailboxId <= 0 || $emailId <= 0)')
        && str_contains($controller, 'if (!$mailbox)')
        && str_contains($controller, 'if (!$message)')
        && substr_count($controller, '$redirectWithNotice(\'unsubscribe_failed\')') >= 6,
    'redirects every validation, access, missing-action, send and exception failure with failure notice'
);
$targetPosition = strpos($controller, 'extractUnsubscribeTarget($info[\'http\'])');
$hostPosition = strpos($controller, '$host = $target[\'host\'];');
$sessionClosePosition = strpos($controller, 'session_write_close();');
$logCalls = [];
preg_match_all('/logAction\\s*\\((.*?)\\);/s', $controller, $logMatches);
$logCalls = implode("\n", $logMatches[1] ?? []);
$check(
    $targetPosition !== false && $hostPosition !== false && $sessionClosePosition !== false
        && $targetPosition < $hostPosition && $hostPosition < $sessionClosePosition
        && $sessionClosePosition < $sendPosition
        && str_contains($controller, 'Email %d unsubscribed via %s')
        && str_contains($controller, 'Email %d unsubscribe via %s failed (status %d, error %s)')
        && !str_contains($logCalls, '$info')
        && !str_contains($logCalls, '$target')
        && !str_contains($logCalls, '$url'),
    'validates host, releases session lock, and logs result without the unsubscribe URL'
);
$check(
    str_contains($controller, "'unsubscribed'") && str_contains($controller, "'unsubscribe_failed'")
        && str_contains($viewData, "Unsubscribe request sent.")
        && str_contains($viewData, "Could not send the unsubscribe request."),
    'maps success and failure notice keys to generic user-facing text'
);

if ($failures > 0) {
    echo "{$failures} unsubscribe controller test(s) failed\n";
    exit(1);
}

echo "All unsubscribe controller tests passed\n";
