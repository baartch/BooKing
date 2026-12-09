# Read-only Team Calendar Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans for inline execution, or superpowers:subagent-driven-development if explicitly authorized. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Publish secure, read-only per-team iCalendar subscriptions containing shows and dated tasks, with timed show start/end stored in UTC.

**Architecture:** Keep BooKing as the source of truth. Add a token-authenticated iCalendar endpoint and dashboard subscription controls, while extending the show model and UI to represent either date-only events or UTC start/end instants. Use an additive SQL migration plus a PHP backfill while app access is temporarily restricted, because the existing updater executes SQL migrations before installing the new code.

**Tech Stack:** PHP 8.0+, MariaDB/MySQL, TypeScript, Bun, HTMX, existing dashboard and test helpers.

**Spec:** `docs/superpowers/specs/2026-12-09-read-only-calendar-design.md`

## Global Constraints

- Never edit compiled JavaScript directly; edit `src/` and run `bun run build`.
- No inline CSS or JS in PHP. Use existing table partials where applicable.
- No commits unless the user explicitly requests one. Preserve unrelated changes.
- A subscription is a secret bearer URL: HTTPS only, hashed at rest, revocable and valid only while the user exists and remains a team member. Never log the URL or token.
- Browser-detected IANA time zone is required for timed input; no manual selector. Date-only tasks/shows never undergo time-zone conversion.
- Timed shows require start and end with end strictly after start. The migration alone assigns two hours to existing timed shows.
- Feed window: preceding calendar year through all future dates; exclude canceled shows and undated/template tasks.
- Keep legacy data during backfill and verify it before any later cleanup. Do not assume SQL DDL is transactional.

## Review Focus

- Zurich's spring gap and autumn overlap: detect both before migrating, report IDs and abort without changing data (Task 2).
- A timed show ending across midnight or a date-only task near a time-zone boundary: preserve its actual instant or calendar date (Tasks 3–5).
- A user changes team membership or regenerates a token: the old URL immediately fails without exposing data (Task 6).
- Client text containing Unicode, line breaks, commas, semicolons and backslashes: output remains valid iCalendar with safe folding (Task 7).
- Reverse proxies or web servers logging a request target: subscription tokens must not reach access/error logs (Task 8).

---

### Task 1: Schema and conversion primitives

**Files:**
- Create: `app/models/team/show_datetime.php`, `sql/migrations/2026-12-09_calendar_subscription.sql`, `tests/show_datetime_test.php`
- Modify: `sql/schema.sql`, `tests/migrations_test.php`

**Interfaces:**
- Produces: `parseShowLocalDateTime(string $local, string $zone): DateTimeImmutable` returning UTC or throwing `InvalidArgumentException`; `validateShowSchedule(?string $date, ?string $startUtc, ?string $endUtc): bool`.
- Produces: nullable `team_shows.show_start_utc` and `show_end_utc` as UTC `DATETIME`; nullable `show_date` after migration; retain legacy `show_time` until a separately verified cleanup. Add `calendar_subscriptions` with `user_id`, `team_id`, unique `(user_id, team_id)`, unique 64-char SHA-256 hash, foreign keys and cascading deletion.

- [x] **Step 1: Write failing tests.** In `tests/show_datetime_test.php`, assert Zurich `2027-05-10 18:00` converts to `2027-05-10 16:00:00`, New York `2027-05-10 18:00` converts to `22:00:00`, and malformed zone, invalid date, Zurich `2027-03-28 02:30` and `2027-10-31 02:30` throw. Assert date-only and ordered start/end are valid; both representations, missing end and end not later than start are invalid. In `tests/migrations_test.php`, assert migration discovery and fresh-schema migration markers and columns.
- [x] **Step 2: Run failing tests.** Run `php tests/show_datetime_test.php` and `php tests/migrations_test.php`; expect missing helper/schema assertions to fail.
- [x] **Step 3: Implement primitives and additive schema.** Implement the interfaces in `app/models/team/show_datetime.php`. Detect gaps and overlaps by evaluating candidate UTC offsets from IANA transitions and accepting exactly one UTC candidate that round-trips to the submitted local wall time. Add the schema/migration and subscription table without dropping legacy fields or backfilling with database time-zone tables. Update fresh-schema migration markers.
- [x] **Step 4: Verify.** Run `php tests/show_datetime_test.php` and `php tests/migrations_test.php`; both must exit 0.

### Task 2: Safe Zurich data migration

**Files:**
- Create: `scripts/migrate_show_datetimes.php`, `tests/show_datetime_migration_test.php`, `docs/CALENDAR_MIGRATION.md`
- Modify: `app/models/team/show_datetime.php` if needed.

**Interfaces:**
- Consumes: Task 1 date/time parser and new columns.
- Produces: CLI `php scripts/migrate_show_datetimes.php --check` for read-only preflight, and `php scripts/migrate_show_datetimes.php --apply` for transactional backfill after the schema migration. Both report offending show IDs without exposing notes.

- [x] **Step 1: Write failing tests.** In `tests/show_datetime_migration_test.php`, assert preflight reports a gap and overlap with IDs and writes nothing; normal Zurich `2027-05-10 18:00` becomes start `16:00`, end `18:00` UTC; an all-day show retains its date; running apply twice does not alter migrated data; a failing row leaves all rows unchanged.
- [x] **Step 2: Run failing test.** Run `php tests/show_datetime_migration_test.php`; expect missing migration entry points.
- [x] **Step 3: Implement migration.** Preflight every legacy timed row using Task 1. On apply, refuse any invalid row before writes, lock and recheck rows in one InnoDB transaction, fill both UTC fields, then clear `show_date` only on migrated timed rows. Keep `show_time` as recovery data; never overwrite migrated rows. Explicitly identify and abort inconsistent partially migrated rows. Require application maintenance mode throughout deployment to prevent concurrent writes. The new app must fail closed on show reads and writes while any row has an invalid or unconverted schedule representation.
- [x] **Step 4: Document exact release sequence.** In `docs/CALENDAR_MIGRATION.md`: back up DB; temporarily restrict app access at the web server (do not assume an existing maintenance-mode feature); obtain the new script before upgrade and run `--check` against the legacy schema; resolve reported rows manually; use the unchanged updater to run the SQL migration before replacing application files; immediately run `--apply` with the new release installed; verify counts, UTC conversions and app before reopening. If preflight or backfill fails, keep access restricted and restore/recover from backup as appropriate. Document that DDL cannot be assumed rollbackable and that legacy fields are intentionally retained.
- [ ] **Step 5: Verify.** Run `php tests/show_datetime_migration_test.php` and `php tests/migrations_test.php`; both exit 0. Exercise preflight and apply against disposable MariaDB/MySQL using an actual pre-upgrade schema, including interrupted/retry and fresh install.

### Task 3: Show creation, editing and time-zone display

**Files:**
- Create: `src/show-datetime.ts`, `tests/show-datetime.test.ts`
- Modify: `app/controllers/team/shows_save.php`, `app/controllers/team/index.php`, `app/views/team/shows/form.php`, `app/views/team/shows/shows.php`, `app/views/team/shows/detail.php`, `app/views/team/shows/list.php`, `tests/team_shows_state_test.php` and related show tests.

**Interfaces:**
- Consumes: Task 1 validation and UTC columns.
- Produces: show form posts `show_date`, `show_start_time`, `show_end_date`, `show_end_time`, and `browser_timezone`; all-day input posts no times. Server independently validates zone and wall times, converts with `parseShowLocalDateTime`, and persists only the appropriate representation.

- [x] **Step 1: Write failing tests.** PHP tests assert all-day create/edit keeps its date; timed show requires a valid end, rejects gaps/overlaps and spoofed invalid zone, accepts cross-midnight end, and saves UTC start/end; an unchanged show edited in another zone preserves its UTC instants. Bun tests assert the IANA zone comes from `Intl.DateTimeFormat().resolvedOptions().timeZone`, appears next to the editing fields, and missing zone blocks timed submission but not all-day submission.
- [x] **Step 2: Run failing tests.** Run `php tests/team_shows_state_test.php` and `bun test tests/show-datetime.test.ts`; expect failed assertions or missing module.
- [x] **Step 3: Implement form and storage.** Add start/end inputs, end date, zone display and hidden zone to existing forms. Convert submitted local values on the server, validate start/end, preserve form errors and CSRF handling, and never default a new show's duration. Emit UTC values in safe data attributes and use external TypeScript to render/edit them in the detected browser zone. Retain normal all-day date display.
- [x] **Step 4: Verify.** Run `php tests/team_shows_state_test.php`, `bun test tests/show-datetime.test.ts`, `bun run build`; all must exit 0. Exercise both full-page and HTMX form flows.

### Task 4: Update existing show consumers and dashboard calendar

**Files:**
- Modify: `app/models/team/shows.php`, `app/models/dashboard/calendar_helpers.php`, `app/controllers/dashboard/calendar-events.php`, `src/dashboard-calendar.ts`, `app/models/core/link_search.php`, `app/models/core/link_helpers.php`, `app/models/team/show_songs.php`, `app/views/team/songs/detail.php`, `app/models/team/suisa.php`, `app/controllers/team/shows_suisa.php`, and any additional consumers found by searching `show_date|show_time`.
- Test: `tests/dashboard_calendar_test.php`, `tests/dashboard-calendar.test.ts`, existing show, link, song and SUISA tests.

**Interfaces:**
- Consumes: Task 1 schedule representation; Task 3 browser-zone detection.
- Produces: dashboard JSON with all-day `start` date or timed ISO UTC `start` and `end`; range filtering uses the caller's detected zone to form UTC boundaries while keeping date-only comparisons as dates.

- [x] **Step 1: Write failing tests.** Assert dashboard excludes canceled shows, preserves task dates, sends UTC start/end for timed shows, includes events crossing a visible range boundary, and displays times in the browser zone. Assert show list, linked show/search, song view and SUISA export still have a date for timed shows; test an instant that falls on different calendar dates in Zurich and New York.
- [x] **Step 2: Run failing tests.** Run `php tests/dashboard_calendar_test.php` and `bun test tests/dashboard-calendar.test.ts`; expect timed representation/range assertions to fail.
- [x] **Step 3: Update consumers.** Select both UTC fields everywhere needed. Send browser zone with dashboard range and SUISA requests, validate it server-side, and render local dates in the requesting browser's zone; do not treat a UTC date substring as a local date. Make date filtering/sorting work for mixed all-day and timed shows, including range overlap and cross-midnight shows. Pass UTC instants as data for client-side local display where server-rendered paths lack zone context. Preserve date-only output for all-day shows.
- [x] **Step 4: Verify.** Ran `php tests/dashboard_calendar_test.php`, `bun test tests/dashboard-calendar.test.ts`, `bun run build`, and affected show/link/song/SUISA PHP tests. Inspected remaining `show_date|show_time` uses; task due-date uses remain unchanged. `linked_objects_views_test.php` still has one unrelated task-form assertion failure (see execution ledger).

### Task 5: Feed data and iCalendar serialization

**Files:**
- Create: `app/models/calendar/ical.php`, `app/models/calendar/feed.php`, `tests/calendar_ical_test.php`
- Modify: `app/models/dashboard/calendar_helpers.php` only where sharing team-scoped queries is practical without imposing a client-supplied finite end date.

**Interfaces:**
- Produces: `fetchTeamCalendarItems(PDO $pdo, int $teamId, DateTimeImmutable $now): array`; `renderTeamICalendar(array $items, string $teamName, string $uidNamespace, string $baseUrl): string`.
- Items include kind, database ID, title, description, venue/state where relevant, date or UTC start/end, and updated timestamp. UID is `<kind>-<id>@<persistent-installation-namespace>`; namespace is a generated installation identifier stored once in `settings`, not a token, team name or request Host header.

- [x] **Step 1: Write failing tests.** In `tests/calendar_ical_test.php`, assert a fixture with an all-day show, timed cross-midnight show and task yields stable distinct UIDs, UTC `DTSTART`/`DTEND`, exclusive next-day DATE end, tentative/confirmed statuses, name/venue/notes, valid absolute detail URLs, CRLF and UTF-8-safe 75-octet folding with escaped comma/semicolon/backslash/newline. Assert canceled/undated/template exclusion, inclusive one-calendar-year boundary and future events decades ahead.
- [x] **Step 2: Run failing test.** Run `php tests/calendar_ical_test.php`; expect undefined functions.
- [x] **Step 3: Implement data and serializer.** Query by authenticated team using parameterized SQL; use Zurich date for deterministic rolling date-only cutoff and the corresponding UTC instant for timed events. Generate stable UIDs independent of subscription regeneration. Use configured canonical HTTPS origin, not the untrusted request Host, for absolute URLs. Emit complete VCALENDAR/VEVENT, `DTSTAMP`, `LAST-MODIFIED`, valid text encoding and RFC-compliant folded lines.
- [ ] **Step 4: Verify.** `php tests/calendar_ical_test.php` passes, but an independent RFC 5545 parser and Thunderbird subscription check remain outstanding; keep this step open until the documented pre-release checks in `docs/CALENDAR_MIGRATION.md` pass.

### Task 6: Token lifecycle and authenticated feed endpoint

**Files:**
- Create: `app/models/calendar/subscriptions.php`, `app/controllers/calendar/feed.php`, `tests/calendar_subscription_test.php`
- Modify: configuration example only as needed for canonical HTTPS origin.

**Interfaces:**
- Produces: `generateCalendarSubscription(PDO $pdo, int $userId, int $teamId): string`, `revokeCalendarSubscription(PDO $pdo, int $userId, int $teamId): void`, `resolveCalendarSubscription(PDO $pdo, string $token): ?array` containing `userId` and `teamId` only after checking current membership and user existence.
- Consumes: Task 5 feed interfaces.

- [x] **Step 1: Write failing tests.** Assert 32 random bytes yield different URL-safe tokens, only SHA-256 hashes are stored, malformed/unknown tokens return no data, regeneration and revocation invalidate the old token immediately, removing membership or deleting user/team denies access, and one user's token cannot expose another team's data. Assert error responses and captured application logs contain no token.
- [x] **Step 2: Run failing test.** Run `php tests/calendar_subscription_test.php`; expect missing functions.
- [x] **Step 3: Implement token storage and endpoint.** Check membership on create and on every fetch; atomically replace each user/team token hash; validate token syntax and hash, return generic 404 for invalid credentials, `text/calendar; charset=utf-8` for valid requests. Do not include session auth redirects, token in error messages, or cache shared event data. Do not call the existing `auth/check.php` from the feed. Serve only HTTPS using deployment configuration and reject insecure URL generation.
- [ ] **Step 4: Verify.** Unit tests `php tests/calendar_subscription_test.php` and `php tests/calendar_ical_test.php` pass. Real HTTPS requests for valid, revoked and membership-removed tokens remain unverified because this workspace has no `config/config.php` or PDO MySQL driver; perform them on a configured disposable deployment before release.

### Task 7: Dashboard controls

**Files:**
- Create: `app/controllers/dashboard/calendar-subscription.php`, `src/calendar-subscription.ts`, `tests/calendar-subscription.test.ts`
- Modify: `app/controllers/dashboard/index.php`, `app/views/dashboard/index.php`, `tests/dashboard_calendar_test.php`.

**Interfaces:**
- Consumes: Task 6 token functions.
- Produces: authenticated, CSRF-protected generate/regenerate/revoke actions and an HTTPS URL for the generated token, revealed only in that response.

- [x] **Step 1: Write failing tests.** Assert controls render below calendar, single team is selected automatically, multiple teams require a selection, unauthorized teams and invalid CSRF cannot generate/revoke, copy receives the exact newly generated URL, the token is not present in later page loads, and regeneration/revocation require confirmation. Assert URL instructions identify Thunderbird subscription rather than import.
- [x] **Step 2: Run failing tests.** Ran both named tests before implementation; the dashboard controls/actions were absent.
- [x] **Step 3: Implement controls.** Reuse `fetchUserTeams`, existing CSRF/session conventions and HTMX patterns; add external TypeScript for copy and confirmation, accessible error/status text, and a visible regenerate/revoke state per team. Prevent caching or accidental exposure of the one-time URL, and never log it. Do not regenerate merely by viewing the dashboard.
- [x] **Step 4: Verify.** `php tests/dashboard_calendar_test.php`, `php tests/calendar_subscription_test.php`, `bun test tests/calendar-subscription.test.ts`, and `bun run build` pass; one-team and multi-team flows are exercised by view and UI tests. Live HTTPS behavior remains a Task 8 release gate.

### Task 8: Deployment security and end-to-end verification

**Files:**
- Modify: `docs/CALENDAR_MIGRATION.md`; web-server deployment examples if present.
- Test: `tests/calendar_subscription_test.php` and complete existing suites.

**Interfaces:**
- Consumes: all previous tasks; no new runtime API.

- [x] **Step 1: Add failure-focused tests.** Assert a malicious Host header does not alter generated URLs; `http` canonical origin cannot issue a URL; feed errors do not echo secrets; show UIDs remain unchanged after token regeneration and show edits.
- [x] **Step 2: Verify failure-focused tests.** Ran `php tests/calendar_subscription_test.php` and `php tests/calendar_ical_test.php`; their Host, token-free error, and stable-UID assertions pass (these guards were implemented in earlier tasks, so no new production fix was required).
- [x] **Step 3: Close operational gaps.** Document concrete Apache/proxy access- and error-log redaction or endpoint-specific logging suppression for the deployed configuration, plus verification commands that never print the token. Application settings cannot guarantee upstream log redaction: do not enable subscriptions in production until every proxy and web server has been checked. Document URL secrecy, Thunderbird polling, regeneration, migration, and the date-window consequence.
- [ ] **Step 4: Verify complete behavior.** Run all PHP test scripts using the project's established runner where available, `bun test`, and `bun run build`; record exact results. On a disposable HTTPS deployment with migrated legacy data, subscribe in Thunderbird, verify shows/tasks and a non-Zurich zone, edit a show in BooKing and refresh, cancel/delete one, then revoke/regenerate and remove membership. Inspect configured web/proxy logs for the test token without printing it. Record any unavailable external dependency or manual test as unverified.
