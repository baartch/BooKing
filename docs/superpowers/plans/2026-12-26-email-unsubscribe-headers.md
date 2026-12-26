# Email List-Unsubscribe & Raw Mail Headers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Store each fetched email's raw headers and use them to offer header-based unsubscribe (RFC 8058 one-click POST, mailto, https link) plus a raw-headers viewer in the email detail.

**Architecture:** One new `raw_headers` column on `email_messages`; a pure parser (`extractUnsubscribeInfo`) derives unsubscribe actions on the fly; a POST controller performs the RFC 8058 request server-side with SSRF guards; the detail view renders variant-specific buttons and a `<details>` headers panel; a small TypeScript addition adds the confirm dialog.

**Tech Stack:** PHP 8.0+ (IMAP extension, PDO/MariaDB), TypeScript compiled via `bun run build` (tsc, `src/` → `app/public/js/`), Bulma, bun:test + happy-dom for TS tests, standalone PHP CLI test scripts.

**Spec:** `docs/superpowers/specs/2026-12-26-email-unsubscribe-headers-design.md`

## Global Constraints

- NEVER edit files in `app/public/js/` — edit `src/*.ts`, rebuild with `bun run build`.
- No inline JS/CSS in PHP files; UI uses Bulma classes only; no new CSS files.
- All POST forms: `renderCsrfField()` in views, `verifyCsrfToken()` in controllers.
- Storage changes need all three: `sql/migrations/<file>.sql`, `sql/schema.sql` (column + tracker INSERT), `tests/migrations_test.php` assertions — fresh installs never run migrations.
- Never log full unsubscribe URLs (they contain tokens) — log host/domain only.
- PHP tests: standalone CLI scripts in `$check` style, `php tests/<file>.php`, non-zero exit on failure. TS tests: `bun test tests/<file>.test.ts`; tests import TS sources as `../src/email.js` (bun resolves to `.ts`).
- One commit per task, only the task's own changes.

## Review Focus

1. **DNS rebinding between validation and connect** — after validating the resolved IPs, the transport must connect to a validated IP, not re-resolve. Task 4 pins a native TCP socket to the validated literal IP; code-review this step.
2. **`imap_fetchheader()` failing mid-ingest** — must store NULL and continue; a failure must never abort the message insert. Task 3 pins this in code.
3. **Hostile header content (XSS)** — raw headers and derived domains reach the view; every output goes through `htmlspecialchars`. Task 7's render test includes a `<script>` payload.
4. **Messages stored before the migration** (`raw_headers` NULL) — no button, no panel, no warnings. Task 7 render test case.
5. **Sender replies 4xx/5xx or times out** — failure notice, `email_unsubscribe_error` logged with status, no crash. Tasks 4–5 pin this in code.

---

### Task 1: Storage — `raw_headers` column

**Files:**
- Create: `sql/migrations/2026-12-26_email_raw_headers.sql`
- Modify: `sql/schema.sql` (CREATE TABLE `email_messages` + tracker INSERT at file end)
- Test: `tests/migrations_test.php`

**Interfaces:**
- Produces: column `email_messages.raw_headers MEDIUMTEXT DEFAULT NULL`, migration name `2026-12-26_email_raw_headers.sql` (later tasks INSERT into / SELECT from the column; the fetch task's explicit column list makes this a hard dependency).

- [x] **Step 1: Write the failing test** — append to `tests/migrations_test.php`, mirroring the `$epochMigration` style in the "shipped migrations on disk" and "schema.sql covers fresh installs" sections:

```php
$rawHeadersMigration = '2026-12-26_email_raw_headers.sql';
$check(in_array($rawHeadersMigration, $shipped, true), 'raw headers migration is shipped');
$rawHeadersSql = is_file(__DIR__ . '/../sql/migrations/' . $rawHeadersMigration)
    ? (string) file_get_contents(__DIR__ . '/../sql/migrations/' . $rawHeadersMigration)
    : '';
$check(str_contains($rawHeadersSql, 'ADD COLUMN raw_headers MEDIUMTEXT DEFAULT NULL'), 'migration adds raw headers column to existing email rows');
$check(str_contains($schema, 'raw_headers MEDIUMTEXT DEFAULT NULL'), 'fresh schema includes the raw headers column');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $rawHeadersMigration . "')"), 'fresh schema marks the raw headers migration applied');
```

- [x] **Step 2: Run test to verify it fails**

Run: `php tests/migrations_test.php`
Expected: the four new lines print `✗`; exit code 1.

- [x] **Step 3: Implement**

Create `sql/migrations/2026-12-26_email_raw_headers.sql`:

```sql
-- Store the complete raw message headers for header-based features
-- (List-Unsubscribe per RFC 8058, header inspection).

ALTER TABLE email_messages
    ADD COLUMN raw_headers MEDIUMTEXT DEFAULT NULL AFTER message_id;
```

In `sql/schema.sql`, add `raw_headers MEDIUMTEXT DEFAULT NULL,` directly after the `message_id VARCHAR(255) DEFAULT NULL,` line of `CREATE TABLE email_messages`; append the tracker row after the `2026-11-17_conversation_notes.sql` INSERT:

```sql
INSERT INTO schema_migrations (name) VALUES ('2026-12-26_email_raw_headers.sql');
```

- [x] **Step 4: Run test to verify it passes**

Run: `php tests/migrations_test.php`
Expected: `All migration tests passed`; exit code 0.

- [x] **Step 5: Commit**

```bash
git add sql/migrations/2026-12-26_email_raw_headers.sql sql/schema.sql tests/migrations_test.php
git commit -m "feat(email): add raw_headers column to email_messages"
```

---

### Task 2: Header parsing helpers

**Files:**
- Modify: `app/models/communication/mail_fetch_helpers.php` (pure parser fns appended)
- Modify: `app/models/communication/email_helpers.php` (require the pure mail-fetch helper file)

**Interfaces:**
- Produces (view/controller include `email_helpers.php`, which requires `mail_fetch_helpers.php`; tests can require the DB-independent parser file directly):
  - `extractUnsubscribeInfo(string $rawHeaders): array` → `['http' => ?string, 'mailto' => ?string, 'oneClick' => bool]`
  - `parseMailtoUnsubscribe(string $mailto): array` → `['to' => string, 'subject' => string, 'body' => string]`

- [x] **Step 1: Write the failing test** — create `tests/unsubscribe_test.php` in the `$check` style of `tests/migrations_test.php`, requiring `app/models/communication/mail_fetch_helpers.php` directly so parser tests don't need a local DB config file. Cases, with exact expected values:

```php
// extractUnsubscribeInfo
extractUnsubscribeInfo('') === ['http' => null, 'mailto' => null, 'oneClick' => false]
extractUnsubscribeInfo("List-Unsubscribe: <https://ml.example.com/u?x=1>") === ['http' => 'https://ml.example.com/u?x=1', 'mailto' => null, 'oneClick' => false]
extractUnsubscribeInfo('List-Unsubscribe: <mailto:leave@example.com?subject=bye>') === ['http' => null, 'mailto' => 'mailto:leave@example.com?subject=bye', 'oneClick' => false]
extractUnsubscribeInfo("List-Unsubscribe: <https://a.example.com>, <mailto:b@example.com>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click") === ['http' => 'https://a.example.com', 'mailto' => 'mailto:b@example.com', 'oneClick' => true]
// folded header: value continues on the next line
extractUnsubscribeInfo("List-Unsubscribe: <https://list.example.com/u?token=abc\r\n def>") ['http'] === 'https://list.example.com/u?token=abcdef' // folding whitespace inside brackets is ignored
// repeated header: first https wins
extractUnsubscribeInfo("List-Unsubscribe: <mailto:one@example.com>\r\nList-Unsubscribe: <https://two.example.com>") ['http'] === 'https://two.example.com'; ['mailto'] === 'mailto:one@example.com'
// RFC comment stripped
extractUnsubscribeInfo('List-Unsubscribe: <mailto:c@example.com> (List)') ['mailto'] === 'mailto:c@example.com'
// one-click flag: exact value, case-insensitive
extractUnsubscribeInfo('List-Unsubscribe-Post: list-unsubscribe=one-click') ['oneClick'] === true
extractUnsubscribeInfo('List-Unsubscribe-Post: List-Unsubscribe=Two-Click') ['oneClick'] === false
// non-https scheme ignored
extractUnsubscribeInfo('List-Unsubscribe: <http://plain.example.com>') === ['http' => null, 'mailto' => null, 'oneClick' => false]
// parseMailtoUnsubscribe
parseMailtoUnsubscribe('mailto:leave@example.com?subject=Unsubscribe%20List&body=Please%20remove') === ['to' => 'leave@example.com', 'subject' => 'Unsubscribe List', 'body' => 'Please remove']
parseMailtoUnsubscribe('mailto:x@y.example') === ['to' => 'x@y.example', 'subject' => '', 'body' => '']
parseMailtoUnsubscribe('mailto:list+unsub-abc@example.com?Subject=Leave+Now&Body=Please+remove') === ['to' => 'list+unsub-abc@example.com', 'subject' => 'Leave+Now', 'body' => 'Please+remove']
parseMailtoUnsubscribe('mailto:x@y.example?Subject[]=bad&Body[]=bad') === ['to' => 'x@y.example', 'subject' => '', 'body' => '']
extractUnsubscribeInfo('List-Unsubscribe: <https://x.example/u?t=a(1)b>') ['http'] === 'https://x.example/u?t=a(1)b'
```

- [x] **Step 2: Run test to verify it fails**

Run: `php tests/unsubscribe_test.php`
Expected: FAIL — `Call to undefined function extractUnsubscribeInfo`.

- [x] **Step 3: Implement both functions in `mail_fetch_helpers.php`; require it from `email_helpers.php`**

`extractUnsubscribeInfo`: normalize `\r\n`/`\r` → `\n`; unfold by replacing `\n[ \t]+` with a space; scan lines case-insensitively — `List-Unsubscribe:` values accumulate, `List-Unsubscribe-Post:` sets `oneClick` when the trimmed value case-insensitively equals `List-Unsubscribe=One-Click`; extract bracketed entries before comment stripping so URI parentheses remain intact; remove whitespace inside bracketed URIs; strip RFC comments from unbracketed values; if no brackets, treat the trimmed value as one entry; first entry starting `https://` → `http`, first starting `mailto:` → `mailto`. Keep these pure functions in `mail_fetch_helpers.php`; add `require_once` from `email_helpers.php` so view/controller callers already requiring the latter can use them.

`parseMailtoUnsubscribe`: strip the `mailto:` prefix, split the address/query at `?`, raw-URL-decode the address and query components (`+` remains literal), match `subject`/`body` query keys case-insensitively, and ignore unsupported/non-scalar key forms.

- [x] **Step 4: Run test to verify it passes**

Run: `php tests/unsubscribe_test.php`
Expected: all checks pass, exit code 0.

- [x] **Step 5: Commit**

```bash
git add app/models/communication/email_helpers.php app/models/communication/mail_fetch_helpers.php tests/unsubscribe_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md docs/superpowers/specs/2026-12-26-email-unsubscribe-headers-design.md
git commit -m "feat(email): parse List-Unsubscribe headers"
```

- [x] **Reviewer follow-up:** preserve literal `+` in mailto URIs, parse query keys case-insensitively and scalar-only, preserve URI parentheses, and remove folding whitespace inside brackets; add regression tests.

---

### Task 3: Ingest — store raw headers

**Files:**
- Modify: `app/controllers/tasks/fetch_emails.php` (per-UID loop + INSERT statement)
- Modify: `app/models/communication/mail_fetch_helpers.php` (raw-header normalizer)
- Test: `tests/unsubscribe_test.php` (append)

**Interfaces:**
- Consumes: `email_messages.raw_headers` from Task 1.
- Produces: `normalizeFetchedRawHeaders(?string $rawHeaders): ?string`; every newly fetched message row stores sanitized headers, NULL when unavailable.

- [x] **Step 1: Write the failing test** — append assertions to `tests/unsubscribe_test.php`: invalid byte `\xFF` is scrubbed while valid UTF-8 and surrounding header text remain; null and empty inputs return null.

- [x] **Step 2: Run test to verify it fails**

Run: `php tests/unsubscribe_test.php`
Expected: FAIL — `Call to undefined function normalizeFetchedRawHeaders`.

- [x] **Step 3: Capture and sanitize headers in the per-UID loop**

Immediately after `$messageId = isset($overview->message_id) ? (string) $overview->message_id : '';` add:

```php
$rawHeaders = @imap_fetchheader($imap, (string) $uid, FT_UID);
$rawHeaders = normalizeFetchedRawHeaders(is_string($rawHeaders) ? $rawHeaders : null);
```

Implement `normalizeFetchedRawHeaders(?string $rawHeaders): ?string` in `mail_fetch_helpers.php`: null/empty → null; use `mb_scrub($rawHeaders, 'UTF-8')` when available, otherwise `iconv('UTF-8', 'UTF-8//IGNORE', $rawHeaders)` and return null if conversion fails. This keeps invalid 8-bit bytes from causing the email INSERT to fail (Task 1 review recommendation). The `@` suppression and null fallback ensure header-fetch failure never aborts ingest.

- [x] **Step 4: Extend the INSERT**

Add `raw_headers` after `message_id` in the `email_messages` INSERT column list and `:raw_headers` in VALUES; bind `':raw_headers' => $rawHeaders`.

- [x] **Step 5: Verify tests and syntax**

Run: `php tests/unsubscribe_test.php && php -l app/controllers/tasks/fetch_emails.php && php -l app/models/communication/mail_fetch_helpers.php`
Expected: all unsubscribe tests pass; both files report `No syntax errors detected`.

- [x] **Step 6: Commit**

```bash
git add app/controllers/tasks/fetch_emails.php app/models/communication/mail_fetch_helpers.php tests/unsubscribe_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md docs/superpowers/specs/2026-12-26-email-unsubscribe-headers-design.md
git commit -m "feat(email): store raw message headers on fetch"
```

---

### Task 4: Unsubscribe HTTP helpers (SSRF-guarded POST)

**Files:**
- Create: `app/models/communication/unsubscribe_helpers.php`
- Test: `tests/unsubscribe_test.php` (append)

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces (used by Task 5):
  - `isAllowedUnsubscribeIp(string $ip): bool`
  - `areUnsubscribeTargetAddressesPublic(array $addresses): bool` (non-empty, every answer globally routable)
  - `extractUnsubscribeTarget(string $url): ?array` → `['url' => string, 'host' => string]` or null
  - `sendOneClickUnsubscribeRequest(string $url): array` → `['ok' => bool, 'status' => int, 'error' => string]`
- File-local constants: `UNSUBSCRIBE_HTTP_TIMEOUT_SECONDS = 10`.

- [x] **Step 1: Write the failing test** — append to `tests/unsubscribe_test.php`; conditionally require `unsubscribe_helpers.php` if it exists so the RED run reaches the undefined function:

```php
// isAllowedUnsubscribeIp: public passes, everything internal fails
isAllowedUnsubscribeIp('93.184.216.34') === true;  isAllowedUnsubscribeIp('2606:4700::1111') === true
isAllowedUnsubscribeIp('127.0.0.1') === false;   isAllowedUnsubscribeIp('::1') === false
isAllowedUnsubscribeIp('10.0.0.5') === false;     isAllowedUnsubscribeIp('172.16.1.1') === false
isAllowedUnsubscribeIp('192.168.1.1') === false; isAllowedUnsubscribeIp('169.254.9.9') === false
isAllowedUnsubscribeIp('0.0.0.1') === false;      isAllowedUnsubscribeIp('fe80::1') === false
isAllowedUnsubscribeIp('fc00::1') === false;      isAllowedUnsubscribeIp('not-an-ip') === false
// extractUnsubscribeTarget: URL shape guard
extractUnsubscribeTarget('https://ml.example.com/u?x=1') === ['url' => 'https://ml.example.com/u?x=1', 'host' => 'ml.example.com']
extractUnsubscribeTarget('http://ml.example.com/u') === null            // http not allowed
extractUnsubscribeTarget('https://ml.example.com:8443/u') === null      // non-443 port
extractUnsubscribeTarget('https://user:pass@ml.example.com/u') === null  // userinfo not allowed
extractUnsubscribeTarget('https:///u') === null                          // no host
// Additional tests: explicit 443 and IPv6 URL literals; control/CRLF rejection;
// Block documentation, benchmark, CGNAT, multicast, transition and non-GUA IPv6
// forms (including ::7f00:1 and ::a00:1). Mixed/empty DNS sets fail closed.
// A socket-pair slow-drip status line must stop at one absolute deadline.
```

- [x] **Step 2: Run test to verify it fails**

Run: `php tests/unsubscribe_test.php`
Expected: new checks FAIL (function undefined), Task 2 checks still pass.

- [x] **Step 3: Implement `unsubscribe_helpers.php`**

- `isAllowedUnsubscribeIp`: require `filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)`; for IPv6 allow only `2000::/3`, then explicitly reject special-use CIDRs not excluded by PHP's filter (CGNAT, documentation, benchmark, multicast, NAT64, transition, and IPv6 documentation ranges).
- `extractUnsubscribeTarget`: `parse_url`; require scheme `https`, host present, no user/pass in URL, port absent or `443`; return `['url' => $url, 'host' => $host]` else null. Normalize IPv6 literals without brackets.
- `sendOneClickUnsubscribeRequest($url)`:
  1. `extractUnsubscribeTarget` — null → `['ok' => false, 'status' => 0, 'error' => 'Invalid unsubscribe URL']`.
  2. Resolve IP literals directly; otherwise combine `gethostbynamel($host)` (IPv4) and `dns_get_record($host, DNS_AAAA)` (IPv6). Require a non-empty set and every answer to pass `isAllowedUnsubscribeIp` via `areUnsubscribeTargetAddressesPublic`, else fail closed.
  3. Pin the connection by opening a TCP socket to the first validated literal IP on port 443; never use an HTTP wrapper or cURL resolution. Configure TLS with peer verification and `peer_name`/SNI set to the original URL host, preventing DNS rebinding while preserving certificate verification.
  4. Send HTTP/1.1 POST with request target from parsed path/query, `Host` set to the original host, body `List-Unsubscribe=One-Click`, `Content-Type: application/x-www-form-urlencoded`, 10-second connect timeout and a 10-second total TLS/write/status-read deadline. Read the status line non-blocking with `stream_select`, checking one absolute deadline on every iteration, and cap it at 4096 bytes; 2xx is success.
  5. Do not follow redirects; a 3xx is a failed request. Native `stream_socket_client` avoids requiring an undocumented cURL extension; the ordinary HTTPS wrapper is not used because it resolves the hostname again and breaks IP pinning.

- [x] **Step 4: Run test to verify it passes**

Run: `php tests/unsubscribe_test.php && php -l app/models/communication/unsubscribe_helpers.php`
Expected: all checks pass; no syntax errors.

- [x] **Step 5: Commit**

```bash
git add app/models/communication/unsubscribe_helpers.php tests/unsubscribe_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md docs/superpowers/specs/2026-12-26-email-unsubscribe-headers-design.md
git commit -m "feat(email): SSRF-guarded one-click unsubscribe request sender"
```

---

### Task 5: One-click controller + notices

**Files:**
- Create: `app/controllers/email/unsubscribe.php`
- Modify: `app/controllers/email/view_data.php` (notice-key map, lines ~40–52)
- Test: `tests/unsubscribe_controller_test.php` (static controller contract and notice mapping)

**Interfaces:**
- Consumes: `verifyCsrfToken()`, `ensureMailboxAccess()`, `fetchEmailMessageForMailbox()`, `extractUnsubscribeInfo()`, `sendOneClickUnsubscribeRequest()` (Task 4).
- Produces: `POST /app/controllers/email/unsubscribe.php` (Task 7's form targets it); GET notice keys `unsubscribed` / `unsubscribe_failed` rendered by `view_data.php`.

- [x] **Step 1: Write and run a failing contract test** — create `tests/unsubscribe_controller_test.php` to assert POST/CSRF order, mailbox/message access, each guard's failure redirect, redirect closure exit, URL-safe logging, redirect params, and generic notice mapping. Run `php tests/unsubscribe_controller_test.php`; expected: FAIL because the endpoint and notice keys do not exist yet.

- [x] **Step 2: Add notice keys** — extend the `$noticeKey` map in `view_data.php`:

```php
} elseif ($noticeKey === 'unsubscribed') {
    $notice = 'Unsubscribe request sent.';
} elseif ($noticeKey === 'unsubscribe_failed') {
    $notice = 'Could not send the unsubscribe request.';
}
```

- [x] **Step 3: Implement the controller** — follow `app/controllers/email/mark_unread.php` exactly for structure (requires: `auth/check.php`, `core/database.php`, `communication/email_helpers.php`, `communication/unsubscribe_helpers.php`, `core/form_helpers.php`; 405 on non-POST; `verifyCsrfToken()`):

- Read `email_id`, `mailbox_id` + view params (`folder`, `sort`, `filter`, `page`) from POST; `$redirectParams` like `mark_unread.php` plus `'message_id' => $emailId` and `'notice' => …` on each exit.
- Guard failures (`<= 0`, no mailbox access, no message) → redirect with `notice=unsubscribe_failed`.
- `extractUnsubscribeInfo((string) ($message['raw_headers'] ?? ''))`; if not `oneClick` or no `http` → redirect `notice=unsubscribe_failed`.
- Validate `$info['http']` with `extractUnsubscribeTarget`; null → `notice=unsubscribe_failed`. Use `$target['host']` for logs — do not derive a log field from the raw URI. After all session/DB checks, call `session_write_close()` before the outbound request so a slow DNS/TLS/HTTP operation does not hold the user's PHP session lock.
- `sendOneClickUnsubscribeRequest($target['url'])`; on `['ok' => true]` → `notice=unsubscribed`, log `logAction($userId, 'email_unsubscribe', sprintf('Email %d unsubscribed via %s', $emailId, $host))`; else → `notice=unsubscribe_failed`, log `logAction($userId, 'email_unsubscribe_error', sprintf('Email %d unsubscribe via %s failed (status %d, error %s)', $emailId, $host, $status, $error))`. Never log the URL (Global Constraint).
- Redirect target like `mark_unread.php`: `BASE_PATH . '/app/controllers/communication/index.php?' . http_build_query($redirectParams)`.

- [x] **Step 4: Verify tests and syntax**

Run: `php tests/unsubscribe_controller_test.php && php -l app/controllers/email/unsubscribe.php && php -l app/controllers/email/view_data.php`
Expected: all controller contract tests pass; no syntax errors.

- [x] **Step 5: Commit**

```bash
git add app/controllers/email/unsubscribe.php app/controllers/email/view_data.php tests/unsubscribe_controller_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md
git commit -m "feat(email): one-click unsubscribe endpoint"
```

---

### Task 6: Mailto compose prefill

**Files:**
- Modify: `app/controllers/email/view_data.php`
- Modify: `app/models/communication/mail_fetch_helpers.php`
- Modify: `app/models/communication/email_helpers.php`
- Add: `app/models/communication/email_address_helpers.php` (pure recipient normalization)
- Add: `tests/unsubscribe_mailto_prefill_test.php`

**Interfaces:**
- Consumes: `extractUnsubscribeInfo()`, `prepareMailtoUnsubscribePrefill()` (wraps `parseMailtoUnsubscribe()`, Task 2); GET params `compose=1&unsubscribe=<message_id>` (Task 7 builds that URL).
- Produces: prefilled `$composeValues` (`to_emails`, `subject`, `body`) + `$composeMode = true`.

- [x] **Step 1: Read the new GET param**

After `$forwardId = …;` (line ~35) add:

```php
$unsubscribePrefillId = (int) ($_GET['unsubscribe'] ?? 0);
```

- [x] **Step 2: Add the prefill branch**

After the existing reply/forward prefill block (the `if ($selectedMailbox && $prefillMessageId > 0) { … }` that ends ~line 421), add a sibling branch — same shape (try/catch, `$errors[]`, `logAction`):

- `fetchEmailMessageForMailbox($unsubscribePrefillId, (int) $selectedMailbox['id'], $userId)`
- `extractUnsubscribeInfo((string) ($prefillMessage['raw_headers'] ?? ''))`
- If `mailto` present, call `prepareMailtoUnsubscribePrefill()` (a DB-independent wrapper around `parseMailtoUnsubscribe()`): reject invalid, quoted-local-part, or CR/LF-injected path recipients; strip CR/LF from the subject; normalize body line endings, HTML-escape and `nl2br` it. On success copy `to_emails`, `subject`, and safe `body` into `$composeValues`, then set `$composeMode = true;`. Preserve the complete valid address during `normalizeEmailList()` rather than extracting a lossy regex substring.
- No mailto entry → `$errors[] = 'No unsubscribe mail address found.';`
- Catch → `$errors[] = 'Failed to prepare the unsubscribe mail.';` + `logAction($userId, 'email_unsubscribe_prefill_error', …)`.

- [x] **Step 3: Verify syntax and prefill behavior**

Run: `php tests/unsubscribe_mailto_prefill_test.php`, `php tests/unsubscribe_test.php`, and `php -l app/controllers/email/view_data.php`.
Expected: tests pass; lint reports `No syntax errors detected`.

- [x] **Step 4: Commit**

```bash
git add app/controllers/email/view_data.php app/models/communication/mail_fetch_helpers.php app/models/communication/email_helpers.php app/models/communication/email_address_helpers.php tests/unsubscribe_mailto_prefill_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md
git commit -m "feat(email): compose prefill from List-Unsubscribe mailto"
```

---

### Task 7: Detail view — Unsubscribe button + headers panel

**Files:**
- Modify: `app/views/communication/email_detail.php`
- Modify: `app/models/communication/unsubscribe_helpers.php` (pure HTTPS link target validation)
- Test: `tests/unsubscribe_view_test.php` (create)
- Modify: `tests/unsubscribe_test.php` for link target validation
- Modify: `tests/email_detail_isolation_test.php` to load the parser helper required by the view.

**Interfaces:**
- Consumes: `extractUnsubscribeInfo()` (Task 2); POST controller (Task 5); prefill URL (Task 6); markup contract for Task 8: `form[data-unsubscribe-form][data-unsubscribe-domain]`, `a[data-unsubscribe-link][data-unsubscribe-domain]`.
- Produces: rendered Unsubscribe button variants + `<details>` headers panel.

**Test fixture note:** the view references the `BASE_PATH` constant — the test script must `define('BASE_PATH', '')` before requiring the view.

- [x] **Step 1: Write the failing test** — create `tests/unsubscribe_view_test.php` modeled on `tests/email_detail_isolation_test.php`: require the DB-independent mail parser; define no-op stubs `getLinkIcons`, `formatPlainEmailBodyWithQuotes`, `renderCsrfField`, `buildLinkUrl`; render via `ob_start()` + `require` of the view with fixture vars (`$selectedMailbox = ['id' => 1]`, `$baseEmailUrl = '/base'`, `$baseQuery = ['tab' => 'email', 'mailbox_id' => 1]`, `$folder = 'inbox'`, `$sortKey = 'received_desc'`, `$filter = ''`, `$page = 1`, `$emailDetailShowActions = true`, `$emailDetailShowLinks = false`, `$emailDetailShowAttachments = false`, `$emailDetailIncludeLinkEditor = false`, `$messageLinks = []`, `$attachments = []`, `$templates = []`, `$composeMode = false`). Cases:

```php
// 1. one-click: POST form variant
$message with raw_headers = "List-Unsubscribe: <https://ml.example.com/u>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click"
→ output contains 'action="/app/controllers/email/unsubscribe.php"' (or the BASE_PATH-prefixed form action), 'data-unsubscribe-form', 'data-unsubscribe-domain="ml.example.com"', does NOT contain 'target="_blank"'
// 2. plain https: link variant
raw_headers = "List-Unsubscribe: <https://ml.example.com/u>" → contains 'data-unsubscribe-link', 'target="_blank"', 'rel="noopener noreferrer"', no unsubscribe.php form. The link variant must reject ambiguous backslash/userinfo/empty-host URLs before deriving the confirmation domain, while allowing valid HTTPS ports.
// 3. mailto: compose link variant
raw_headers = "List-Unsubscribe: <mailto:leave@example.com>" → contains 'compose=1' and 'unsubscribe=1' in an anchor href, no data-unsubscribe-form, no data-unsubscribe-link
// 4. no unsubscribe action header: no action control; raw headers remain visible
raw_headers = "Received: from x" → output contains none of: unsubscribe.php, data-unsubscribe-form, data-unsubscribe-link; the non-empty headers panel still displays "Received: from x".
// 5. XSS: header content escaped
raw_headers = "List-Unsubscribe: <https://ml.example.com>\r\nX-Evil: <script>alert(1)</script>" → output contains '&lt;script&gt;' and NOT '<script>alert(1)</script>'
// 6. NULL raw_headers (pre-migration message): no button, no panel, no PHP warnings
raw_headers absent from $message → same expectations as case 4; assert no 'Warning' in output
```

- [x] **Step 2: Run test to verify it fails**

Run: `php tests/unsubscribe_view_test.php`
Expected: FAIL — no unsubscribe markup rendered.

- [x] **Step 3: Implement the view**

In the `$message` branch's prep block (after the `$initials` computation):

```php
$unsubscribeInfo = extractUnsubscribeInfo((string) ($message['raw_headers'] ?? ''));
$unsubscribePostTarget = ($unsubscribeInfo['oneClick'] && !empty($unsubscribeInfo['http']))
    ? extractUnsubscribeTarget($unsubscribeInfo['http'])
    : null;
$unsubscribeLinkTarget = (!$unsubscribeInfo['oneClick'] && !empty($unsubscribeInfo['http']))
    ? extractUnsubscribeLinkTarget($unsubscribeInfo['http'])
    : null;
$unsubscribePostUrl = $unsubscribePostTarget['url'] ?? null;
$unsubscribeLinkUrl = $unsubscribeLinkTarget['url'] ?? null;
$unsubscribeMailto = ($unsubscribePostUrl === null && $unsubscribeLinkUrl === null && !empty($unsubscribeInfo['mailto']));
$unsubscribeDomain = (string) ($unsubscribePostTarget['host'] ?? $unsubscribeLinkTarget['host'] ?? '');
```

In the action row, after the Forward control (and only when `$emailDetailShowActions`), render exactly one variant — all with icon `fa-user-slash`, `title`/`aria-label` "Unsubscribe", `htmlspecialchars` on every dynamic value:

- **POST:** a `<form class="control" method="POST" action="<?php echo BASE_PATH; ?>/app/controllers/email/unsubscribe.php" data-unsubscribe-form data-unsubscribe-domain="…">` with `renderCsrfField()` + the same hidden inputs the delete form carries (`email_id`, `mailbox_id`, `folder`, `sort`, `filter`, `page`, `tab`) + submit button.
- **Link:** `<a class="button is-small" href="…" target="_blank" rel="noopener noreferrer" data-unsubscribe-link data-unsubscribe-domain="…">`.
- **Mailto:** `<a class="button is-small" href="<?php echo htmlspecialchars($baseEmailUrl . '?' . http_build_query(array_merge($baseQuery, ['compose' => 1, 'unsubscribe' => $message['id']]))); ?>">`.

Headers panel, after the `detail-meta` div closes (before the Body comment), only when `!empty($message['raw_headers'])`:

```php
<details class="box mb-3">
  <summary class="is-size-7">Mail headers</summary>
  <pre class="mb-0 is-size-7"><?php echo htmlspecialchars((string) $message['raw_headers'], ENT_QUOTES, 'UTF-8'); ?></pre>
</details>
```

- [x] **Step 4: Run test to verify it passes**

Run: `php tests/unsubscribe_view_test.php && php tests/email_detail_isolation_test.php`
Expected: both pass (the isolation test guards the sandbox regressions).

- [x] **Step 5: Commit**

```bash
git add app/views/communication/email_detail.php app/models/communication/unsubscribe_helpers.php tests/unsubscribe_view_test.php tests/unsubscribe_test.php tests/email_detail_isolation_test.php docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md
git commit -m "feat(email): unsubscribe action and headers panel in detail view"
```

---

### Task 8: Confirm dialog (TypeScript)

**Files:**
- Modify: `src/email.ts`
- Test: `tests/unsubscribe-confirm.test.ts` (create)

**Interfaces:**
- Consumes: markup from Task 7 (`form[data-unsubscribe-form]`, `a[data-unsubscribe-link]`, `data-unsubscribe-domain`).
- Produces:
  - `export const confirmUnsubscribeRequest = (element: HTMLElement): boolean` — `window.confirm` asking to send/open the unsubscribe request to `element.dataset.unsubscribeDomain`.
  - `export const initUnsubscribeConfirm = (): void` — binds one submit handler per form and click plus middle-click (`auxclick`, button 1) handlers per anchor (idempotent via a `data-unsubscribe-bound` flag, mirroring `initQuoteToggle`), calling `event.preventDefault()` when declined.

- [x] **Step 1: Write the failing test** — create `tests/unsubscribe-confirm.test.ts` modeled on `tests/email.test.ts` (`GlobalRegistrator` from `@happy-dom/global-registrator`, dynamic import of the functions from `../src/email.js` after registration, stub `window.confirm`):

```ts
// confirmUnsubscribeRequest returns the stub's return value and names the domain
stub window.confirm → capture message, return true
element.dataset.unsubscribeDomain = "ml.example.com"
expect(confirmUnsubscribeRequest(element)).toBe(true); expect(captured).toContain("ml.example.com")
// declined form submit is prevented
form with data-unsubscribe-form + domain; initUnsubscribeConfirm(); window.confirm → false
dispatch submit → expect event.defaultPrevented === true
// accepted submit not prevented; second initUnsubscribeConfirm() does not double-bind
window.confirm → true, dispatch submit → defaultPrevented === false; call init twice, dispatch, confirm stub call count === 1
// declined middle-click on HTTPS link prevents the new-tab action
window.confirm → false, dispatch auxclick(button: 1) → defaultPrevented === true
```

- [x] **Step 2: Run test to verify it fails**

Run: `bun test tests/unsubscribe-confirm.test.ts`
Expected: FAIL — export not found.

- [x] **Step 3: Implement in `src/email.ts`**

Place `confirmUnsubscribeRequest` near `confirmEmptySend` (exported, same style) and `initUnsubscribeConfirm` near `initQuoteToggle`. Wire `initUnsubscribeConfirm()` in all three places `initQuoteToggle()` is called: the `bindHugerteEditor()` body, its `tab:activated` listener, and the `htmx:afterSwap` handler's `hasEmailDetail` branch.

- [x] **Step 4: Run tests and rebuild**

Run: `bun test tests/unsubscribe-confirm.test.ts && bun test tests/email.test.ts && bun run build`
Expected: all pass; `app/public/js/email.js` regenerated but ignored by Git via `.gitignore` (never hand-edited or force-added).

- [x] **Step 5: Commit**

```bash
git add src/email.ts tests/unsubscribe-confirm.test.ts docs/superpowers/plans/2026-12-26-email-unsubscribe-headers.md
git commit -m "feat(email): confirm dialog for header-based unsubscribe"
```
