<?php

const UNSUBSCRIBE_HTTP_TIMEOUT_SECONDS = 10;

function isAllowedUnsubscribeIp(string $ip): bool
{
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
        return false;
    }

    $packedIp = inet_pton($ip);
    if (strlen($packedIp) === 16 && !isUnsubscribeIpInCidr($ip, '2000::/3')) {
        return false;
    }

    $blockedCidrs = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        'ff00::/8',
        '::ffff:0:0/96'
    ];
    foreach ($blockedCidrs as $cidr) {
        if (isUnsubscribeIpInCidr($ip, $cidr)) {
            return false;
        }
    }

    return true;
}

function isUnsubscribeIpInCidr(string $ip, string $cidr): bool
{
    [$network, $prefixText] = explode('/', $cidr, 2);
    $ipBytes = inet_pton($ip);
    $networkBytes = inet_pton($network);
    if ($ipBytes === false || $networkBytes === false || strlen($ipBytes) !== strlen($networkBytes)) {
        return false;
    }

    $prefixBits = (int) $prefixText;
    $maxBits = strlen($ipBytes) * 8;
    if ($prefixBits < 0 || $prefixBits > $maxBits) {
        return false;
    }

    $wholeBytes = intdiv($prefixBits, 8);
    if (substr($ipBytes, 0, $wholeBytes) !== substr($networkBytes, 0, $wholeBytes)) {
        return false;
    }

    $remainingBits = $prefixBits % 8;
    if ($remainingBits === 0) {
        return true;
    }

    $mask = (0xff << (8 - $remainingBits)) & 0xff;
    return (ord($ipBytes[$wholeBytes]) & $mask) === (ord($networkBytes[$wholeBytes]) & $mask);
}

function extractUnsubscribeLinkTarget(string $url): ?array
{
    if ($url === '' || str_contains($url, '\\') || preg_match('/[\\x00-\\x20\\x7f]/', $url) === 1) {
        return null;
    }

    $parts = parse_url($url);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !isset($parts['host'])
        || array_key_exists('user', $parts)
        || array_key_exists('pass', $parts)) {
        return null;
    }

    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === '') {
        return null;
    }

    $port = $parts['port'] ?? null;
    if ($port !== null && ((int) $port < 1 || (int) $port > 65535)) {
        return null;
    }

    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$isIp && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }

    return ['url' => $url, 'host' => $host];
}

function extractUnsubscribeTarget(string $url): ?array
{
    if ($url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
        return null;
    }

    $parts = parse_url($url);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !isset($parts['host'])
        || array_key_exists('user', $parts)
        || array_key_exists('pass', $parts)
        || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
        return null;
    }

    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === '') {
        return null;
    }

    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$isIp && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }

    return ['url' => $url, 'host' => $host];
}

/** @return list<string> */
function resolveUnsubscribeTargetAddresses(string $host): array
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }

    $addresses = @gethostbynamel($host) ?: [];
    $ipv6Records = @dns_get_record($host, DNS_AAAA) ?: [];
    foreach ($ipv6Records as $record) {
        if (isset($record['ipv6']) && is_string($record['ipv6'])) {
            $addresses[] = $record['ipv6'];
        }
    }

    return array_values(array_unique($addresses));
}


function areUnsubscribeTargetAddressesPublic(array $addresses): bool
{
    if (!$addresses) {
        return false;
    }

    foreach ($addresses as $address) {
        if (!is_string($address) || !isAllowedUnsubscribeIp($address)) {
            return false;
        }
    }

    return true;
}

/** @return array{ok: bool, status: int, error: string} */
function sendOneClickUnsubscribeRequest(string $url): array
{
    $target = extractUnsubscribeTarget($url);
    if ($target === null) {
        return ['ok' => false, 'status' => 0, 'error' => 'Invalid unsubscribe URL'];
    }

    $addresses = resolveUnsubscribeTargetAddresses($target['host']);
    if (!$addresses) {
        return ['ok' => false, 'status' => 0, 'error' => 'Could not resolve unsubscribe target'];
    }
    if (!areUnsubscribeTargetAddressesPublic($addresses)) {
        return ['ok' => false, 'status' => 0, 'error' => 'Unsubscribe target resolves to a private address'];
    }

    return sendOneClickUnsubscribeRequestToIp($target, $addresses[0]);
}


function setUnsubscribeSocketDeadline($socket, float $deadline): bool
{
    $remaining = $deadline - microtime(true);
    if ($remaining <= 0) {
        return false;
    }

    $seconds = (int) floor($remaining);
    $microseconds = (int) (($remaining - $seconds) * 1000000);
    return stream_set_timeout($socket, $seconds, $microseconds);
}

function readUnsubscribeStatusLine($socket, float $deadline): ?string
{
    if (!is_resource($socket) || !@stream_set_blocking($socket, false)) {
        return null;
    }

    $line = '';
    while (strlen($line) < 4096) {
        if (microtime(true) >= $deadline) {
            return null;
        }

        $chunk = @fread($socket, min(512, 4096 - strlen($line)));
        if ($chunk === false) {
            return null;
        }
        if ($chunk !== '') {
            if (microtime(true) >= $deadline) {
                return null;
            }
            $line .= $chunk;
            $newline = strpos($line, "\n");
            if ($newline !== false) {
                return substr($line, 0, $newline + 1);
            }
            continue;
        }
        if (feof($socket)) {
            return null;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return null;
        }
        $read = [$socket];
        $write = null;
        $except = null;
        $seconds = (int) floor($remaining);
        $microseconds = (int) (($remaining - $seconds) * 1000000);
        if (@stream_select($read, $write, $except, $seconds, $microseconds) !== 1) {
            return null;
        }
    }

    return null;
}

/** @param array{url: string, host: string} $target
 *  @return array{ok: bool, status: int, error: string}
 */
function sendOneClickUnsubscribeRequestToIp(array $target, string $ip): array
{
    $host = $target['host'];
    $isIpv6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    $socketHost = $isIpv6 ? '[' . $ip . ']' : $ip;
    $isHostIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    $tlsOptions = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'SNI_enabled' => !$isHostIp,
        'SNI_server_name' => $host
    ];
    $context = stream_context_create(['ssl' => $tlsOptions]);

    $socket = @stream_socket_client(
        'tcp://' . $socketHost . ':443',
        $errorCode,
        $errorMessage,
        UNSUBSCRIBE_HTTP_TIMEOUT_SECONDS,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!is_resource($socket)) {
        return ['ok' => false, 'status' => 0, 'error' => 'Could not connect to unsubscribe endpoint'];
    }

    $deadline = microtime(true) + UNSUBSCRIBE_HTTP_TIMEOUT_SECONDS;
    if (!setUnsubscribeSocketDeadline($socket, $deadline)
        || @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
        fclose($socket);
        return ['ok' => false, 'status' => 0, 'error' => 'Could not establish verified TLS connection'];
    }

    $parts = parse_url($target['url']);
    $requestTarget = (string) ($parts['path'] ?? '/');
    if ($requestTarget === '') {
        $requestTarget = '/';
    }
    if (array_key_exists('query', $parts)) {
        $requestTarget .= '?' . (string) $parts['query'];
    }

    $hostHeader = $isHostIp && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
        ? '[' . $host . ']'
        : $host;
    $body = 'List-Unsubscribe=One-Click';
    $request = "POST {$requestTarget} HTTP/1.1\r\n"
        . "Host: {$hostHeader}\r\n"
        . "User-Agent: BooKing-Mail-Unsubscribe\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . 'Content-Length: ' . strlen($body) . "\r\n"
        . "Connection: close\r\n\r\n"
        . $body;

    $requestLength = strlen($request);
    $writtenTotal = 0;
    while ($writtenTotal < $requestLength) {
        if (!setUnsubscribeSocketDeadline($socket, $deadline)) {
            fclose($socket);
            return ['ok' => false, 'status' => 0, 'error' => 'Unsubscribe request timed out'];
        }
        $written = @fwrite($socket, substr($request, $writtenTotal));
        if ($written === false || $written === 0) {
            fclose($socket);
            return ['ok' => false, 'status' => 0, 'error' => 'Could not send unsubscribe request'];
        }
        $writtenTotal += $written;
    }

    if (!setUnsubscribeSocketDeadline($socket, $deadline)) {
        fclose($socket);
        return ['ok' => false, 'status' => 0, 'error' => 'Unsubscribe request timed out'];
    }
    $statusLine = readUnsubscribeStatusLine($socket, $deadline);
    fclose($socket);

    if (!is_string($statusLine)
        || preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})(?:\s|$)#', $statusLine, $matches) !== 1) {
        return ['ok' => false, 'status' => 0, 'error' => 'Unsubscribe endpoint returned an invalid or missing status'];
    }

    $status = (int) $matches[1];
    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'error' => ($status >= 200 && $status < 300) ? '' : 'Unsubscribe endpoint returned HTTP ' . $status
    ];
}
