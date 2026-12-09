<?php
require_once __DIR__ . '/../../../models/core/list_helpers.php';

$listColumns = [
    buildListColumn('Date', null, static function (array $show): string {
        $startUtc = trim((string) ($show['show_start_utc'] ?? ''));
        $endUtc = trim((string) ($show['show_end_utc'] ?? ''));
        if ($startUtc !== '' && $endUtc !== '') {
            $fallback = formatShowDateTimeRange($show) ?? '';
            return '<time data-show-datetime-display data-show-start-utc="' . htmlspecialchars($startUtc, ENT_QUOTES, 'UTF-8') . '" data-show-end-utc="' . htmlspecialchars($endUtc, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8') . '</time>';
        }
        return htmlspecialchars((string) ($show['show_date'] ?? ''), ENT_QUOTES, 'UTF-8');
    }, true),
    buildListColumn('State', null, static function (array $show): string {
        $states = [
            'provisional' => ['Provisional', 'fa-circle-question', 'has-text-warning'],
            'definitely' => ['Definitely', 'fa-circle-check', 'has-text-success'],
            'canceled' => ['Canceled', 'fa-circle-xmark', 'has-text-danger'],
        ];
        $state = (string) ($show['state'] ?? 'provisional');
        [$label, $icon, $color] = $states[$state] ?? $states['provisional'];
        return '<span class="' . $color . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i> ' . $label . '</span>';
    }, true),
    buildListColumn('Venue', null, static function (array $show): string {
        $venue = trim((string) ($show['venue_text'] ?? ''));
        return $venue !== '' ? $venue : '—';
    }),
    buildListColumn('Fee', null, static function (array $show): string {
        $fee = $show['artist_fee'] ?? null;
        if ($fee === null || $fee === '') {
            return '—';
        }
        return (string) $fee;
    }),
];

$listRows = $shows;
$listEmptyMessage = 'No shows found.';

$listRowLink = static function (array $show) use ($baseUrl, $baseQuery): array {
    $showId = (int) ($show['id'] ?? 0);
    $detailLink = $baseUrl . '?' . http_build_query(array_merge($baseQuery, ['show_id' => $showId]));

    return [
        'href' => $detailLink,
        'hx-get' => $detailLink,
        'hx-target' => '#team-show-detail-panel',
        'hx-swap' => 'innerHTML',
        'hx-push-url' => $detailLink,
    ];
};

$listRowActions = static function (array $show) use ($baseUrl, $baseQuery, $activeTeamId, $searchQuery): string {
    $showId = (int) ($show['id'] ?? 0);
    $editLink = $baseUrl . '?' . http_build_query(array_merge($baseQuery, [
        'show_id' => $showId,
        'mode' => 'edit',
    ]));

    ob_start();
    ?>
    <div class="buttons are-small is-justify-content-flex-end">
      <a href="<?php echo htmlspecialchars($editLink); ?>" class="button" aria-label="Edit show" title="Edit show" data-list-ignore>
        <span class="icon"><i class="fa-solid fa-pen"></i></span>
      </a>
      <form method="POST" action="<?php echo BASE_PATH; ?>/app/controllers/team/shows_delete.php" onsubmit="return confirm('Delete this show?');" data-list-ignore>
        <?php renderCsrfField(); ?>
        <input type="hidden" name="show_id" value="<?php echo (int) $showId; ?>">
        <input type="hidden" name="team_id" value="<?php echo (int) $activeTeamId; ?>">
        <input type="hidden" name="q" value="<?php echo htmlspecialchars($searchQuery); ?>">
        <button type="submit" class="button" aria-label="Delete show" title="Delete show">
          <span class="icon"><i class="fa-solid fa-trash"></i></span>
        </button>
      </form>
    </div>
    <?php

    return (string) ob_get_clean();
};

$listActionsLabel = 'Actions';

require __DIR__ . '/../../../partials/tables/table.php';
