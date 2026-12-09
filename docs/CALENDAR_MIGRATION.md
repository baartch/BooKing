# Calendar show datetime migration
## Subscription URL configuration

Before enabling dashboard URL generation, set `CALENDAR_CANONICAL_BASE_URL` in `config/config.php` to the installation's real public HTTPS origin and optional base path (for example, `https://calendar.example.org/booking`). The example config leaves it empty intentionally; URL generation must fail until this is configured. The app never derives subscription URLs from the request `Host` header.


This migration changes timed shows from a Zurich-local `show_date` + `show_time` pair to UTC `show_start_utc` + `show_end_utc`. Existing timed shows receive an end exactly two elapsed hours after the start. Existing all-day shows keep their date. The old `show_time` column is intentionally retained as recovery data.
Before release, use a configured HTTPS deployment to request a valid feed, then revoke its token and remove the user's team membership; each invalidated URL must return the same generic not-found response and no event data. Also verify the URL and token are absent from application, web-server, and reverse-proxy logs. The current implementation workspace has no production config or PDO MySQL driver, so these HTTP and log checks have not been performed here.


## Before upgrading

1. Schedule a maintenance window and take a verified database backup.
2. Temporarily restrict external app access at the web server or reverse proxy. Keep it restricted until the backfill and post-upgrade checks are complete; do not rely on a PHP maintenance-mode feature.
3. Obtain the new release archive and extract the complete release tree into a private staging directory outside the web root. Do not copy only the script `scripts/migrate_show_datetimes.php`: it requires sibling files `app/models/team/show_datetime.php` and `app/models/core/database.php`.
4. Copy the live installation's `config/config.php` into `<staging>/config/config.php` with restrictive permissions. The staged `database.php` resolves configuration relative to that release tree; this makes the script connect to the live database without moving or replacing live application files. Do not expose this staging tree through the web server.
5. From the staging directory root, run `php scripts/migrate_show_datetimes.php --check`. It prints the number of timed rows that can be converted without changing data. This check is for the pre-migration schema only and must not be rerun after the SQL migration. If it reports show IDs, inspect and resolve those specific legacy dates/times; ambiguous and nonexistent Europe/Zurich local times are never guessed. Re-run `--check` until it succeeds.
6. After a successful check, remove the staging copy of `config/config.php` and dispose of the private staging tree according to the installation's credential-handling policy.

## Upgrade and backfill

1. With external app access still restricted, use the normal updater. It applies the additive SQL migration before replacing application files. It makes `show_date` nullable, adds nullable UTC start/end fields and creates the subscription table; it does not discard legacy show data.
2. Immediately after the new files are installed, run `php scripts/migrate_show_datetimes.php --apply`. This re-reads and locks every show inside one transaction, validates all rows before writing, converts timed rows, and clears `show_date` only for converted timed rows. All-day show dates remain unchanged. The operation is safe to retry after a successful run.
3. Verify the number of migrated timed rows, ensure every timed row has both UTC fields and no `show_date`, and ensure every all-day row retains `show_date` with null UTC fields. Confirm the old `show_time` values remain available.
4. Verify show list, detail, edit, dashboard and database backup before restoring external app access.

If preflight or backfill fails, keep access restricted. A failed backfill rolls back its row updates; the earlier SQL DDL may not be transactional. Do not run the new app against unconverted timed rows. Resolve the reported IDs or restore/recover using the verified backup, then repeat checks before reopening.

No later release should drop `show_time` until this backfill has been verified on the installation and the recovery window has ended.

## iCalendar validation before release

The development workspace used to implement this feature has no standards-aware iCalendar parser installed. The serializer unit tests verify CRLF framing, property escaping, stable UIDs, UTC/date values, and UTF-8-safe folding, but they are not a substitute for parsing the feed with an independent implementation. Before production release, run the generated `.ics` through an RFC 5545-compatible parser and subscribe to it in Thunderbird; verify all-day dates, timed UTC values, event states, and refresh behavior. Do not treat parser or Thunderbird compatibility as verified until those checks are completed.
