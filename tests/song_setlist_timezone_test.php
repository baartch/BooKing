<?php
if (!defined('BASE_PATH')) define('BASE_PATH', '');
if (!function_exists('formatSongDuration')) {
    function formatSongDuration(?int $duration): string { return $duration === null ? '' : (string) $duration; }
}
require_once __DIR__ . '/../app/models/core/list_helpers.php';

$activeSong = ['id' => 4, 'name' => 'Night Song', 'duration_seconds' => 180, 'arranger' => '', 'created_at' => '', 'updated_at' => ''];
$songSetlistShows = [[
    'id' => 22,
    'name' => 'After Midnight',
    'show_date' => null,
    'show_start_utc' => '2027-05-10 00:30:00',
    'show_end_utc' => '2027-05-10 02:30:00',
]];
$baseUrl = '/team';
$baseQuery = ['tab' => 'songs'];
ob_start();
require __DIR__ . '/../app/views/team/songs/detail.php';
$html = (string) ob_get_clean();

if (!str_contains($html, 'data-show-datetime-display')
    || !str_contains($html, 'data-show-start-utc="2027-05-10 00:30:00"')
    || !str_contains($html, 'data-show-end-utc="2027-05-10 02:30:00"')) {
    echo "✗ timed song setlist passes UTC instants for browser-local display\n";
    exit(1);
}
echo "All song setlist timezone tests passed\n";
