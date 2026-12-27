<?php

require_once __DIR__ . '/../app/models/communication/mail_fetch_helpers.php';
$emailAddressHelpers = __DIR__ . '/../app/models/communication/email_address_helpers.php';
if (is_file($emailAddressHelpers)) {
    require_once $emailAddressHelpers;
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};

$check(function_exists('prepareMailtoUnsubscribePrefill'), 'mailto compose prefill helper is available');
$prepare = static function (string $mailto): ?array {
    return function_exists('prepareMailtoUnsubscribePrefill')
        ? prepareMailtoUnsubscribePrefill($mailto)
        : null;
};

$validPrefill = $prepare('mailto:list+tag@example.com?subject=Leave%0D%0ANow&body=Please%0D%0Aremove%20%3Cscript%3E');
$check(
    $validPrefill === [
        'to_emails' => 'list+tag@example.com',
        'subject' => 'Leave Now',
        'body' => "Please<br />\nremove &lt;script&gt;"
    ],
    'validates the path recipient, strips subject line breaks, and escapes body HTML'
);
$check(
    $prepare('mailto:?to=attacker@example.com&subject=Leave') === null,
    'does not infer recipient from a to query parameter'
);
$check(
    $prepare('mailto:bad%0D%0ACc%3Aevil@example.com?subject=Leave') === null,
    'rejects CR/LF in the decoded path recipient'
);
$specialListAddress = 'leave-bob=example.com@lists.example.net';
$specialListPrefill = $prepare('mailto:' . $specialListAddress);
$check(
    $specialListPrefill !== null
        && $specialListPrefill['to_emails'] === $specialListAddress
        && function_exists('normalizeEmailList')
        && normalizeEmailList($specialListPrefill['to_emails']) === $specialListAddress,
    'preserves list addresses containing equals through email normalization'
);
$check(
    $prepare('mailto:%22ops%2Cteam%22@example.com') === null,
    'rejects quoted local parts that email normalization could split'
);
$check(
    $prepare('mailto:not-an-email?subject=Leave') === null,
    'rejects a malformed path recipient'
);
$check(
    $prepare('https://list.example.com/unsubscribe') === null,
    'rejects non-mailto unsubscribe values'
);

$viewData = (string) file_get_contents(__DIR__ . '/../app/controllers/email/view_data.php');
$check(
    str_contains($viewData, '$unsubscribePrefillId')
        && str_contains($viewData, '$_GET[\'unsubscribe\']'),
    'reads the unsubscribe message ID from GET'
);
$check(
    str_contains($viewData, 'fetchEmailMessageForMailbox(')
        && str_contains($viewData, 'extractUnsubscribeInfo((string) ($prefillMessage[\'raw_headers\'] ?? \'\'))')
        && str_contains($viewData, 'prepareMailtoUnsubscribePrefill($info[\'mailto\'])'),
    'loads the authorized message and prepares its stored mailto action'
);
$check(
    str_contains($viewData, 'No unsubscribe mail address found.')
        && str_contains($viewData, 'Failed to prepare the unsubscribe mail.')
        && str_contains($viewData, 'email_unsubscribe_prefill_error'),
    'reports missing recipients and catches/logs prefill failures'
);

if ($failures > 0) {
    echo "{$failures} unsubscribe mailto prefill test(s) failed\n";
    exit(1);
}

echo "All unsubscribe mailto prefill tests passed\n";
