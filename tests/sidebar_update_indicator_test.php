<?php
// Sidebar must display the cached update indicator even when the page has not
// loaded settings.php (as on the dashboard).

define('BASE_PATH', '');
$_SERVER['REQUEST_URI'] = '/index.php';

class SidebarSettingsStatement
{
    public function execute(array $keys): bool
    {
        return true;
    }

    public function fetchAll(): array
    {
        return [['setting_key' => 'update_latest_version', 'setting_value' => $GLOBALS['latestRelease']]];
    }
}

class SidebarSettingsDatabase
{
    public function prepare(string $query): SidebarSettingsStatement
    {
        return new SidebarSettingsStatement();
    }
}

function getDatabaseConnection(): SidebarSettingsDatabase
{
    return new SidebarSettingsDatabase();
}

function decryptSettingValue(?string $value): string
{
    return $value ?? '';
}

$renderSidebar = static function (string $role): string {
    $currentUser = ['role' => $role];
    ob_start();
    require __DIR__ . '/../app/partials/sidebar.php';
    return (string) ob_get_clean();
};

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? '✓ ' : '✗ ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
};

$GLOBALS['latestRelease'] = 'v999999.0.0';
$html = $renderSidebar('admin');
$check((bool) preg_match('/aria-label="Admin \(update available\)"[^>]*>\s*<span class="icon"><i class="fa-solid fa-gear"><\/i><span class="update-dot" aria-hidden="true"><\/span>/', $html), 'dashboard admin gear shows accessible update indicator without preloaded settings');

$GLOBALS['latestRelease'] = '';
$html = $renderSidebar('admin');
$check(str_contains($html, 'aria-label="Admin"') && !str_contains($html, 'update-dot'), 'admin gear has no indicator when no update is known');

$GLOBALS['latestRelease'] = 'v999999.0.0';
$html = $renderSidebar('user');
$check(!str_contains($html, 'fa-gear') && !str_contains($html, 'update-dot'), 'non-admin users do not see admin gear or indicator');

if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All sidebar update indicator tests passed\n";
