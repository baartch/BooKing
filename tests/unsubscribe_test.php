<?php

require_once __DIR__ . '/../app/models/communication/mail_fetch_helpers.php';

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};

$check(
    extractUnsubscribeInfo('') === ['http' => null, 'mailto' => null, 'oneClick' => false],
    'empty headers have no unsubscribe info'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe: <https://ml.example.com/u?x=1>') === ['http' => 'https://ml.example.com/u?x=1', 'mailto' => null, 'oneClick' => false],
    'extracts an https unsubscribe URL'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe: <mailto:leave@example.com?subject=bye>') === ['http' => null, 'mailto' => 'mailto:leave@example.com?subject=bye', 'oneClick' => false],
    'extracts a mailto unsubscribe URI'
);
$check(
    extractUnsubscribeInfo("List-Unsubscribe: <https://a.example.com>, <mailto:b@example.com>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click") === ['http' => 'https://a.example.com', 'mailto' => 'mailto:b@example.com', 'oneClick' => true],
    'extracts mixed actions and RFC 8058 one-click flag'
);
$check(
    extractUnsubscribeInfo("List-Unsubscribe:\r\n <https://folded.example.com/x>")['http'] === 'https://folded.example.com/x',
    'unfolds a continued List-Unsubscribe header'
);
$repeated = extractUnsubscribeInfo("List-Unsubscribe: <mailto:one@example.com>\r\nList-Unsubscribe: <https://two.example.com>");
$check(
    $repeated['http'] === 'https://two.example.com' && $repeated['mailto'] === 'mailto:one@example.com',
    'collects repeated List-Unsubscribe headers'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe: <mailto:c@example.com> (List)')['mailto'] === 'mailto:c@example.com',
    'strips RFC comments from values'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe-Post: list-unsubscribe=one-click')['oneClick'] === true,
    'matches one-click post value case insensitively'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe-Post: List-Unsubscribe=Two-Click')['oneClick'] === false,
    'rejects a non-one-click post value'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe: <http://plain.example.com>') === ['http' => null, 'mailto' => null, 'oneClick' => false],
    'ignores non-https and non-mailto URI schemes'
);
$check(
    parseMailtoUnsubscribe('mailto:leave@example.com?subject=Unsubscribe%20List&body=Please%20remove') === ['to' => 'leave@example.com', 'subject' => 'Unsubscribe List', 'body' => 'Please remove'],
    'parses mailto address and decoded subject/body'
);
$check(
    parseMailtoUnsubscribe('mailto:x@y.example') === ['to' => 'x@y.example', 'subject' => '', 'body' => ''],
    'parses mailto URI without query parameters'
);

$check(
    parseMailtoUnsubscribe('mailto:list+unsub-abc@example.com?Subject=Leave+Now&Body=Please+remove') === ['to' => 'list+unsub-abc@example.com', 'subject' => 'Leave+Now', 'body' => 'Please+remove'],
    'preserves literal plus signs and accepts case-insensitive mailto query keys'
);
$check(
    parseMailtoUnsubscribe('mailto:x@y.example?Subject[]=bad&Body[]=bad') === ['to' => 'x@y.example', 'subject' => '', 'body' => ''],
    'ignores non-scalar mailto query parameters'
);
$check(
    extractUnsubscribeInfo('List-Unsubscribe: <https://x.example/u?t=a(1)b>')['http'] === 'https://x.example/u?t=a(1)b',
    'preserves parentheses inside an unsubscribe URI'
);
$check(
    extractUnsubscribeInfo("List-Unsubscribe: <https://list.example.com/u?token=abc\r\n def>")['http'] === 'https://list.example.com/u?token=abcdef',
    'removes folding whitespace inside bracketed unsubscribe URIs'
);

$invalidHeaderBytes = "X-Test: café \xFF content\r\n";
$normalizedHeaderBytes = normalizeFetchedRawHeaders($invalidHeaderBytes);
$check(
    is_string($normalizedHeaderBytes)
        && preg_match('//u', $normalizedHeaderBytes) === 1
        && str_contains($normalizedHeaderBytes, 'café')
        && str_contains($normalizedHeaderBytes, 'content')
        && !str_contains($normalizedHeaderBytes, "\xFF"),
    'scrubs invalid byte sequences while preserving valid UTF-8 for database storage'
);
$check(
    normalizeFetchedRawHeaders(null) === null && normalizeFetchedRawHeaders('') === null,
    'maps missing and empty fetched headers to NULL'
);

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All unsubscribe parsing tests passed\n";
