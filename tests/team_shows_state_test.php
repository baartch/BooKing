<?php
// Show state tests: migration/schema, save validation and persistence wiring,
// form selections, and colored Font Awesome state indicators in the list.

if (!defined('BASE_PATH')) {
    define('BASE_PATH', '');
}

if (!function_exists('renderCsrfField')) {
    function renderCsrfField(): void
    {
        echo '<input type="hidden" name="csrf_token" value="test-token">';
    }
}

if (!function_exists('getCsrfToken')) {
    function getCsrfToken(): string
    {
        return 'test-token';
    }
}

require_once __DIR__ . '/../app/models/team/show_datetime.php';

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if ($condition) {
        echo "✓ {$label}\n";
    } else {
        echo "✗ {$label}\n";
        $failures++;
    }
};

$read = static fn (string $path): string => (string) file_get_contents(__DIR__ . '/../' . $path);
$schema = $read('sql/schema.sql');
$controller = $read('app/controllers/team/shows_save.php');
$model = $read('app/models/team/shows.php');
$showsView = $read('app/views/team/shows/shows.php');
$showListView = $read('app/views/team/shows/list.php');
$showDetailView = $read('app/views/team/shows/detail.php');
$showFormTemplate = $read('app/views/team/shows/form.php');
$linkSearchModel = $read('app/models/core/link_search.php');
$linkHelpersModel = $read('app/models/core/link_helpers.php');
$showSongsModel = $read('app/models/team/show_songs.php');
$songDetailView = $read('app/views/team/songs/detail.php');
$suisaModel = $read('app/models/team/suisa.php');
$suisaController = $read('app/controllers/team/shows_suisa.php');
$layoutView = $read('app/views/core/layout.php');
$migrationPath = __DIR__ . '/../sql/migrations/2026-11-10_team_shows_state.sql';
$migration = is_file($migrationPath) ? (string) file_get_contents($migrationPath) : '';

echo "Team Shows State Test\n";
echo "=====================\n\n";

$expectedStates = "'provisional', 'definitely', 'canceled'";
$check(str_contains($schema, "state ENUM({$expectedStates}) NOT NULL DEFAULT 'provisional'"), 'fresh-install schema defines constrained state with provisional default');
$check(str_contains($migration, "ADD COLUMN state ENUM({$expectedStates}) NOT NULL DEFAULT 'provisional'"), 'migration adds constrained state with provisional default');
$check(str_contains($schema, "2026-11-10_team_shows_state.sql"), 'fresh-install schema marks the migration applied');
$check(str_contains($model, 's.state'), 'show list query retrieves state');
$check(str_contains($controller, "'state' => trim((string) (\$_POST['state'] ?? 'provisional'))"), 'save controller reads state with provisional fallback');
$check(str_contains($controller, "['provisional', 'definitely', 'canceled']"), 'save controller validates all allowed states');
$check(str_contains($controller, "if (!array_key_exists('state', \$_POST))") && str_contains($controller, "\$payload['state'] = (string) (\$existing['state']"), 'update without a state preserves the saved state');
$check(substr_count($controller, "'state' => array_key_exists('state', \$_POST) ? \$payload['state'] : null") === 2, 'validation-error flash does not replace an omitted state');
$check(str_contains($controller, 'state = :state'), 'show update persists state');
$check(str_contains($controller, 'created_by, state') && str_contains($controller, ':created_by, :state'), 'show insert persists state');
$check(function_exists('normalizeShowScheduleInput'), 'show form schedule normalizer exists');
if (function_exists('normalizeShowScheduleInput')) {
    $allDay = normalizeShowScheduleInput(['show_date' => '2027-05-10']);
    $check($allDay['valid'] && $allDay['date'] === '2027-05-10' && $allDay['startUtc'] === null && $allDay['endUtc'] === null, 'all-day show keeps its date without UTC values');
    $crossMidnight = normalizeShowScheduleInput([
        'show_date' => '2027-05-10', 'show_start_time' => '23:00',
        'show_end_date' => '2027-05-11', 'show_end_time' => '01:00',
        'browser_timezone' => 'Europe/Zurich',
    ]);
    $check($crossMidnight['valid'] && $crossMidnight['startUtc'] === '2027-05-10 21:00:00' && $crossMidnight['endUtc'] === '2027-05-10 23:00:00', 'cross-midnight local schedule converts both instants to UTC');
    $unchangedInAnotherZone = normalizeShowScheduleInput([
        'show_date' => '2027-05-10', 'show_start_time' => '12:00',
        'show_end_date' => '2027-05-10', 'show_end_time' => '14:00',
        'browser_timezone' => 'America/New_York',
    ]);
    $check($unchangedInAnotherZone['valid'] && $unchangedInAnotherZone['startUtc'] === '2027-05-10 16:00:00', 'edit local time in another zone can preserve the saved instant');
    $check(!normalizeShowScheduleInput(['show_date' => '2027-05-10', 'show_start_time' => '18:00', 'browser_timezone' => 'Europe/Zurich'])['valid'], 'timed show requires a complete end');
    $check(!normalizeShowScheduleInput(['show_date' => '2027-05-10', 'show_start_time' => '18:00', 'show_end_date' => '2027-05-10', 'show_end_time' => '20:00', 'browser_timezone' => 'Not/AZone'])['valid'], 'invalid browser time zone is rejected');
    $check(!normalizeShowScheduleInput(['show_date' => '2027-05-10', 'show_start_time' => '18:00', 'show_end_date' => '2027-05-10', 'show_end_time' => '17:00', 'browser_timezone' => 'Europe/Zurich'])['valid'], 'end before start is rejected');
    $check(!normalizeShowScheduleInput(['show_date' => '2027-03-28', 'show_start_time' => '02:30', 'show_end_date' => '2027-03-28', 'show_end_time' => '04:00', 'browser_timezone' => 'Europe/Zurich'])['valid'], 'show form rejects nonexistent Zurich time');
    $check(!normalizeShowScheduleInput(['show_date' => '2027-10-31', 'show_start_time' => '02:30', 'show_end_date' => '2027-10-31', 'show_end_time' => '03:30', 'browser_timezone' => 'Europe/Zurich'])['valid'], 'show form rejects ambiguous Zurich time');
    $ambiguousExistingEdit = normalizeShowScheduleInput([
        'show_date' => '2027-10-31', 'show_start_time' => '02:30',
        'show_end_date' => '2027-10-31', 'show_end_time' => '02:30',
        'browser_timezone' => 'Europe/Zurich',
        'original_start_utc' => '2027-10-31 00:30:00',
        'original_end_utc' => '2027-10-31 01:30:00',
    ], true);
    $check($ambiguousExistingEdit['valid'] && !empty($ambiguousExistingEdit['preservedOriginal']) && $ambiguousExistingEdit['startUtc'] === '2027-10-31 00:30:00' && $ambiguousExistingEdit['endUtc'] === '2027-10-31 01:30:00', 'unchanged ambiguous edit preserves the exact saved UTC instants');
    $check(!normalizeShowScheduleInput([
        'show_date' => '2027-10-31', 'show_start_time' => '02:30',
        'show_end_date' => '2027-10-31', 'show_end_time' => '02:30',
        'browser_timezone' => 'Europe/Zurich',
        'original_start_utc' => '2027-10-31 00:00:00',
        'original_end_utc' => '2027-10-31 01:30:00',
    ], true)['valid'], 'ambiguous edit cannot preserve mismatched original instants');
}
$check(str_contains($controller, 'show_start_utc') && str_contains($controller, 'show_end_utc'), 'save controller persists UTC start and end');
$check(function_exists('showLegacyTimeForUpdate'), 'legacy-time recovery policy helper exists');
if (function_exists('showLegacyTimeForUpdate')) {
    $allDaySchedule = normalizeShowScheduleInput(['show_date' => '2027-05-10']);
    $timedSchedule = normalizeShowScheduleInput(['show_date' => '2027-05-10', 'show_start_time' => '18:00', 'show_end_date' => '2027-05-10', 'show_end_time' => '20:00', 'browser_timezone' => 'Europe/Zurich']);
    $check(showLegacyTimeForUpdate('18:00:00', $allDaySchedule) === null, 'converting a timed show to all-day clears obsolete legacy time');
    $check(showLegacyTimeForUpdate('18:00:00', $timedSchedule) === '18:00:00', 'timed edits retain legacy time recovery value');
}
$check(str_contains($controller, 'show_time = :show_time'), 'show update persists explicit recovery-time policy');
$check(!str_contains($controller, 'show_time = NULL'), 'show edits preserve legacy show_time recovery data');
$check(str_contains($controller, "['original_start_utc']") && str_contains($controller, "['original_end_utc']") && str_contains($showFormTemplate, 'name="original_start_utc"') && str_contains($showFormTemplate, 'name="original_end_utc"') && str_contains($controller, "!== \$payload['original_start_utc']") && str_contains($controller, "!== \$payload['original_end_utc']"), 'edit form submits saved UTC values and controller verifies them before preserving an ambiguous instant');
$check(!str_contains($model, 's.show_time'), 'show list model no longer reads legacy local show time');
$check(str_contains($model, 'assertTeamShowDatetimeMigrationComplete') && str_contains($controller, 'assertTeamShowDatetimeMigrationComplete'), 'show reads and writes fail closed until migration completes');
$check(str_contains($showListView, 'data-show-datetime-display') && str_contains($showDetailView, 'data-show-datetime-display') && str_contains($layoutView, '/app/public/js/show-datetime.js'), 'show list/detail and linked-object pages load browser-local datetime formatting');
$check(str_contains($linkSearchModel, 'show_start_utc') && str_contains($linkSearchModel, 'showDateInTimeZone') && str_contains($linkSearchModel, '$timeZone') && str_contains($linkSearchModel, 'assertTeamShowDatetimeMigrationComplete'), 'show link search derives its date in the requested browser zone and guards pending migration');
$check(str_contains($linkHelpersModel, 'showStartUtc') && str_contains($linkHelpersModel, 'showEndUtc') && str_contains($linkHelpersModel, 'assertTeamShowDatetimeMigrationComplete'), 'linked show labels expose UTC instants and guard pending migration');
$check(str_contains($showSongsModel, 'show_start_utc') && str_contains($showSongsModel, "'show_date' => isset") && str_contains($showSongsModel, 'assertTeamShowDatetimeMigrationComplete') && str_contains($songDetailView, 'data-show-datetime-display'), 'setlist preserves UTC instants and guards pending migration');
$check(str_contains($suisaModel, 'showDateInTimeZone') && str_contains($suisaController, "\$_GET['timezone']"), 'SUISA export dates use the requested browser time zone');
$check((bool) preg_match("/'state'\s*=>\s*'provisional'/", $showsView), 'new show form defaults to provisional');
$check(str_contains($showsView, "\$showFlash['state']"), 'failed form submission repopulates state');

$renderForm = static function (array $formValues, bool $isEdit = false, ?array $editShow = null): string {
    $cancelUrl = '';
    $searchQuery = '';
    $showLinks = [];
    $teamSongOptions = [];
    $selectedSongIds = [];
    $activeTeamId = 1;
    ob_start();
    require __DIR__ . '/../app/views/team/shows/form.php';
    return (string) ob_get_clean();
};

$formHtml = $renderForm(['state' => 'provisional', 'is_all_day' => '1']);
$check(!str_contains($formHtml, 'data-show-timezone-row'), 'new show form hides the time zone label');
$editFormHtml = $renderForm(['state' => 'definitely', 'is_all_day' => '0'], true, [
    'id' => 17, 'show_start_utc' => '2027-05-10 16:00:00', 'show_end_utc' => '2027-05-10 18:00:00',
]);
$check(str_contains($editFormHtml, 'data-show-timezone-row') && str_contains($editFormHtml, 'data-show-start-utc="2027-05-10 16:00:00"'), 'edit form displays zone and provides UTC instants for local rendering');
foreach (['provisional', 'definitely', 'canceled'] as $state) {
    $check((bool) preg_match('/<input[^>]*type="radio"[^>]*name="state"[^>]*value="' . $state . '"/', $formHtml), "form renders {$state} radio option");
}
$check((bool) preg_match('/name="state"[^>]*value="provisional"[^>]*checked/', $formHtml), 'provisional radio selected by default');
$definitelyFormHtml = $renderForm(['state' => 'definitely']);
$check((bool) preg_match('/name="state"[^>]*value="definitely"[^>]*checked/', $definitelyFormHtml), 'definitely radio remains selected when editing');

$listRows = [
    ['id' => 1, 'show_date' => '2026-11-01', 'venue_text' => 'Test Venue', 'artist_fee' => '100.00', 'state' => 'provisional'],
    ['id' => 2, 'show_date' => '2026-11-02', 'venue_text' => 'Test Venue', 'artist_fee' => '100.00', 'state' => 'definitely'],
    ['id' => 3, 'show_date' => '2026-11-03', 'venue_text' => 'Test Venue', 'artist_fee' => '100.00', 'state' => 'canceled'],
];
$shows = $listRows;
$baseUrl = '/index.php';
$baseQuery = ['tab' => 'shows'];
$activeTeamId = 1;
$searchQuery = '';
ob_start();
require __DIR__ . '/../app/views/team/shows/list.php';
$listHtml = (string) ob_get_clean();
$check((bool) preg_match('/<th>\s*State\s*<\/th>/', $listHtml), 'list includes a State column');
foreach ([
    'provisional' => ['fa-circle-question', 'has-text-warning'],
    'definitely' => ['fa-circle-check', 'has-text-success'],
    'canceled' => ['fa-circle-xmark', 'has-text-danger'],
] as $label => [$icon, $color]) {
    $check(str_contains($listHtml, $icon) && str_contains($listHtml, $color) && str_contains($listHtml, ucfirst($label)), "list renders {$label} label with colored Font Awesome icon");
}

echo "\n";
if ($failures > 0) {
    echo $failures . " test(s) FAILED\n";
    exit(1);
}
echo "All show state tests passed\n";
