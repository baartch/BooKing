<?php

define('BASE_PATH', '');
require_once __DIR__ . '/../app/models/communication/mail_fetch_helpers.php';

function getLinkIcons(): array
{
    return [];
}

function formatPlainEmailBodyWithQuotes(string $body): string
{
    return htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
}

function renderCsrfField(): void
{
}

function buildLinkUrl(array $link): string
{
    return '#';
}

function renderUnsubscribeEmailDetail(array $message): string
{
    $selectedMailbox = ['id' => 1];
    $baseEmailUrl = '/base';
    $baseQuery = ['tab' => 'email', 'mailbox_id' => 1];
    $folder = 'inbox';
    $sortKey = 'received_desc';
    $filter = '';
    $page = 1;
    $emailDetailShowActions = true;
    $emailDetailShowLinks = false;
    $emailDetailShowAttachments = false;
    $emailDetailIncludeLinkEditor = false;
    $messageLinks = [];
    $attachments = [];
    $templates = [];
    $composeMode = false;
    ob_start();
    require __DIR__ . '/../app/views/communication/email_detail.php';
    return (string) ob_get_clean();
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};

$baseMessage = ['id' => 1, 'subject' => 'Newsletter', 'from_email' => 'news@example.com', 'body' => 'Hello'];

$oneClickOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => "List-Unsubscribe: <https://ml.example.com/u>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click"
]);
$check(
    str_contains($oneClickOutput, 'action="/app/controllers/email/unsubscribe.php"')
        && str_contains($oneClickOutput, 'data-unsubscribe-form')
        && str_contains($oneClickOutput, 'data-unsubscribe-domain="ml.example.com"')
        && !str_contains($oneClickOutput, 'target="_blank"'),
    'renders one-click unsubscribe as a POST form with validated display domain'
);

$httpsOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => 'List-Unsubscribe: <https://ml.example.com/u>'
]);
$check(
    str_contains($httpsOutput, 'data-unsubscribe-link')
        && str_contains($httpsOutput, 'target="_blank"')
        && str_contains($httpsOutput, 'rel="noopener noreferrer"')
        && !str_contains($httpsOutput, 'unsubscribe.php'),
    'renders plain HTTPS unsubscribe as a safe new-tab link'
);

$ambiguousHttpsOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => 'List-Unsubscribe: <https://evil.example\\@good.example/>'
]);
$check(
    !str_contains($ambiguousHttpsOutput, 'data-unsubscribe-link')
        && !str_contains($ambiguousHttpsOutput, 'data-unsubscribe-domain="good.example"'),
    'does not render an HTTPS link whose browser host could differ from the displayed domain'
);
$emptyHostHttpsOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => 'List-Unsubscribe: <https:///host/x>'
]);
$check(
    !str_contains($emptyHostHttpsOutput, 'data-unsubscribe-link'),
    'does not render an HTTPS unsubscribe link with no host'
);

$mailtoOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => 'List-Unsubscribe: <mailto:leave@example.com>'
]);
$check(
    str_contains($mailtoOutput, 'compose=1')
        && str_contains($mailtoOutput, 'unsubscribe=1')
        && !str_contains($mailtoOutput, 'data-unsubscribe-form')
        && !str_contains($mailtoOutput, 'data-unsubscribe-link'),
    'renders mailto unsubscribe as a compose-prefill link only'
);

$noHeaderOutput = renderUnsubscribeEmailDetail($baseMessage + ['raw_headers' => 'Received: from x']);
$check(
    !str_contains($noHeaderOutput, 'unsubscribe.php')
        && !str_contains($noHeaderOutput, 'data-unsubscribe-form')
        && !str_contains($noHeaderOutput, 'data-unsubscribe-link'),
    'renders no unsubscribe controls when no action header exists'
);
$check(
    str_contains($noHeaderOutput, '<details')
        && str_contains($noHeaderOutput, 'Received: from x'),
    'shows stored raw headers even when they contain no unsubscribe action'
);

$xssOutput = renderUnsubscribeEmailDetail($baseMessage + [
    'raw_headers' => "List-Unsubscribe: <https://ml.example.com>\r\nX-Evil: <script>alert(1)</script>"
]);
$check(
    str_contains($xssOutput, '&lt;script&gt;')
        && !str_contains($xssOutput, '<script>alert(1)</script>'),
    'escapes raw header content in the headers panel'
);

$nullHeadersOutput = renderUnsubscribeEmailDetail($baseMessage);
$check(
    !str_contains($nullHeadersOutput, 'unsubscribe.php')
        && !str_contains($nullHeadersOutput, 'data-unsubscribe-form')
        && !str_contains($nullHeadersOutput, 'data-unsubscribe-link')
        && !str_contains($nullHeadersOutput, '<details')
        && !str_contains($nullHeadersOutput, 'Warning'),
    'handles messages without stored raw headers without controls, panel, or warnings'
);

if ($failures > 0) {
    echo "{$failures} unsubscribe view test(s) failed\n";
    exit(1);
}

echo "All unsubscribe view tests passed\n";
