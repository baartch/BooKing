<?php

function normalizeFetchedEmailTimestamp(string $date): array
{
    $epoch = trim($date) !== '' ? strtotime($date) : false;
    if ($epoch === false) {
        return ['received_at' => null, 'received_at_epoch' => null];
    }

    return [
        'received_at' => date('Y-m-d H:i:s', $epoch),
        'received_at_epoch' => $epoch,
    ];
}

function decodeHeaderValue(?string $value): string
{
    return $value ? imap_utf8($value) : '';
}

function parseEmailAddressList(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }

    $parsed = imap_rfc822_parse_adrlist($raw, '');
    if (!is_array($parsed)) {
        return '';
    }

    $addresses = [];
    foreach ($parsed as $address) {
        if (!isset($address->mailbox, $address->host)) {
            continue;
        }
        $email = strtolower(trim($address->mailbox . '@' . $address->host));
        if ($email !== 'invalid_address@' && $email !== '') {
            $addresses[] = $email;
        }
    }

    return implode(', ', array_unique($addresses));
}

function getPartParameter(object $part, string $name): string
{
    $name = strtolower($name);
    foreach (['parameters', 'dparameters'] as $property) {
        if (!isset($part->{$property}) || !is_array($part->{$property})) {
            continue;
        }
        foreach ($part->{$property} as $param) {
            if (strtolower($param->attribute ?? '') === $name) {
                return decodeHeaderValue((string) $param->value);
            }
        }
    }

    return '';
}

function decodePartBody(string $body, int $encoding): string
{
    if ($encoding === 3) {
        return (string) base64_decode($body);
    }
    if ($encoding === 4) {
        return (string) quoted_printable_decode($body);
    }

    return $body;
}

function convertToUtf8(string $body, string $charset): string
{
    $charset = trim($charset);
    if ($charset === '') {
        return $body;
    }

    $charset = strtoupper($charset);
    if ($charset === 'UTF-8' || $charset === 'UTF8') {
        return $body;
    }

    if (function_exists('mb_convert_encoding')) {
        return (string) mb_convert_encoding($body, 'UTF-8', $charset);
    }

    return $body;
}

function fetchPartBody($imap, int $uid, string $partNumber): string
{
    if ($partNumber === '') {
        return (string) imap_body($imap, (string) $uid, FT_UID);
    }

    return (string) imap_fetchbody($imap, (string) $uid, $partNumber, FT_UID);
}

function partMimeType(object $part): string
{
    $typeMap = [
        0 => 'text',
        1 => 'multipart',
        2 => 'message',
        3 => 'application',
        4 => 'audio',
        5 => 'image',
        6 => 'video',
        7 => 'other'
    ];

    $type = $typeMap[$part->type ?? 0] ?? 'application';
    $subtype = strtolower((string) ($part->subtype ?? 'octet-stream'));

    return $type . '/' . $subtype;
}

function htmlToText(string $html): string
{
    $html = preg_replace('/<\s*br\s*\/?>/i', "\n", $html);
    $html = preg_replace('/<\s*\/p\s*>/i', "\n", $html);
    $text = trim(strip_tags($html));
    return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function collectParts($imap, int $uid, object $structure, string $partNumber, string &$plainBody, string &$htmlBody, array &$attachments): void
{
    if ($structure->type === 1 && isset($structure->parts) && is_array($structure->parts)) {
        foreach ($structure->parts as $index => $part) {
            $nextNumber = $partNumber === '' ? (string) ($index + 1) : $partNumber . '.' . ($index + 1);
            collectParts($imap, $uid, $part, $nextNumber, $plainBody, $htmlBody, $attachments);
        }
        return;
    }

    $filename = getPartParameter($structure, 'filename');
    if ($filename === '') {
        $filename = getPartParameter($structure, 'name');
    }
    $disposition = strtolower((string) ($structure->disposition ?? ''));
    $isAttachment = $filename !== '' || $disposition === 'attachment' || $disposition === 'inline';

    $body = fetchPartBody($imap, $uid, $partNumber === '' ? '1' : $partNumber);
    $body = decodePartBody($body, (int) ($structure->encoding ?? 0));
    $charset = getPartParameter($structure, 'charset');
    $body = convertToUtf8($body, $charset);

    if ($isAttachment && $filename !== '') {
        $attachments[] = [
            'filename' => $filename,
            'data' => $body,
            'mime_type' => partMimeType($structure),
            'size' => strlen($body)
        ];
        return;
    }

    if ($structure->type === 0) {
        $subtype = strtolower((string) ($structure->subtype ?? 'plain'));
        if ($subtype === 'plain' && $plainBody === '') {
            $plainBody = trim($body);
        }
        if ($subtype === 'html' && $htmlBody === '') {
            $htmlBody = trim($body);
        }
    }
}


function extractUnsubscribeInfo(string $rawHeaders): array
{
    $normalizedHeaders = str_replace(["\r\n", "\r"], "\n", $rawHeaders);
    $unfoldedHeaders = preg_replace("/\n[ \t]+/", ' ', $normalizedHeaders) ?? $normalizedHeaders;
    $unsubscribeValues = [];
    $oneClick = false;

    foreach (explode("\n", $unfoldedHeaders) as $line) {
        if (preg_match('/^List-Unsubscribe\s*:\s*(.*)$/i', $line, $matches) === 1) {
            $unsubscribeValues[] = trim($matches[1]);
            continue;
        }

        if (preg_match('/^List-Unsubscribe-Post\s*:\s*(.*)$/i', $line, $matches) === 1
            && strcasecmp(trim($matches[1]), 'List-Unsubscribe=One-Click') === 0) {
            $oneClick = true;
        }
    }

    $info = ['http' => null, 'mailto' => null, 'oneClick' => $oneClick];
    foreach ($unsubscribeValues as $value) {
        if (preg_match_all('/<([^<>]+)>/', $value, $matches) > 0) {
            $entries = array_map(
                static fn(string $entry): string => preg_replace('/\s+/', '', trim($entry)) ?? trim($entry),
                $matches[1]
            );
        } else {
            $value = preg_replace('/\([^)]*\)/', '', $value) ?? $value;
            $entries = [trim($value)];
        }

        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($info['http'] === null && preg_match('/^https:\/\//i', $entry) === 1) {
                $info['http'] = $entry;
            } elseif ($info['mailto'] === null && preg_match('/^mailto:/i', $entry) === 1) {
                $info['mailto'] = $entry;
            }
        }
    }

    return $info;
}

function parseMailtoUnsubscribe(string $mailto): array
{
    $mailto = trim($mailto);
    if (strncasecmp($mailto, 'mailto:', 7) !== 0) {
        return ['to' => '', 'subject' => '', 'body' => ''];
    }

    $addressAndQuery = substr($mailto, 7);
    [$address, $query] = array_pad(explode('?', $addressAndQuery, 2), 2, '');
    $parameters = ['subject' => '', 'body' => ''];
    foreach (explode('&', $query) as $parameter) {
        if ($parameter === '') {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $parameter, 2), 2, '');
        $key = strtolower(rawurldecode($key));
        if (array_key_exists($key, $parameters)) {
            $parameters[$key] = rawurldecode($value);
        }
    }

    return [
        'to' => rawurldecode($address),
        'subject' => $parameters['subject'],
        'body' => $parameters['body']
    ];
}


function prepareMailtoUnsubscribePrefill(string $mailto): ?array
{
    $parsed = parseMailtoUnsubscribe($mailto);
    $recipient = trim($parsed['to']);
    if ($recipient === '' || strpbrk($recipient, "\r\n") !== false
        || str_contains($recipient, '"')
        || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    $subject = preg_replace('/[\r\n]+/', ' ', $parsed['subject']) ?? '';
    $bodyText = str_replace(["\r\n", "\r"], "\n", $parsed['body']);
    $body = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));

    return [
        'to_emails' => $recipient,
        'subject' => trim($subject),
        'body' => $body
    ];
}


function normalizeFetchedRawHeaders(?string $rawHeaders): ?string
{
    if ($rawHeaders === null || $rawHeaders === '') {
        return null;
    }

    if (function_exists('mb_scrub')) {
        return mb_scrub($rawHeaders, 'UTF-8');
    }

    $scrubbedHeaders = iconv('UTF-8', 'UTF-8//IGNORE', $rawHeaders);
    return $scrubbedHeaders === false ? null : $scrubbedHeaders;
}
