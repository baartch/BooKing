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
$hasFailureRedirectForGuard = static function (string $condition) use ($controller): bool {
    $failureCall = '$redirectWithNotice(\'unsubscribe_failed\');';
    $pattern = '/' . preg_quote($condition, '/') . '\\s*\\{\\s*' . preg_quote($failureCall, '/') . '\\s*\\}/s';
    return preg_match($pattern, $controller) === 1;
};
$failureGuards = [
    'if ($mailboxId <= 0 || $emailId <= 0)',
    'if (!$mailbox)',
    'if (!$message)',
    'if (empty($info[\'oneClick\']) || empty($info[\'http\']))',
    'if ($target === null)'
];
foreach ($failureGuards as $guard) {
    $check($hasFailureRedirectForGuard($guard), 'guard redirects on failure: ' . $guard);
}
$failureNoticeCall = '$redirectWithNotice(\'unsubscribe_failed\')';
$errorLogPosition = strpos($controller, "'email_unsubscribe_error'");
$catchPosition = $errorLogPosition === false
    ? false
    : strpos($controller, 'catch (Throwable $error)', $errorLogPosition);
$sendFailureRegion = ($errorLogPosition === false || $catchPosition === false)
    ? ''
    : substr($controller, $errorLogPosition, $catchPosition - $errorLogPosition);
$sendFailureRedirectPosition = strpos($sendFailureRegion, $failureNoticeCall);
$check($sendFailureRedirectPosition !== false, 'send-failure log is followed by its failure redirect before catch');
$catchBlock = $catchPosition === false ? '' : substr($controller, $catchPosition);
$catchRedirectPosition = strpos($catchBlock, $failureNoticeCall);
$catchLogCalls = [];
preg_match_all('/logAction\\s*\\((.*?)\\);/s', $catchBlock, $catchLogMatches);
$catchLogCalls = implode("\\n", $catchLogMatches[1] ?? []);
preg_match_all('/\\$[A-Za-z_][A-Za-z0-9_]*/', $catchLogCalls, $catchLoggedVariables);
$unexpectedCatchLogVariables = array_diff(array_unique($catchLoggedVariables[0] ?? []), ['$userId', '$emailId']);
$check(
    $catchRedirectPosition !== false && $unexpectedCatchLogVariables === [],
    'exception path redirects and does not log the Throwable message'
);

$redirectClosureStart = strpos($controller, '$redirectWithNotice = static function');
$redirectClosureEnd = $redirectClosureStart === false ? false : strpos($controller, "\n};", $redirectClosureStart);
$redirectClosure = ($redirectClosureStart === false || $redirectClosureEnd === false)
    ? ''
    : substr($controller, $redirectClosureStart, $redirectClosureEnd - $redirectClosureStart);
$redirectHeaderPosition = strpos($redirectClosure, 'header(');
$redirectExitPosition = strpos($redirectClosure, 'exit;');
$check(
    $redirectHeaderPosition !== false && $redirectExitPosition !== false
        && $redirectHeaderPosition < $redirectExitPosition,
    'redirect closure sends Location and exits before guarded processing can continue'
);
$targetPosition = strpos($controller, 'extractUnsubscribeTarget($info[\'http\'])');
$hostPosition = strpos($controller, '$host = $target[\'host\'];');
$sessionClosePosition = strpos($controller, 'session_write_close();');
$logCalls = [];
preg_match_all('/logAction\\s*\\((.*?)\\);/s', $controller, $logMatches);
$logCalls = implode("\n", $logMatches[1] ?? []);
preg_match_all('/\\$[A-Za-z_][A-Za-z0-9_]*/', $logCalls, $loggedVariables);
$allowedLogVariables = ['$userId', '$emailId', '$host', '$status', '$error'];
$unexpectedLogVariables = array_diff(array_unique($loggedVariables[0] ?? []), $allowedLogVariables);
$check(
    $targetPosition !== false && $hostPosition !== false && $sessionClosePosition !== false
        && $targetPosition < $hostPosition && $hostPosition < $sessionClosePosition
        && $sessionClosePosition < $sendPosition
        && str_contains($controller, 'Email %d unsubscribed via %s')
        && str_contains($controller, 'Email %d unsubscribe via %s failed (status %d, error %s)')
        && $unexpectedLogVariables === [],
    'validates host, releases session lock, and restricts logged values'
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
