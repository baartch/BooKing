# Calendar show datetime migration

This migration changes timed shows from a Zurich-local `show_date` + `show_time` pair to UTC `show_start_utc` + `show_end_utc`. Existing timed shows receive an end exactly two elapsed hours after the start. Existing all-day shows keep their date. The old `show_time` column is intentionally retained as recovery data.

## Subscription URL configuration

Before enabling dashboard URL generation, set `CALENDAR_CANONICAL_BASE_URL` in `config/config.php` to the installation's real public HTTPS origin and optional base path (for example, `https://calendar.example.org/booking`). The example config leaves it empty intentionally; URL generation must fail until this is configured. The app never derives subscription URLs from the request `Host` header.

The feed's HTTPS check uses the existing `isSecureConnection()` helper, which accepts `X-Forwarded-Proto: https`. If TLS terminates at a proxy, configure that proxy to strip any client-supplied `X-Forwarded-Proto` and set the header itself; block direct plaintext access to the origin. Do not enable subscriptions unless this trust boundary is enforced.

## Subscription URL log protection

The feed URL contains a bearer token in its query string. Do not enable subscriptions in production until every web server, load balancer, reverse proxy, and error log has been configured not to record query arguments for this endpoint. `Referrer-Policy: no-referrer` and application code prevent some leaks, but `.htaccess` cannot change Apache or proxy log formats.

For Apache, replace—not supplement—the virtual host's existing access log format with a query-free format. `%U` logs the path only; do not use `%r` or `%q` for the feed request:

```apache
LogFormat "%h %l %u %t \"%m %U %H\" %>s %b" calendar_no_query
CustomLog ${APACHE_LOG_DIR}/access.log calendar_no_query
```

For Nginx, log `$uri` rather than `$request`, `$request_uri`, or `$args`:

```nginx
log_format calendar_no_query '$remote_addr - $remote_user [$time_local] "$request_method $uri $server_protocol" $status $body_bytes_sent';
access_log /var/log/nginx/access.log calendar_no_query;
```

Apply equivalent query-free formats at each reverse proxy and load balancer; do not use raw request-line variables such as `$request`, `$request_uri`, `%r`, or `%q`. For Apache, a request-line-free error format can start with `ErrorLogFormat "[%t] [%l] [pid %P] %M"`; audit module messages for embedded request targets as well. Nginx error logs cannot be reformatted; if they can include the feed request target, either send them through a redaction-capable collector or suppress error logging for this exact location while preserving the existing FastCGI handling:

```nginx
location = /booking/app/controllers/calendar/feed.php {
    access_log off;
    error_log /dev/null emerg;
    # Preserve the installation's existing FastCGI include/pass directives here.
}
```

This suppresses per-request diagnostics for that location. If that tradeoff is unacceptable, use a tested redaction-capable collector instead. Audit PHP-FPM and upstream error logs too; the application endpoint returns fixed errors and does not log the token, but server modules may log request targets. Do not enable subscriptions until every configured access and error log is known to omit or redact query arguments.

### Token-safe verification

Use a quiet shell with tracing disabled. `read -s` avoids echoing the test URL, and passing a curl config over stdin keeps it out of curl's argument list; send the response body to `/dev/null` and print only the status:

```bash
set +x
read -r -s -p 'Test feed URL: ' CALENDAR_URL
printf '\n'
curl --config - --output /dev/null --silent --show-error --write-out 'HTTP %{http_code}\n' <<EOF
url = "$CALENDAR_URL"
EOF
unset CALENDAR_URL
```

To scan plain and compressed logs without printing or putting the token in a process argument, read it silently into a shell variable and write it to a mode-600 temporary pattern file. Replace the log paths with every existing access/error log for the app and its proxies; do not leave unmatched wildcards in the command. Exit status `0` means a token was found (fail), `1` means no match (pass), and `2` or more means the scan is unverified (fail):

```bash
set +x
umask 077
PATTERN_FILE=$(mktemp) || exit 1
cleanup() { rm -f "$PATTERN_FILE"; unset CALENDAR_TOKEN; }
trap cleanup EXIT HUP INT TERM
read -r -s -p 'Test token: ' CALENDAR_TOKEN
printf '\n'
cat > "$PATTERN_FILE" <<EOF
$CALENDAR_TOKEN
EOF
if grep -Fqf "$PATTERN_FILE" /var/log/apache2/access.log /var/log/apache2/error.log; then scan_status=0; else scan_status=$?; fi
case "$scan_status" in
  0) printf 'FAIL: token found in plain logs\n'; exit 1 ;;
  1) printf 'PASS: token absent from plain logs\n' ;;
  *) printf 'UNVERIFIED: could not read every plain log\n'; exit 1 ;;
esac
if zgrep -Fqf "$PATTERN_FILE" /var/log/apache2/access.log.1.gz /var/log/apache2/error.log.1.gz; then scan_status=0; else scan_status=$?; fi
case "$scan_status" in
  0) printf 'FAIL: token found in rotated logs\n'; exit 1 ;;
  1) printf 'PASS: token absent from rotated logs\n' ;;
  *) printf 'UNVERIFIED: could not read every rotated log\n'; exit 1 ;;
esac
rm -f "$PATTERN_FILE"
unset CALENDAR_TOKEN
```

Do not enable shell tracing, paste the token into a command argument, or print it in test output. Repeat this check after both a successful feed request and a generic invalid-token response, covering current and rotated logs for the web server, PHP-FPM, reverse proxy, and load balancer.


Before release, use a configured HTTPS deployment to request a valid feed, then revoke its token and remove the user's team membership; each invalidated URL must return the same generic not-found response and no event data. Also verify the URL and token are absent from application, web-server, and reverse-proxy logs. The current implementation workspace has no production config or PDO MySQL driver, so these HTTP and log checks have not been performed here.


## Before upgrading

1. Schedule a maintenance window and take a verified database backup.
2. Temporarily restrict external app access at the web server or reverse proxy. Keep it restricted until the backfill and post-upgrade checks are complete; do not rely on a PHP maintenance-mode feature.
3. Obtain the new release archive and extract the complete release tree into a private staging directory outside the web root. Do not copy only the script `scripts/migrate_show_datetimes.php`: it requires sibling files `app/models/team/show_datetime.php` and `app/models/core/database.php`.
4. Copy the live installation's `config/config.php` into `<staging>/config/config.php` with restrictive permissions. The staged `database.php` resolves configuration relative to that release tree; this makes the script connect to the live database without moving or replacing live application files. Do not expose this staging tree through the web server.
5. From the staging directory root, run `php scripts/migrate_show_datetimes.php --check`. It prints the number of timed rows that can be converted without changing data. This check is for the pre-migration schema only and must not be rerun after the SQL migration. If it reports show IDs, inspect and resolve those specific legacy dates/times; ambiguous and nonexistent Europe/Zurich local times are never guessed. Re-run `--check` until it succeeds.
6. After a successful check, remove the staging copy of `config/config.php` and dispose of the private staging tree according to the installation's credential-handling policy. If you abandon the preflight before upgrading, remove the staging copy immediately as well.

## Upgrade and backfill

1. With external app access still restricted, use the normal updater. It applies the additive SQL migration before replacing application files. It makes `show_date` nullable, adds nullable UTC start/end fields and creates the subscription table; it does not discard legacy show data.
2. Immediately after the new files are installed, run `php scripts/migrate_show_datetimes.php --apply`. This re-reads and locks every show inside one transaction, validates all rows before writing, converts timed rows, and clears `show_date` only for converted timed rows. All-day show dates remain unchanged. The operation is safe to retry after a successful run.
3. Verify the number of migrated timed rows, ensure every timed row has both UTC fields and no `show_date`, and ensure every all-day row retains `show_date` with null UTC fields. Confirm the old `show_time` values remain available.
4. Verify show list, detail, edit, dashboard and database backup before restoring external app access.

The new app checks every show-read and show-write path for a valid date-only or complete UTC schedule. If `--apply` is skipped or rolls back, show and calendar requests fail closed instead of displaying legacy timed rows as all-day; rerun the backfill successfully before reopening.

If preflight or backfill fails, keep access restricted. A failed backfill rolls back its row updates; the earlier SQL DDL may not be transactional. Do not run the new app against unconverted timed rows. Resolve the reported IDs or restore/recover using the verified backup, then repeat checks before reopening.

## Recovering from partial SQL DDL

The updater records a migration only after every statement succeeds. DDL may already be committed when a later statement fails; do not blindly rerun the updater, because the show columns might already exist.

1. Keep app access restricted and take another backup/snapshot before repair.
2. Inspect `information_schema.columns` for `show_date`, `show_start_utc`, and `show_end_utc` on `team_shows`, and inspect `SHOW CREATE TABLE calendar_subscriptions`.
3. Compare the actual definitions with `sql/migrations/2026-12-09_calendar_subscription.sql` and the fresh schema. Apply only missing DDL manually; the migration creates `calendar_subscriptions` with `IF NOT EXISTS`, but `ALTER TABLE` column additions are not portable/idempotent across MySQL versions.
4. Only after every expected column, nullability, unique key, and foreign key is verified, record the completed migration so the updater can continue replacing files:

```sql
INSERT IGNORE INTO schema_migrations (name) VALUES ('2026-12-09_calendar_subscription.sql');
```

5. Rerun the updater, install the new application files, run the `--apply` backfill, and verify the schedule invariant before restoring access. If you cannot confidently reconcile the partial DDL, restore the verified backup and repeat from the staging preflight instead of guessing.

No later release should drop `show_time` until this backfill has been verified on the installation and the recovery window has ended.

## iCalendar validation before release

The development workspace used to implement this feature has no standards-aware iCalendar parser installed. The serializer unit tests verify CRLF framing, property escaping, stable UIDs, UTC/date values, and UTF-8-safe folding, but they are not a substitute for parsing the feed with an independent implementation. Before production release, run the generated `.ics` through an RFC 5545-compatible parser and subscribe to it in Thunderbird; verify all-day dates, timed UTC values, event states, and refresh behavior. Do not treat parser or Thunderbird compatibility as verified until those checks are completed.
