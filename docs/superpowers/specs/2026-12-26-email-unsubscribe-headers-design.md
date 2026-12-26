# Email List-Unsubscribe & Raw Mail Headers — Design

Date: 2026-12-26
Status: builder-checked; awaiting final approval

## Intent

Users receive mailing-list mail (sometimes from suspicious senders) whose body
advertises an unsubscribe button that never works. The mail client renders mail
bodies inside a sandboxed iframe with `form-action 'none'` CSP
(`app/views/communication/email_detail.php`), so in-body unsubscribe forms are
deliberately neutralized — the sender's claim is misleading, not a client bug.

The standards-compliant mechanism is the `List-Unsubscribe` mail header, with
`List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058) for Gmail-style
one-click unsubscribe. The client currently never reads these headers. Goal:
honor what the header provides with an explicit Unsubscribe action in the mail
detail view, and expose the complete raw mail headers for inspection.

## Goals

- Capture the complete raw headers of every newly fetched message and store
  them as the single source of truth.
- Unsubscribe button in the mail detail action row that performs the action
  the header provides:
  - RFC 8058 one-click → server-side POST by the app
  - `mailto:` entry → compose form prefilled with address/subject
  - plain `https` entry → link opened in a new tab
- "Show headers" toggle in the mail detail to view the raw headers.

## Non-goals

- No backfill for already-stored messages (user decision). Header data exists
  only for messages fetched after this change.
- No list-view indicator for unsubscribe availability (can be added later;
  on-the-fly parsing of a page of rows is cheap).
- No automatic junking, blocking, or sender management.

## Anti-goals

- Never render or activate unsubscribe targets inside the sandboxed mail body.
- Never let the one-click POST reach private/internal network addresses (SSRF).
- Do not log full unsubscribe URLs (they contain tokens; log domain only).

## Decided design

### Storage

Follow the established column-migration convention (mirroring
`2026-11-15_email_received_at_epoch.sql`), which requires **three** files
because fresh installs never run migrations — they build from
`sql/schema.sql`, and the fetch task INSERTs with an explicit column list, so a
missing column there breaks every message ingest on a new install:

1. Migration `sql/migrations/2026-12-26_email_raw_headers.sql`:

```sql
ALTER TABLE email_messages
    ADD COLUMN raw_headers MEDIUMTEXT DEFAULT NULL AFTER message_id;
```

2. `sql/schema.sql`: add `raw_headers MEDIUMTEXT DEFAULT NULL` to
   `CREATE TABLE email_messages` and
   `INSERT INTO schema_migrations (name) VALUES ('2026-12-26_email_raw_headers.sql');`
   alongside the existing tracker rows.

3. `tests/migrations_test.php`: assertions in the established style —
   migration file contains the `ADD COLUMN`, fresh schema contains the column,
   tracker row present.

A single column. Derived values (http entry, mailto entry, one-click flag) are
parsed on demand from the raw headers — no duplicate state (user decision).

### Fetch — `app/controllers/tasks/fetch_emails.php`

- Call `imap_fetchheader($imap, (string) $uid, FT_UID)` alongside the existing
  per-message calls and store the result in `raw_headers`.
- If the call fails, store NULL and proceed — header capture must never fail
  the message ingest.
- Scrub malformed non-UTF-8 bytes before storage so an invalid header cannot
  fail the utf8mb4 message insert; retain valid UTF-8 and remaining header text.

### Parsing helper — `app/models/communication/mail_fetch_helpers.php`

Keep this parser pure and DB-independent beside the existing mail-header parsing helpers so its unit tests do not need an application DB config. `app/models/communication/email_helpers.php` requires this helper file, making it available to both the view and controller:

```php
extractUnsubscribeInfo(string $rawHeaders): array
// ['http' => ?string, 'mailto' => ?string, 'oneClick' => bool]
```

- Unfold continuation lines (lines starting with whitespace).
- Handle repeated `List-Unsubscribe` headers; collect all entries.
- Strip RFC 5322 comments `( ... )` from values outside angle-bracketed URIs; parentheses inside a URI are data.
- Ignore whitespace inside bracketed URIs after unfolding.
- Entries are angle-bracket delimited: `<https://…>`, `<mailto:…>`.
  First `https` entry → `http`; first `mailto:` entry → `mailto`.
- `oneClick` is true when a `List-Unsubscribe-Post` header equals
  `List-Unsubscribe=One-Click` (case-insensitive, after unfolding/trimming).
- Only `https` and `mailto` schemes are honored; anything else is ignored.
- Parse `mailto:` components per URI semantics: percent-decode without converting literal `+` to space; match `subject`/`body` keys case-insensitively and ignore non-scalar forms.

### Detail view — `app/views/communication/email_detail.php`

- In the action row (next to Reply/Forward/Mark unread/Delete), show an
  Unsubscribe button when `extractUnsubscribeInfo` yields any usable action:
  - one-click present → form POST to `app/controllers/email/unsubscribe.php`
    (CSRF + `email_id` + `mailbox_id` + the standard view params:
    `folder`, `sort`, `filter`, `page`, `tab`).
  - https entry without one-click → direct anchor, `target="_blank"`
    `rel="noopener noreferrer"`.
  - mailto entry → link to the compose flow, prefilled (see below).
- Confirm step before the one-click POST and the plain-link variant, showing
  the target domain (cheap insurance for suspicious senders). Must follow the
  no-inline-JS rule: implement via existing modal/confirm patterns or a small
  TypeScript addition in `src/` — builder's choice within that constraint.
- "Show headers" toggle: native `<details>` element (no JS needed) containing
  the raw headers in a `<pre>` block, placed under the metadata block. Rendered
  only when `raw_headers` is non-empty.

### Unsubscribe controller — `app/controllers/email/unsubscribe.php`

Follows the `mark_unread.php` pattern: POST only, `verifyCsrfToken()`,
session/`ensureMailboxAccess` + `fetchEmailMessageForMailbox` for access
control, redirect back to the email view with the standard view params. After
all session/DB checks, release the PHP session lock before DNS and outbound
network work.

One-click branch (only when `oneClick` is true and an `https` URL exists):

- Server-side POST with body `List-Unsubscribe=One-Click`,
  `Content-Type: application/x-www-form-urlencoded` (RFC 8058).
- SSRF guards: https scheme only, port 443 only, resolve the host and require
  all resolved addresses to be public (block loopback, private, link-local,
  reserved and special-use ranges; IPv6 must be in `2000::/3`), connect timeout
  ~10 s, do not follow redirects, read only enough of the response to determine
  the HTTP status, cap response reading. Apply a single absolute 10 s deadline
  to TLS/write/status-line processing; status-line reads must be non-blocking
  and bounded so trickle responses cannot extend the deadline.
- Transport choice: connect a native TCP socket to the first validated IP,
  then verify TLS certificate and hostname against the original URL host/SNI;
  never let an HTTP wrapper resolve the hostname again.
- Success → success notice; non-2xx or any failure → failure notice.
  Redirect-based notice mechanism consistent with existing email-area
  patterns (builder picks the cleanest fit, e.g. a view-param the
  communication view renders as a notice line).
- Validate the extracted URL with `extractUnsubscribeTarget` before sending
  or logging; invalid target → failure notice. Use its normalized validated host
  as the log domain, not a host parsed directly from the untrusted header URI.
- `logAction` with status and message id plus target domain only — never the
  full URL (it contains tokens).

Mailto branch: no POST happens; the view links into the compose flow. The
compose prefill in `app/controllers/email/view_data.php` (currently
`reply`/`forward` GET params populating `$composeValues`) gains a way to
prefill from a stored message's `mailto:` unsubscribe entry — parse the mailto
URL for address, `subject`, and `body` parameters. The user then sends the
mail themselves.

### After-effects

- After a successful one-click unsubscribe the message stays where it is;
  only a notice is shown (my call; user can move/delete manually).

## Constraints

- PHP 8.0+, no inline JS/CSS in PHP files; JS compiled from TypeScript in
  `src/` via `bun run build`; Bulma for styling.
- CSRF on all POST forms; existing security headers unchanged.
- Tests follow the existing patterns: PHP CLI test scripts in `tests/`
  (e.g. `tests/email_detail_isolation_test.php`) and `bun test` for TS.

## Test outline

- `tests/migrations_test.php`: migration-file assertion, fresh-schema column
  assertion, tracker-row assertion (established `received_at_epoch` style).
- `extractUnsubscribeInfo`: folded headers, repeated headers, comments,
  mixed `<https>`/`<mailto>` entries, one-click flag present/absent/case
  variants, no header at all.
- Fetch task: header stored when present, NULL-safe when `imap_fetchheader`
  fails (if the existing fetch-task tests make this practical).
- Controller: access control (foreign mailbox rejected), one-click POST path
  guarded (non-https refused), per existing controller test patterns if
  present.

## Left to the builder

- Exact redirect-notice mechanism in the email area.
- The one-click transport implementation is fixed as a native pinned socket with TLS host verification; no cURL dependency.
- Confirm-step implementation (existing modal vs `src/` TypeScript) within the
  no-inline-JS rule.
- Mailto prefill plumbing details in `view_data.php`.
