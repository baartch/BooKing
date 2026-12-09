<?php
require_once __DIR__ . '/../app/models/team/show_datetime.php';

final class ShowDatetimeGuardTestPDO extends PDO
{
    public array $queries = [];
    public function __construct(public mixed $invalidShowId = false) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ShowDatetimeGuardTestStatement($this, $query);
    }
}

final class ShowDatetimeGuardTestStatement extends PDOStatement
{
    public function __construct(private ShowDatetimeGuardTestPDO $pdo, private string $query) {}
    public function execute(?array $params = null): bool
    {
        $this->pdo->queries[] = ['sql' => $this->query, 'params' => $params ?? []];
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->pdo->invalidShowId;
    }
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};

$check(function_exists('assertTeamShowDatetimeMigrationComplete'), 'show datetime migration guard exists');
if (function_exists('assertTeamShowDatetimeMigrationComplete')) {
    $validPdo = new ShowDatetimeGuardTestPDO(false);
    try {
        assertTeamShowDatetimeMigrationComplete($validPdo, 7);
        $guardSql = $validPdo->queries[0]['sql'];
        $check(str_contains($guardSql, 'show_start_utc') && str_contains($guardSql, 'show_time IS NULL') && str_contains($guardSql, 'show_end_utc > show_start_utc') && $validPdo->queries[0]['params'] === [':team_id' => 7], 'guard distinguishes valid all-day/timed rows and scopes to selected team');
    } catch (Throwable) {
        $check(false, 'valid team schedules pass the migration guard');
    }

    $invalidPdo = new ShowDatetimeGuardTestPDO(42);
    try {
        assertTeamShowDatetimeMigrationComplete($invalidPdo, 7);
        $check(false, 'legacy timed rows are blocked');
    } catch (RuntimeException $error) {
        $check(str_contains($error->getMessage(), 'incomplete') && $invalidPdo->queries !== [], 'legacy timed rows fail closed with an actionable migration error');
    }
}

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All show datetime migration guard tests passed\n";
