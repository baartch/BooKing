<?php
require_once __DIR__ . '/../app/models/core/link_search.php';

final class LinkSearchTimezoneTestPDO extends PDO
{
    public array $queries = [];
    public array $showRows = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new LinkSearchTimezoneTestStatement($this, $query);
    }
}

final class LinkSearchTimezoneTestStatement extends PDOStatement
{
    private array $rows = [];
    private mixed $column = false;
    public function __construct(private LinkSearchTimezoneTestPDO $pdo, private string $query) {}
    public function execute(?array $params = null): bool
    {
        if (str_contains($this->query, 'WHERE NOT (')) {
            $this->column = false;
            return true;
        }
        $this->pdo->queries[] = ['sql' => $this->query, 'params' => $params ?? []];
        if (str_contains($this->query, 'FROM team_shows')) $this->rows = $this->pdo->showRows;
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->column; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

$pdo = new LinkSearchTimezoneTestPDO();
$pdo->showRows = [[
    'id' => 22,
    'name' => '',
    'show_date' => null,
    'show_start_utc' => '2027-05-10 00:30:00',
    'venue_text' => 'The Hall',
]];
$items = searchLinkTargets($pdo, 5, 'hall', ['show'], 0, 'America/New_York');
$failures = [];
if (($items[0]['detail'] ?? '') !== '2027-05-09 · The Hall') $failures[] = 'link search formats timed show date in the requested viewer zone';
if (($pdo->queries[0]['params'][':user_id'] ?? null) !== 5) $failures[] = 'search remains scoped to the requesting user';
if ($failures) {
    foreach ($failures as $failure) echo "✗ {$failure}\n";
    exit(1);
}
echo "All link search timezone tests passed\n";
