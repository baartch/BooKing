<?php
require_once __DIR__ . '/../../../models/team/show_datetime.php';
require_once __DIR__ . '/../../../models/core/list_helpers.php';

$detailTitle = null;
$detailSubtitle = null;
$detailActionsHtml = null;
$detailRows = [];
$detailEmptyMessage = 'Select a song to see details.';

if ($activeSong) {
    $title = trim((string) ($activeSong['name'] ?? ''));
    $detailTitle = $title !== '' ? $title : 'Song #' . (int) ($activeSong['id'] ?? 0);
    $duration = formatSongDuration(isset($activeSong['duration_seconds']) ? (int) $activeSong['duration_seconds'] : null);
    $detailSubtitle = $duration;

    $editLink = $baseUrl . '?' . http_build_query(array_merge($baseQuery, ['song_id' => (int) $activeSong['id'], 'mode' => 'edit']));
    $detailActionsHtml = '<a class="button is-small" href="' . htmlspecialchars($editLink) . '">Edit</a>';

    $detailRows = [
        buildDetailRow('Name', (string) ($activeSong['name'] ?? '')),
        buildDetailRow('Duration', $duration),
        buildDetailRow('Arranger', (string) ($activeSong['arranger'] ?? '')),
        buildDetailRow('Created', (string) ($activeSong['created_at'] ?? '')),
        buildDetailRow('Updated', (string) ($activeSong['updated_at'] ?? '')),
    ];

    $setlistLabels = [];
    foreach (($songSetlistShows ?? []) as $setlistShow) {
        $showName = trim((string) ($setlistShow['name'] ?? ''));
        $showLabel = htmlspecialchars($showName !== '' ? $showName : ('Show #' . (int) ($setlistShow['id'] ?? 0)), ENT_QUOTES, 'UTF-8');
        $startUtc = trim((string) ($setlistShow['show_start_utc'] ?? ''));
        $endUtc = trim((string) ($setlistShow['show_end_utc'] ?? ''));
        if ($startUtc !== '' && $endUtc !== '') {
            $fallback = formatShowDateTimeRange($setlistShow) ?? '';
            $showLabel .= ' (<time data-show-datetime-display data-show-start-utc="' . htmlspecialchars($startUtc, ENT_QUOTES, 'UTF-8') . '" data-show-end-utc="' . htmlspecialchars($endUtc, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8') . '</time>)';
        } else {
            $showDate = trim((string) ($setlistShow['show_date'] ?? ''));
            if ($showDate !== '') $showLabel .= ' (' . htmlspecialchars($showDate, ENT_QUOTES, 'UTF-8') . ')';
        }
        $setlistLabels[] = $showLabel;
    }
    $detailRows[] = buildDetailRow('Setlist', implode(', ', $setlistLabels), true);
}
?>

<?php if (!$activeSong): ?>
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

    <div class="content">
      <div class="table-container">
        <table class="table is-fullwidth">
          <tbody>
            <?php foreach ($detailRows as $row): ?>
              <?php $label = (string) ($row['label'] ?? ''); $value = (string) ($row['value'] ?? ''); ?>
              <?php if ($value !== ''): ?>
                <tr>
                  <th><?php echo htmlspecialchars($label); ?></th>
                  <td><?php echo !empty($row['isHtml']) ? $value : nl2br(htmlspecialchars($value)); ?></td>
                </tr>
              <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
<?php endif; ?>
