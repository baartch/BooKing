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
$rawHeadersMigration = '2026-12-26_email_raw_headers.sql';
$check(in_array($rawHeadersMigration, $shipped, true), 'raw headers migration is shipped');
$rawHeadersSql = is_file(__DIR__ . '/../sql/migrations/' . $rawHeadersMigration)
    ? (string) file_get_contents(__DIR__ . '/../sql/migrations/' . $rawHeadersMigration)
    : '';
$check(str_contains($rawHeadersSql, 'ADD COLUMN raw_headers MEDIUMTEXT DEFAULT NULL'), 'migration adds raw headers column to existing email rows');

// --- schema.sql covers fresh installs ---
$schema = (string) file_get_contents(__DIR__ . '/../sql/schema.sql');
$check(str_contains($schema, 'CREATE TABLE schema_migrations'), 'schema.sql creates schema_migrations');
$check((bool) preg_match("/INSERT INTO schema_migrations.*2026-10-25_team_show_songs\.sql/s", $schema), 'schema.sql marks shipped migration applied');
$check(str_contains($schema, 'received_at_epoch BIGINT DEFAULT NULL'), 'fresh schema includes the source receive epoch');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $epochMigration . "')"), 'fresh schema marks the received timestamp migration applied');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $notesMigration . "')"), 'fresh schema marks the conversation notes migration applied');
$check(str_contains($schema, 'raw_headers MEDIUMTEXT DEFAULT NULL'), 'fresh schema includes the raw headers column');
$check(str_contains($schema, "INSERT INTO schema_migrations (name) VALUES ('" . $rawHeadersMigration . "')"), 'fresh schema marks the raw headers migration applied');

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All migration tests passed\n";
