<?php
require_once __DIR__ . '/../../../models/team/show_datetime.php';
require_once __DIR__ . '/../../../models/core/list_helpers.php';
require_once __DIR__ . '/../../../models/core/link_helpers.php';
require_once __DIR__ . '/../../../partials/linked_objects.php';

$detailTitle = null;
$detailSubtitle = null;
$detailActionsHtml = null;
$detailRows = [];
$detailEmptyMessage = 'Select a show to see details.';
$showLinks = $showLinks ?? [];
$activeShowSongs = $activeShowSongs ?? [];

$linkItems = [];
$linkEditorLinks = [];

if ($activeShow) {
    $title = trim((string) ($activeShow['name'] ?? ''));
    $detailTitle = $title !== '' ? $title : 'Show #' . (int) ($activeShow['id'] ?? 0);
    $detailSubtitle = trim((string) ($activeShow['show_date'] ?? ''));

    $editLink = $baseUrl . '?' . http_build_query(array_merge($baseQuery, ['show_id' => (int) $activeShow['id'], 'mode' => 'edit']));
    $suisaLink = BASE_PATH . '/app/controllers/team/shows_suisa.php?' . http_build_query(array_filter([
        'team_id' => (int) ($activeTeamId ?? 0) > 0 ? (int) $activeTeamId : null,
        'show_id' => (int) $activeShow['id'],
        'q' => ($searchQuery ?? '') !== '' ? $searchQuery : null,
    ], static fn($value) => $value !== null));
    $detailActionsHtml =
        '<a class="button is-small" href="' . htmlspecialchars($suisaLink) . '" data-show-timezone-link title="Download SUISA live programme form">Suisa</a>'
        . ' <a class="button is-small" href="' . htmlspecialchars($editLink) . '">Edit</a>';

    if (!empty($showLinks)) {
        foreach ($showLinks as $link) {
            $linkItems[] = [
                'type' => $link['type'],
                'label' => $link['label'],
                'url' => buildLinkUrl($link),
            ];
            $linkEditorLinks[] = [
                'type' => $link['type'],
                'id' => (int) $link['id'],
                'label' => $link['label'],
            ];
        }
    }

    $startUtc = trim((string) ($activeShow['show_start_utc'] ?? ''));
    $endUtc = trim((string) ($activeShow['show_end_utc'] ?? ''));
    if ($startUtc !== '' && $endUtc !== '') {
        $fallbackDateTime = formatShowDateTimeRange($activeShow) ?? '';
        $dateRow = buildDetailRow(
            'Date and time',
            '<time data-show-datetime-display data-show-start-utc="' . htmlspecialchars($startUtc, ENT_QUOTES, 'UTF-8') . '" data-show-end-utc="' . htmlspecialchars($endUtc, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($fallbackDateTime, ENT_QUOTES, 'UTF-8') . '</time>',
            true
        );
    } else {
        $dateRow = buildDetailRow('Date', (string) ($activeShow['show_date'] ?? ''));
    }

    $detailRows = [
        $dateRow,
        buildDetailRow('Venue', (string) ($activeShow['venue_text'] ?? '')),
        buildDetailRow('Artist Fee', (string) ($activeShow['artist_fee'] ?? '')),
        buildDetailRow('Entrance Fee', (string) ($activeShow['entrance_fee'] ?? '')),
        buildDetailRow('Notes', (string) ($activeShow['notes'] ?? '')),
        buildDetailRow('Created', (string) ($activeShow['created_at'] ?? '')),
        buildDetailRow('Updated', (string) ($activeShow['updated_at'] ?? '')),
    ];

    $setlistLabels = [];
    foreach ($activeShowSongs as $index => $song) {
        $songName = trim((string) ($song['name'] ?? ''));
        $setlistLabels[] = ($index + 1) . '. ' . ($songName !== '' ? $songName : 'Song #' . (int) ($song['id'] ?? 0));
    }
    $detailRows[] = buildDetailRow('Setlist', implode("\n", $setlistLabels));
}
?>

<?php if (!$activeShow): ?>
  <?php require __DIR__ . '/../../../partials/tables/detail.php'; ?>
<?php else: ?>
  <div class="box">
    <div class="level">
      <div class="level-left">
        <div>
          <?php if ($detailTitle): ?>
            <h3 class="title is-5 mb-1"><?php echo htmlspecialchars($detailTitle); ?></h3>
          <?php endif; ?>
          <?php if ($detailSubtitle): ?>
            <p class="is-size-7 has-text-grey"><?php echo htmlspecialchars($detailSubtitle); ?></p>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($detailActionsHtml): ?>
        <div class="level-right"><?php echo $detailActionsHtml; ?></div>
      <?php endif; ?>
    </div>

    <div class="detail-meta">
      <div class="detail-meta-info">
        <div class="detail-meta-row">
          <span class="detail-meta-label">Links:</span>
          <span class="detail-meta-value">
            <?php echo renderLinkedObjects([
                'items' => $linkItems,
                'modalId' => 'link-editor-show-' . (int) $activeShow['id'],
            ]); ?>
          </span>
        </div>
      </div>
    </div>

    <div class="content">
      <div class="table-container">
        <table class="table is-fullwidth">
          <tbody>
            <?php foreach ($detailRows as $row): ?>
              <?php $label = (string) ($row['label'] ?? ''); $value = (string) ($row['value'] ?? ''); ?>
              <?php if ($value !== ''): ?>
                <tr>
                  <th><?php echo htmlspecialchars($label); ?></th>
                  <td><?php echo nl2br(htmlspecialchars($value)); ?></td>
                </tr>
              <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php
      $linkEditorSourceType = 'show';
      $linkEditorSourceId = (int) $activeShow['id'];
      $linkEditorMailboxId = 0;
      $linkEditorSearchTypes = 'contact,venue,email,task,show';
      $linkEditorLinks = $linkEditorLinks ?? [];
      require __DIR__ . '/../../../partials/link_editor_modal.php';
    ?>
  </div>
<?php endif; ?>
