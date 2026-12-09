<?php
// Migration tests: pending computation, ordered application, failure
// isolation, baseline handling, schema.sql coverage.
// Catches: skipped versions never skip migrations, failing migration stops
// the run without applying later ones, fresh installs mark shipped
// migrations applied.

require_once __DIR__ . '/../app/models/install/install_helpers.php';
require_once __DIR__ . '/../app/models/update/migrations.php';

$failures = 0;
$check = function (bool $condition, string $label) use (&$failures) {
    if ($condition) {
        echo "✓ {$label}\n";
    } else {
        echo "✗ {$label}\n";
        $failures++;
    }
};

// --- pending computation (skipped versions still migrate) ---
$check(computePendingMigrations(['2026-10-25_a.sql', '2026-11-01_b.sql', '2026-11-02_c.sql'], ['2026-10-25_a.sql']) === ['2026-11-01_b.sql', '2026-11-02_c.sql'], 'pending computed around applied');
$check(computePendingMigrations(['a.sql', 'b.sql'], []) === ['a.sql', 'b.sql'], 'everything pending on baseline-less state');
$check(computePendingMigrations([], ['a.sql']) === [], 'no shipped migrations means nothing to do');
$check(computePendingMigrations(['a.sql'], ['a.sql', 'unknown.sql']) === [], 'unknown applied names ignored');

// --- statement splitting via the shared installer splitter ---
$fixtureSql = "-- comment line\nCREATE TABLE a (id INT);\n\nCREATE TABLE b (id INT);\n-- another comment\nINSERT INTO a VALUES (1);\n";
$statements = splitSqlStatements($fixtureSql);
$check(count($statements) === 3, 'three statements split');
$check($statements[0] === 'CREATE TABLE a (id INT)', 'first statement intact');

// --- ordered application with failure isolation ---
$todo = [
    '2026-10-25_a.sql' => ['CREATE TABLE a (id INT)'],
    '2026-11-01_b.sql' => ['CREATE TABLE b (id INT)'],
    '2026-11-02_c.sql' => ['CREATE TABLE c (id INT)'],
];
$executed = [];
$recorded = [];
$exec = static function (string $statement) use (&$executed): void {
    $executed[] = $statement;
    if (str_contains($statement, 'TABLE b')) {
        throw new RuntimeException('syntax error near b');
    }
};
$record = static function (string $name) use (&$recorded): void {
    $recorded[] = $name;
};
$threw = false;
try {
    applyMigrationsToPdo($todo, $exec, $record);
} catch (RuntimeException $error) {
    $threw = str_contains($error->getMessage(), '2026-11-01_b.sql');
}
$check($threw, 'failing migration throws with its filename');
$check($recorded === ['2026-10-25_a.sql'], 'earlier migration recorded, later ones not applied');
$check(count($executed) === 2, 'execution stopped at the failure');

$okRecorded = [];
$okApplied = applyMigrationsToPdo($todo, static function (): void {
}, static function (string $name) use (&$okRecorded): void {
    $okRecorded[] = $name;
});
$check($okApplied === ['2026-10-25_a.sql', '2026-11-01_b.sql', '2026-11-02_c.sql'], 'all applied in order on success');
$check($okRecorded === $okApplied, 'each applied migration recorded');

// --- baseline on pre-tracker installs ---
// Only migrations that shipped WITH the updater (v0.2.0) may be baselined:
// their effect is already in every pre-tracker schema and they are not
// replay-safe (they DROP keys those installs never had). Anything shipped
// later must execute, even on a first updater run.
$check(MIGRATIONS_SHIPPED_WITH_TRACKER === ['2026-10-25_team_show_songs.sql'], 'tracker shipped list is frozen at v0.2.0');
$check(computeBaselineMigrations(['2026-10-25_team_show_songs.sql', '2026-10-26_team_shows_entrance_fee.sql']) === ['2026-10-25_team_show_songs.sql'], 'baseline covers only migrations that shipped with the tracker');
$check(computeBaselineMigrations(['2026-10-26_team_shows_entrance_fee.sql']) === [], 'later migrations are never baselined');
$check(computeBaselineMigrations(['2026-11-05_e2e.sql']) === [], 'unknown migrations are never baselined');
$check(computeBaselineMigrations([]) === [], 'nothing shipped baselines nothing');

// --- shipped migrations on disk ---
$shipped = shippedMigrationNames(__DIR__ . '/../sql/migrations');
$check(in_array('2026-10-25_team_show_songs.sql', $shipped, true), 'shipped migration listed');
$check($shipped === array_values($shipped), 'shipped names sorted');
$epochMigration = '2026-11-15_email_received_at_epoch.sql';
$check(in_array($epochMigration, $shipped, true), 'received timestamp epoch migration is shipped');
$epochMigrationSql = is_file(__DIR__ . '/../sql/migrations/' . $epochMigration)
    ? (string) file_get_contents(__DIR__ . '/../sql/migrations/' . $epochMigration)
    : '';
$check(str_contains($epochMigrationSql, 'ADD COLUMN received_at_epoch BIGINT DEFAULT NULL'), 'migration adds a nullable source epoch to existing email rows');
$notesMigration = '2026-11-17_conversation_notes.sql';
$check(in_array($notesMigration, $shipped, true), 'conversation notes migration is shipped');

// --- schema.sql covers fresh installs ---
$schema = (string) file_get_contents(__DIR__ . '/../sql/schema.sql');
$check(str_contains($schema, 'CREATE TABLE schema_migrations'), 'schema.sql creates schema_migrations');
$check((bool) preg_match("/INSERT INTO schema_migrations.*2026-10-25_team_show_songs\.sql/s", $schema), 'schema.sql marks shipped migration applied');
$check(str_contains($schema, 'received_at_epoch BIGINT DEFAULT NULL'), 'fresh schema includes the source receive epoch');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $epochMigration . "')"), 'fresh schema marks the received timestamp migration applied');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $notesMigration . "')"), 'fresh schema marks the conversation notes migration applied');
$calendarMigration = '2026-12-09_calendar_subscription.sql';
$calendarMigrationPath = __DIR__ . '/../sql/migrations/' . $calendarMigration;
$calendarMigrationSql = is_file($calendarMigrationPath) ? (string) file_get_contents($calendarMigrationPath) : '';
$check(in_array($calendarMigration, $shipped, true), 'calendar subscription migration is shipped');
$check(str_contains($calendarMigrationSql, 'show_start_utc') && str_contains($calendarMigrationSql, 'show_end_utc'), 'calendar migration adds nullable UTC show instants');
$check(str_contains($calendarMigrationSql, 'CREATE TABLE IF NOT EXISTS calendar_subscriptions') && str_contains($calendarMigrationSql, 'token_hash CHAR(64)') && str_contains($calendarMigrationSql, 'UNIQUE KEY uniq_calendar_subscription_user_team (user_id, team_id)'), 'calendar migration creates unique hashed per-team subscriptions idempotently');
$calendarCreatePosition = strpos($calendarMigrationSql, 'CREATE TABLE IF NOT EXISTS calendar_subscriptions');
$calendarAlterPosition = strpos($calendarMigrationSql, 'ALTER TABLE team_shows');
$check($calendarCreatePosition !== false && $calendarAlterPosition !== false && $calendarCreatePosition < $calendarAlterPosition, 'calendar table creation runs before show ALTER for safer retry after partial DDL');
$check(str_contains($calendarMigrationSql, 'ON DELETE CASCADE') && str_contains($calendarMigrationSql, 'MODIFY COLUMN show_date DATE DEFAULT NULL') && !str_contains($calendarMigrationSql, 'DROP COLUMN show_time'), 'calendar migration preserves legacy show time and cascades subscription cleanup');
$showsTableStart = strpos($schema, 'CREATE TABLE team_shows (');
$calendarTableStart = strpos($schema, 'CREATE TABLE calendar_subscriptions (');
$showsIndex = $showsTableStart !== false ? strpos($schema, 'INDEX idx_team_shows_team_date', $showsTableStart) : false;
$showsEnd = $showsTableStart !== false ? strpos($schema, ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;', $showsTableStart) : false;
$check($showsTableStart !== false && $showsIndex !== false && $showsEnd !== false && $calendarTableStart !== false && $showsIndex < $showsEnd && $showsEnd < $calendarTableStart, 'fresh schema closes team_shows before declaring calendar_subscriptions');
$check(str_contains($schema, 'show_start_utc DATETIME DEFAULT NULL') && str_contains($schema, 'show_end_utc DATETIME DEFAULT NULL'), 'fresh schema contains nullable UTC show instants');
$check(str_contains($schema, 'CREATE TABLE calendar_subscriptions') && str_contains($schema, 'token_hash CHAR(64)'), 'fresh schema contains calendar subscriptions');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $calendarMigration . "')"), 'fresh schema marks the calendar migration applied');

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All migration tests passed\n";
