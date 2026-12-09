<?php
require_once __DIR__ . '/../../../partials/linked_objects.php';
$cancelUrl = $cancelUrl ?? (BASE_PATH . '/app/controllers/team/index.php?tab=shows');
$searchQuery = $searchQuery ?? '';
$showLinks = $showLinks ?? [];
$teamSongOptions = $teamSongOptions ?? [];
$selectedSongIds = $selectedSongIds ?? [];

$linkEditorLinks = [];
foreach ($showLinks as $link) {
    $linkEditorLinks[] = [
        'type' => (string) ($link['type'] ?? ''),
        'id' => (int) ($link['id'] ?? 0),
        'label' => (string) ($link['label'] ?? ''),
    ];
}

$localModalId = 'link-editor-show-0';
if ($isEdit && $editShow) {
    $localModalId = 'link-editor-show-' . (int) $editShow['id'];
}
$hasShowFlash = isset($showFlash) && is_array($showFlash);
$isAllDay = !empty($formValues['is_all_day']);
$savedShowStartUtc = $isEdit && $editShow ? (string) ($editShow['show_start_utc'] ?? '') : '';
$savedShowEndUtc = $isEdit && $editShow ? (string) ($editShow['show_end_utc'] ?? '') : '';
$showStartUtc = !$hasShowFlash ? $savedShowStartUtc : '';
$showEndUtc = !$hasShowFlash ? $savedShowEndUtc : '';
?>
<div class="box">
  <div class="level mb-3">
    <div class="level-left">
      <h2 class="title is-5"><?php echo $isEdit ? 'Update Show' : 'Add Show'; ?></h2>
    </div>
  </div>

  <form method="POST" action="<?php echo htmlspecialchars(BASE_PATH . '/app/controllers/team/shows_save.php'); ?>"
        data-show-datetime-form
        data-show-datetime-flashed="<?php echo $hasShowFlash ? 'true' : 'false'; ?>"
        data-show-start-utc="<?php echo htmlspecialchars($showStartUtc, ENT_QUOTES, 'UTF-8'); ?>"
        data-show-end-utc="<?php echo htmlspecialchars($showEndUtc, ENT_QUOTES, 'UTF-8'); ?>">
    <?php renderCsrfField(); ?>
    <input type="hidden" name="action" value="<?php echo $isEdit ? 'update_show' : 'create_show'; ?>">
    <input type="hidden" name="q" value="<?php echo htmlspecialchars($searchQuery); ?>">
    <input type="hidden" name="team_id" value="<?php echo isset($activeTeamId) ? (int) $activeTeamId : 0; ?>">
    <?php if ($isEdit && $editShow): ?>
      <input type="hidden" name="show_id" value="<?php echo (int) $editShow['id']; ?>">
      <?php if ($savedShowStartUtc !== '' && $savedShowEndUtc !== ''): ?>
        <input type="hidden" name="original_start_utc" value="<?php echo htmlspecialchars($savedShowStartUtc, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="original_end_utc" value="<?php echo htmlspecialchars($savedShowEndUtc, ENT_QUOTES, 'UTF-8'); ?>">
      <?php endif; ?>
    <?php endif; ?>
    <input type="hidden" name="browser_timezone" data-browser-timezone value="<?php echo htmlspecialchars((string) ($formValues['browser_timezone'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">

    <div class="detail-meta mb-4">
      <div class="detail-meta-info">
        <div class="detail-meta-row">
          <span class="detail-meta-label">Links:</span>
          <span class="detail-meta-value">
            <?php echo renderLinkedObjects([
                'items' => $showLinks,
                'modalId' => $localModalId,
                'listId' => 'show-link-pills',
                'showIcons' => false,
            ]); ?>
          </span>
        </div>
      </div>
    </div>

    <div data-link-editor-collector id="show-link-collector" data-link-editor-pills-selector="#show-link-pills" data-link-editor-pills-show-icons="0">
      <?php foreach ($showLinks as $link): ?>
        <input type="hidden" name="link_items[]" value="<?php echo htmlspecialchars((string) ($link['type'] ?? '') . ':' . (int) ($link['id'] ?? 0)); ?>">
      <?php endforeach; ?>
    </div>
    <input type="hidden" name="link_type" id="show_fallback_link_type" value="">
    <input type="hidden" name="link_id" id="show_fallback_link_id" value="">

    <div class="table-container">
      <table class="table is-fullwidth">
        <tbody>
          <tr>
            <th>Name</th>
            <td><input type="text" id="show_name" name="name" class="input" value="<?php echo htmlspecialchars((string) ($formValues['name'] ?? '')); ?>"></td>
          </tr>
          <tr>
            <th>Date *</th>
            <td>
              <input type="date" id="show_date" name="show_date" data-show-start-date class="input" required value="<?php echo htmlspecialchars((string) ($formValues['show_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
              <label class="checkbox mt-2">
                <input type="checkbox" name="all_day" value="1" data-show-all-day<?php echo $isAllDay ? ' checked' : ''; ?>> All day
              </label>
            </td>
          </tr>
          <tr data-show-start-fields<?php echo $isAllDay ? ' class="is-hidden"' : ''; ?>>
            <th>Start time *</th>
            <td><input type="time" id="show_start_time" name="show_start_time" data-show-start-time class="input"<?php echo $isAllDay ? ' disabled' : ' required'; ?> value="<?php echo htmlspecialchars((string) ($formValues['show_start_time'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"></td>
          </tr>
          <tr data-show-end-fields<?php echo $isAllDay ? ' class="is-hidden"' : ''; ?>>
            <th>End *</th>
            <td>
              <div class="field is-grouped is-grouped-multiline">
                <p class="control"><input type="date" id="show_end_date" name="show_end_date" data-show-end-date class="input" aria-label="End date"<?php echo $isAllDay ? ' disabled' : ' required'; ?> value="<?php echo htmlspecialchars((string) ($formValues['show_end_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"></p>
                <p class="control"><input type="time" id="show_end_time" name="show_end_time" data-show-end-time class="input" aria-label="End time"<?php echo $isAllDay ? ' disabled' : ' required'; ?> value="<?php echo htmlspecialchars((string) ($formValues['show_end_time'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"></p>
              </div>
            </td>
          </tr>
          <?php if ($isEdit): ?>
            <tr data-show-timezone-row<?php echo $isAllDay ? ' class="is-hidden"' : ''; ?>>
              <th>Time zone</th>
              <td><span data-show-timezone-label>Detecting browser time zone…</span></td>
            </tr>
          <?php endif; ?>
          <tr>
            <th></th>
            <td><p class="help is-danger" data-show-datetime-error role="alert"></p></td>
          </tr>
          <tr>
            <th>Venue</th>
            <td><input type="text" id="show_venue_text" name="venue_text" class="input" value="<?php echo htmlspecialchars((string) ($formValues['venue_text'] ?? '')); ?>"></td>
          </tr>
          <tr>
            <th>Artist Fee</th>
            <td><input type="number" min="0" step="0.01" id="show_artist_fee" name="artist_fee" class="input" value="<?php echo htmlspecialchars((string) ($formValues['artist_fee'] ?? '')); ?>"></td>
          </tr>
          <tr>
            <th>Entrance Fee</th>
            <td><input type="number" min="0" step="0.01" id="show_entrance_fee" name="entrance_fee" class="input" value="<?php echo htmlspecialchars((string) ($formValues['entrance_fee'] ?? '')); ?>"></td>
          </tr>
          <tr>
            <th>State</th>
            <td>
              <?php foreach (['provisional' => 'Provisional', 'definitely' => 'Definitely', 'canceled' => 'Canceled'] as $stateValue => $stateLabel): ?>
                <label class="radio mr-3">
                  <input type="radio" name="state" value="<?php echo htmlspecialchars($stateValue); ?>"<?php echo ($formValues['state'] ?? 'provisional') === $stateValue ? ' checked' : ''; ?>>
                  <?php echo htmlspecialchars($stateLabel); ?>
                </label>
              <?php endforeach; ?>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="field">
      <label class="label">Songs</label>
      <div id="show-songs-editor" data-show-songs-editor>
        <?php
        $renderShowSongRow = function (array $options, ?int $selectedSongId): void {
            ?>
            <div class="field is-grouped show-song-row" data-show-song-row>
              <div class="control">
                <span class="icon show-song-handle" title="Drag to reorder"><i class="fa-solid fa-grip-vertical"></i></span>
              </div>
              <div class="control is-expanded">
                <div class="select is-fullwidth">
                  <select name="show_songs[]" class="show-song-select">
                    <option value="">Select a song…</option>
                    <?php foreach ($options as $song): ?>
                      <option value="<?php echo (int) $song['id']; ?>"<?php echo $selectedSongId !== null && (int) $song['id'] === $selectedSongId ? ' selected' : ''; ?>>
                        <?php echo htmlspecialchars((string) $song['name']); ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="control">
                <button type="button" class="delete show-song-remove" title="Remove song" aria-label="Remove song"></button>
              </div>
            </div>
            <?php
        };
        foreach ($selectedSongIds as $selectedSongId) {
            $renderShowSongRow($teamSongOptions, (int) $selectedSongId);
        }
        $renderShowSongRow($teamSongOptions, null);
        ?>
      </div>
      <?php if ($teamSongOptions === []): ?>
        <p class="help">No songs in this team yet — add songs in the Songs tab first.</p>
      <?php endif; ?>
    </div>

    <div class="field">
      <label for="show_notes" class="label">Notes</label>
      <div class="control">
        <textarea id="show_notes" name="notes" class="textarea" rows="5"><?php echo htmlspecialchars((string) ($formValues['notes'] ?? '')); ?></textarea>
      </div>
    </div>

    <div class="buttons">
      <button type="submit" class="button is-primary"><?php echo $isEdit ? 'Update Show' : 'Add Show'; ?></button>
      <a href="<?php echo htmlspecialchars($cancelUrl); ?>" class="button">Cancel</a>
    </div>
  </form>

  <?php
    $linkEditorSourceType = 'show';
    $linkEditorSourceId = $isEdit && $editShow ? (int) $editShow['id'] : 0;
    $linkEditorMailboxId = 0;
    $linkEditorSearchTypes = 'contact,venue,email,task,show';
    $linkEditorLinks = $linkEditorLinks;
    $linkEditorLocalOnly = true;
    $linkEditorCollectorSelector = '#show-link-collector';
    require __DIR__ . '/../../../partials/link_editor_modal.php';
  ?>

</div>
