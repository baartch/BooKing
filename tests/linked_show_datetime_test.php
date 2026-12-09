<?php
require_once __DIR__ . '/../app/models/core/link_helpers.php';

final class LinkedShowDateTestPDO extends PDO
{
    public array $linkedRows = [['left_type' => 'task', 'left_id' => 1, 'right_type' => 'show', 'right_id' => 22]];
    public array $showRows = [['id' => 22, 'name' => 'After Midnight', 'show_date' => null, 'show_start_utc' => '2027-05-10 00:30:00', 'show_end_utc' => '2027-05-10 02:30:00', 'venue_text' => 'The Hall']];
    public array $guardTeamIds = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new LinkedShowDateTestStatement($this, $query);
    }
}

final class LinkedShowDateTestStatement extends PDOStatement
{
    private array $rows = [];
    private mixed $column = false;
    public function __construct(private LinkedShowDateTestPDO $pdo, private string $query) {}
    public function execute(?array $params = null): bool
    {
        $params ??= [];
        if (str_contains($this->query, 'WHERE NOT (')) {
            $this->column = false;
            $this->pdo->guardTeamIds[] = (int) ($params[':team_id'] ?? 0);
        }
        elseif (str_contains($this->query, 'FROM object_links')) $this->rows = $this->pdo->linkedRows;
        elseif (str_contains($this->query, 'FROM team_shows')) $this->rows = $this->pdo->showRows;
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->column; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
}

$pdo = new LinkedShowDateTestPDO();
$links = fetchLinkedObjects($pdo, 'task', 1, 7, null, [8]);
if (($links[0]['showStartUtc'] ?? null) !== '2027-05-10 00:30:00'
    || ($links[0]['showEndUtc'] ?? null) !== '2027-05-10 02:30:00'
    || ($links[0]['showDate'] ?? null) !== null
    || $pdo->guardTeamIds !== [7, 8]) {
    echo "✗ linked show retains date-only distinction and raw UTC instants " . json_encode($links) . "\n";
    exit(1);
}
echo "All linked show datetime tests passed\n";
