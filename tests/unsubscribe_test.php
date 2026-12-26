<?php

require_once __DIR__ . '/../app/models/communication/mail_fetch_helpers.php';
$unsubscribeHelpersPath = __DIR__ . '/../app/models/communication/unsubscribe_helpers.php';
if (is_file($unsubscribeHelpersPath)) {
    require_once $unsubscribeHelpersPath;
}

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

$ipCases = [
    '93.184.216.34' => true,
    '2606:4700::1111' => true,
    '127.0.0.1' => false,
    '::1' => false,
    '10.0.0.5' => false,
    '172.16.1.1' => false,
    '192.168.1.1' => false,
    '169.254.9.9' => false,
    '0.0.0.1' => false,
    'fe80::1' => false,
    'fc00::1' => false,
    '100.64.0.1' => false,
    '192.0.2.1' => false,
    '198.18.0.1' => false,
    '198.51.100.1' => false,
    '203.0.113.1' => false,
    '224.0.0.1' => false,
    '240.0.0.1' => false,
    '2001:2::1' => false,
    '2001:db8::1' => false,
    '2002:808:808::1' => false,
    '::ffff:127.0.0.1' => false,
    '::7f00:1' => false,
    '::a00:1' => false,
    'fec0::1' => false,
    '5f00::1' => false,
    '4000::1' => false,
    '100:0:0:1::1' => false,
    '::192.0.2.1' => false,
    '::8.8.8.8' => false,
    '::ffff:8.8.8.8' => false,
    '255.255.255.255' => false,
    'not-an-ip' => false
];
foreach ($ipCases as $ip => $expectedAllowed) {
    $check(isAllowedUnsubscribeIp($ip) === $expectedAllowed, 'IP allow/block policy for ' . $ip);
}
$check(
    areUnsubscribeTargetAddressesPublic(['93.184.216.34', '2606:4700::1111']) === true,
    'allows a DNS answer set only when every address is public'
);
$check(
    areUnsubscribeTargetAddressesPublic(['93.184.216.34', '10.0.0.1']) === false
        && areUnsubscribeTargetAddressesPublic([]) === false,
    'rejects a mixed or empty DNS answer set'
);
$check(
    extractUnsubscribeTarget('https://ml.example.com/u?x=1') === ['url' => 'https://ml.example.com/u?x=1', 'host' => 'ml.example.com'],
    'accepts an HTTPS URL on the default port'
);
$check(
    extractUnsubscribeTarget('https://ml.example.com:443/u')['host'] === 'ml.example.com',
    'accepts explicit HTTPS port 443'
);
$check(
    extractUnsubscribeTarget('https://[2606:4700::1111]/u') === ['url' => 'https://[2606:4700::1111]/u', 'host' => '2606:4700::1111'],
    'normalizes an IPv6 URL literal for validation'
);
$check(function_exists('extractUnsubscribeLinkTarget'), 'provides a pure HTTPS link target validator');
$customPortLink = function_exists('extractUnsubscribeLinkTarget')
    ? extractUnsubscribeLinkTarget('https://ml.example.com:8443/u')
    : false;
$check(
    $customPortLink === ['url' => 'https://ml.example.com:8443/u', 'host' => 'ml.example.com'],
    'accepts valid HTTPS unsubscribe links on non-default ports'
);
$ambiguousLinkTarget = function_exists('extractUnsubscribeLinkTarget')
    ? extractUnsubscribeLinkTarget('https://evil.example\\@good.example/')
    : false;
$check($ambiguousLinkTarget === null, 'rejects backslash URL parsing ambiguity for browser links');
$emptyHostLinkTarget = function_exists('extractUnsubscribeLinkTarget')
    ? extractUnsubscribeLinkTarget('https:///host/x')
    : false;
$check($emptyHostLinkTarget === null, 'rejects HTTPS unsubscribe links without a host');
$invalidUnsubscribeUrls = [
    'http://ml.example.com/u',
    'https://ml.example.com:8443/u',
    'https://user@ml.example.com/u',
    'https://ml.example.com\\@127.0.0.1/u',
    'https:///u',
    "https://ml.example.com/u\r\nHost: evil.example"
];
foreach ($invalidUnsubscribeUrls as $url) {
    $check(extractUnsubscribeTarget($url) === null, 'rejects invalid unsubscribe target shape');
}
$privateTargetResult = sendOneClickUnsubscribeRequest('https://127.0.0.1/unsubscribe');
$check(
    $privateTargetResult['ok'] === false
        && $privateTargetResult['status'] === 0
        && str_contains($privateTargetResult['error'], 'private'),
    'rejects private IP target before opening a network connection'
);

$normalStatusPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
fwrite($normalStatusPair[1], "HTTP/1.1 204 No Content\r\n");
$normalStatusLine = readUnsubscribeStatusLine($normalStatusPair[0], microtime(true) + 1.0);
fclose($normalStatusPair[0]);
fclose($normalStatusPair[1]);
$check($normalStatusLine === "HTTP/1.1 204 No Content\r\n", 'reads a complete bounded HTTP status line');

if (function_exists('pcntl_fork')) {
    $slowStatusPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $slowStatusPid = pcntl_fork();
    if ($slowStatusPid === 0) {
        fclose($slowStatusPair[0]);
        $slowStatusText = "HTTP/1.1 200 OK\r\n";
        for ($i = 0; $i < strlen($slowStatusText); $i++) {
            if (@fwrite($slowStatusPair[1], $slowStatusText[$i]) === false) {
                break;
            }
            usleep(30000);
        }
        fclose($slowStatusPair[1]);
        exit(0);
    }
    if ($slowStatusPid > 0) {
        fclose($slowStatusPair[1]);
        $slowReadStarted = microtime(true);
        $slowStatusLine = readUnsubscribeStatusLine($slowStatusPair[0], $slowReadStarted + 0.18);
        $slowReadElapsed = microtime(true) - $slowReadStarted;
        fclose($slowStatusPair[0]);
        pcntl_waitpid($slowStatusPid, $slowStatusStatus);
        $check(
            $slowStatusLine === null && $slowReadElapsed < 0.4,
            'enforces one total deadline against a slow-drip status line'
        );
    } else {
        fclose($slowStatusPair[0]);
        fclose($slowStatusPair[1]);
        $check(false, 'starts a concurrent writer for the slow-drip status-line test');
    }
} else {
    echo "↷ skipped slow-drip deadline test (pcntl unavailable)\n";
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All unsubscribe parsing tests passed\n";
