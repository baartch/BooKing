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
$check(str_contains($controller, 'verifyCsrfToken();'), 'controller verifies CSRF before processing');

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
    str_contains($controller, 'parse_url($info[\'http\'], PHP_URL_HOST)')
        && str_contains($controller, 'Email %d unsubscribed via %s')
        && str_contains($controller, 'Email %d unsubscribe via %s failed (status %d, error %s)'),
    'logs target host and result details without logging the unsubscribe URL'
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
