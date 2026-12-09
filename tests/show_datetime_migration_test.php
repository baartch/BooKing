<?php
// Legacy show-time migration tests use a PDO fixture so rollback, idempotence
// and write-free preflight behavior are verified without a live DB.

require_once __DIR__ . '/../app/models/team/show_datetime.php';
$scriptPath = __DIR__ . '/../scripts/migrate_show_datetimes.php';
if (is_file($scriptPath)) {
    require_once $scriptPath;
}

final class ShowDatetimeMigrationTestPDO extends PDO
{
    public array $rows;
    public array $updates = [];
    public bool $transaction = false;
    public ?int $failOnId = null;
    private array $snapshot = [];

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ShowDatetimeMigrationTestStatement($this, $query);
    }

    public function beginTransaction(): bool
    {
        $this->snapshot = $this->rows;
        $this->transaction = true;
        return true;
    }

    public function commit(): bool
    {
        $this->transaction = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->rows = $this->snapshot;
        $this->transaction = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transaction;
    }

    public function updateShow(array $params): bool
    {
        $id = (int) $params[':id'];
        if ($this->failOnId === $id) {
            throw new RuntimeException('simulated write failure');
        }
        foreach ($this->rows as &$row) {
            if ((int) $row['id'] === $id
                && $row['show_date'] === $params[':show_date']
                && $row['show_time'] === $params[':show_time']
                && $row['show_start_utc'] === null
                && $row['show_end_utc'] === null) {
                $row['show_start_utc'] = $params[':show_start_utc'];
                $row['show_end_utc'] = $params[':show_end_utc'];
                $row['show_date'] = null;
                $this->updates[] = $id;
                unset($row);
                return true;
            }
        }
        unset($row);
        return false;
    }
}

final class ShowDatetimeMigrationTestStatement extends PDOStatement
{
    private array $rows = [];
    private int $affected = 0;

    public function __construct(private ShowDatetimeMigrationTestPDO $pdo, private string $query) {}

    public function execute(?array $params = null): bool
    {
        if (str_starts_with(ltrim($this->query), 'SELECT')) {
            $this->rows = $this->pdo->rows;
            return true;
        }
        if (str_starts_with(ltrim($this->query), 'UPDATE')) {
            $this->affected = $this->pdo->updateShow($params ?? []) ? 1 : 0;
            return true;
        }
        return false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if ($condition) {
        echo "✓ {$label}\n";
    } else {
        echo "✗ {$label}\n";
        $failures++;
    }
};

$check(function_exists('buildLegacyShowDatetimeMigrationPlan'), 'legacy migration planner exists');
$check(function_exists('inspectLegacyShowDateTimes'), 'legacy read-only preflight exists');
$check(function_exists('migrateLegacyShowDateTimes'), 'transactional legacy backfill exists');
if (function_exists('buildLegacyShowDatetimeMigrationPlan')) {
    $invalidRows = [
        ['id' => 12, 'show_date' => '2027-03-28', 'show_time' => '02:30:00'],
        ['id' => 13, 'show_date' => '2027-10-31', 'show_time' => '02:30:00'],
    ];
    $invalidPlan = buildLegacyShowDatetimeMigrationPlan($invalidRows);
    $check($invalidPlan['errors'] === [12, 13] && $invalidPlan['updates'] === [], 'preflight reports gap and overlap IDs without proposing writes');

    $validPlan = buildLegacyShowDatetimeMigrationPlan([
        ['id' => 10, 'show_date' => '2027-05-10', 'show_time' => '18:00:00'],
        ['id' => 11, 'show_date' => '2027-05-11', 'show_time' => null],
    ]);
    $check($validPlan['errors'] === [], 'valid legacy rows pass preflight');
    $check(($validPlan['updates'][0]['show_start_utc'] ?? null) === '2027-05-10 16:00:00' && ($validPlan['updates'][0]['show_end_utc'] ?? null) === '2027-05-10 18:00:00', 'legacy Zurich show receives UTC start and two-hour end');
    $check(count($validPlan['updates']) === 1, 'all-day show needs no UTC backfill and retains its date');
}
if (function_exists('migrateLegacyShowDateTimes')) {
    $rows = [
        ['id' => 10, 'show_date' => '2027-05-10', 'show_time' => '18:00:00', 'show_start_utc' => null, 'show_end_utc' => null],
        ['id' => 11, 'show_date' => '2027-05-11', 'show_time' => null, 'show_start_utc' => null, 'show_end_utc' => null],
    ];
    $pdo = new ShowDatetimeMigrationTestPDO($rows);
    $first = migrateLegacyShowDateTimes($pdo);
    $snapshot = $pdo->rows;
    $second = migrateLegacyShowDateTimes($pdo);
    $check($first['updated'] === 1 && $pdo->rows[0]['show_date'] === null && $pdo->rows[0]['show_start_utc'] === '2027-05-10 16:00:00' && $pdo->rows[0]['show_end_utc'] === '2027-05-10 18:00:00', 'apply stores migrated UTC instants and clears only timed date');
    $check($pdo->rows[1]['show_date'] === '2027-05-11' && $pdo->rows[1]['show_start_utc'] === null, 'apply preserves all-day date');
    $check($second['updated'] === 0 && $pdo->rows === $snapshot, 'repeated apply is idempotent');

    $rollbackPdo = new ShowDatetimeMigrationTestPDO([
        ['id' => 20, 'show_date' => '2027-05-10', 'show_time' => '18:00:00', 'show_start_utc' => null, 'show_end_utc' => null],
        ['id' => 21, 'show_date' => '2027-05-11', 'show_time' => '18:00:00', 'show_start_utc' => null, 'show_end_utc' => null],
    ]);
    $before = $rollbackPdo->rows;
    $rollbackPdo->failOnId = 21;
    try {
        migrateLegacyShowDateTimes($rollbackPdo);
        $check(false, 'write failure aborts backfill');
    } catch (RuntimeException) {
        $check($rollbackPdo->rows === $before && !$rollbackPdo->inTransaction(), 'write failure rolls back every row');
    }
}

$migrationDocs = (string) file_get_contents(__DIR__ . '/../docs/CALENDAR_MIGRATION.md');
$check(str_contains($migrationDocs, 'private staging directory') && str_contains($migrationDocs, 'config/config.php') && str_contains($migrationDocs, 'Do not copy only the script'), 'pre-upgrade preflight documents the complete script dependency layout');
$check(str_contains($migrationDocs, 'pre-migration schema only'), 'documentation limits --check to the pre-migration schema');
$check(str_contains($migrationDocs, 'remove the staging copy of `config/config.php`'), 'documentation requires cleanup of staged database credentials');
$check(str_contains($migrationDocs, 'If you abandon the preflight') && str_contains($migrationDocs, 'remove the staging copy'), 'abandoned preflight instructions also remove staged credentials');
$check(str_contains($migrationDocs, 'partial SQL DDL') && str_contains($migrationDocs, 'INSERT IGNORE INTO schema_migrations') && str_contains($migrationDocs, 'Apply only missing DDL manually'), 'partial DDL recovery explains inspection, repair, and migration tracking');

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All show datetime migration tests passed\n";
