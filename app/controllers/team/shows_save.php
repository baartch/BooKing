<?php
require_once __DIR__ . '/../../models/auth/check.php';
require_once __DIR__ . '/../../models/core/database.php';
require_once __DIR__ . '/../../models/core/form_helpers.php';
require_once __DIR__ . '/../../models/communication/team_helpers.php';
require_once __DIR__ . '/../../models/team/shows.php';
require_once __DIR__ . '/../../models/team/show_datetime.php';
require_once __DIR__ . '/../../models/team/show_songs.php';
require_once __DIR__ . '/../../models/core/object_links.php';
require_once __DIR__ . '/../../models/core/link_scope.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

verifyCsrfToken();

$userId = (int) ($currentUser['user_id'] ?? 0);
$baseUrl = BASE_PATH . '/app/controllers/team/index.php';
$searchQuery = trim((string) ($_POST['q'] ?? ''));
$teamId = (int) ($_POST['team_id'] ?? 0);

$redirectParams = ['tab' => 'shows'];
if ($teamId > 0) {
    $redirectParams['team_id'] = $teamId;
}
if ($searchQuery !== '') {
    $redirectParams['q'] = $searchQuery;
}

$action = (string) ($_POST['action'] ?? '');
$showId = (int) ($_POST['show_id'] ?? 0);

$payload = [
    'name' => trim((string) ($_POST['name'] ?? '')),
    'show_date' => trim((string) ($_POST['show_date'] ?? '')),
    'show_start_time' => trim((string) ($_POST['show_start_time'] ?? '')),
    'show_end_date' => trim((string) ($_POST['show_end_date'] ?? '')),
    'show_end_time' => trim((string) ($_POST['show_end_time'] ?? '')),
    'browser_timezone' => trim((string) ($_POST['browser_timezone'] ?? '')),
    'original_start_utc' => trim((string) ($_POST['original_start_utc'] ?? '')),
    'original_end_utc' => trim((string) ($_POST['original_end_utc'] ?? '')),
    'is_all_day' => isset($_POST['all_day']) ? '1' : '0',
    'venue_text' => trim((string) ($_POST['venue_text'] ?? '')),
    'artist_fee' => trim((string) ($_POST['artist_fee'] ?? '')),
    'entrance_fee' => trim((string) ($_POST['entrance_fee'] ?? '')),
    'state' => trim((string) ($_POST['state'] ?? 'provisional')),
    'notes' => trim((string) ($_POST['notes'] ?? '')),
    'links' => is_array($_POST['link_items'] ?? null) ? $_POST['link_items'] : []
];

$songInput = normalizeShowSongInput($_POST);

$errors = [];
$schedule = normalizeShowScheduleInput($payload, $action === 'update_show');
$errors = array_merge($errors, $schedule['errors']);

if (!in_array($payload['state'], ['provisional', 'definitely', 'canceled'], true)) {
    $errors[] = 'Show state is invalid.';
}

$normalizedArtistFeeInput = str_replace(',', '.', $payload['artist_fee']);
if ($normalizedArtistFeeInput !== '' && (!is_numeric($normalizedArtistFeeInput) || (float) $normalizedArtistFeeInput < 0)) {
    $errors[] = 'Artist fee must be a non-negative amount.';
}

$normalizedEntranceFeeInput = str_replace(',', '.', $payload['entrance_fee']);
if ($normalizedEntranceFeeInput !== '' && (!is_numeric($normalizedEntranceFeeInput) || (float) $normalizedEntranceFeeInput < 0)) {
    $errors[] = 'Entrance fee must be a non-negative amount.';
}

if (!in_array($action, ['create_show', 'update_show'], true)) {
    $errors[] = 'Unknown action.';
}

foreach ($songInput['errors'] as $songError) {
    $errors[] = $songError;
}

if ($errors) {
    setFormFlash('team_show_form', [
        'name' => $payload['name'],
        'show_date' => $payload['show_date'],
        'show_start_time' => $payload['show_start_time'],
        'show_end_date' => $payload['show_end_date'],
        'show_end_time' => $payload['show_end_time'],
        'browser_timezone' => $payload['browser_timezone'],
        'is_all_day' => $payload['is_all_day'],
        'venue_text' => $payload['venue_text'],
        'artist_fee' => $payload['artist_fee'],
        'entrance_fee' => $payload['entrance_fee'],
        'state' => array_key_exists('state', $_POST) ? $payload['state'] : null,
        'notes' => $payload['notes'],
        'show_songs' => $songInput['song_ids'],
    ]);
    if ($action === 'update_show' && $showId > 0) {
        $redirectParams['show_id'] = $showId;
        $redirectParams['mode'] = 'edit';
    } elseif ($action === 'create_show') {
        $redirectParams['mode'] = 'new';
    }
    $redirectParams['notice'] = 'show_error';
    $redirectParams['error'] = (string) ($errors[0] ?? 'Validation failed.');
    header('Location: ' . $baseUrl . '?' . http_build_query($redirectParams));
    exit;
}

try {
    $pdo = getDatabaseConnection();

    if ($teamId <= 0 || !userHasTeamAccess($pdo, $userId, $teamId)) {
        logAction($userId, 'team_show_access_denied', sprintf('Denied team access for show save. team_id=%d', $teamId));
        header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, ['notice' => 'show_error'])));
        exit;
    }


    assertTeamShowDatetimeMigrationComplete($pdo, $teamId);
    $songIds = $songInput['song_ids'];
    if ($songIds !== []) {
        $teamSongIds = array_map('intval', array_column(fetchTeamSongOptions($pdo, $teamId), 'id'));
        if (array_diff($songIds, $teamSongIds) !== []) {
            logAction($userId, 'team_show_save_rejected', sprintf('Rejected song outside team scope. team_id=%d', $teamId));
            setFormFlash('team_show_form', [
                'name' => $payload['name'],
                'show_date' => $payload['show_date'],
                'show_start_time' => $payload['show_start_time'],
                'show_end_date' => $payload['show_end_date'],
                'show_end_time' => $payload['show_end_time'],
                'browser_timezone' => $payload['browser_timezone'],
        'is_all_day' => $payload['is_all_day'],
                'venue_text' => $payload['venue_text'],
                'artist_fee' => $payload['artist_fee'],
                'entrance_fee' => $payload['entrance_fee'],
                'state' => array_key_exists('state', $_POST) ? $payload['state'] : null,
                'notes' => $payload['notes'],
                'show_songs' => $songIds,
            ]);
            if ($action === 'update_show' && $showId > 0) {
                $redirectParams['show_id'] = $showId;
                $redirectParams['mode'] = 'edit';
            } elseif ($action === 'create_show') {
                $redirectParams['mode'] = 'new';
            }
            $redirectParams['error'] = 'All songs must belong to the selected team.';
            header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, ['notice' => 'show_error'])));
            exit;
        }
    }

    $artistFee = $normalizedArtistFeeInput !== '' ? (float) $normalizedArtistFeeInput : null;
    $entranceFee = $normalizedEntranceFeeInput !== '' ? (float) $normalizedEntranceFeeInput : null;

    $rawLinkItems = array_filter(array_map('trim', $payload['links']));
    $normalizedLinkInput = [];
    foreach ($rawLinkItems as $linkItem) {
        [$type, $id] = array_pad(explode(':', (string) $linkItem, 2), 2, '');
        $normalizedLinkInput[] = [
            'type' => $type,
            'id' => (int) $id,
        ];
    }
    $normalizedLinks = normalizeLinkItems($normalizedLinkInput);
    $resolvedVenueText = resolveAutoVenueText($pdo, $payload['venue_text'], $normalizedLinks);

    // If link collector failed to submit but a venue link was chosen locally,
    // recover from direct post fields as fallback.
    if (!$normalizedLinks) {
        $fallbackLinkType = trim((string) ($_POST['link_type'] ?? ''));
        $fallbackLinkId = (int) ($_POST['link_id'] ?? 0);
        if ($fallbackLinkType !== '' && $fallbackLinkId > 0) {
            $normalizedLinks = normalizeLinkItems([['type' => $fallbackLinkType, 'id' => $fallbackLinkId]]);
            $resolvedVenueText = resolveAutoVenueText($pdo, $payload['venue_text'], $normalizedLinks);
        }
    }

    if ($action === 'create_show') {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO team_shows
                (team_id, name, show_date, show_time, show_start_utc, show_end_utc, venue_text, artist_fee, entrance_fee, notes, created_by, state)
             VALUES
                (:team_id, :name, :show_date, NULL, :show_start_utc, :show_end_utc, :venue_text, :artist_fee, :entrance_fee, :notes, :created_by, :state)'
        );
        $stmt->execute([
            ':team_id' => $teamId,
            ':name' => normalizeOptionalString($payload['name']),
            ':show_date' => $schedule['date'],
            ':show_start_utc' => $schedule['startUtc'],
            ':show_end_utc' => $schedule['endUtc'],
            ':venue_text' => normalizeOptionalString((string) ($resolvedVenueText ?? '')),
            ':artist_fee' => $artistFee,
            ':entrance_fee' => $entranceFee,
            ':state' => $payload['state'],
            ':notes' => normalizeOptionalString($payload['notes']),
            ':created_by' => $userId > 0 ? $userId : null,
        ]);

        $newId = (int) $pdo->lastInsertId();
        clearObjectLinks($pdo, 'show', $newId, $teamId, null);
        foreach ($normalizedLinks as $link) {
            createObjectLink($pdo, 'show', $newId, (string) ($link['type'] ?? ''), (int) ($link['id'] ?? 0), $teamId, null);
        }

        replaceShowSongs($pdo, $newId, $teamId, $songIds);

        $pdo->commit();
        logAction($userId, 'team_show_created', sprintf('Created show %d', $newId));

        header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, [
            'notice' => 'show_created',
            'show_id' => $newId,
        ])));
        exit;
    }

    if ($showId <= 0) {
        header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, ['notice' => 'show_error'])));
        exit;
    }

    $existing = fetchTeamShow($pdo, $teamId, $showId);
    if (!$existing) {
        header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, ['notice' => 'show_error'])));
        exit;
    }

    if (!array_key_exists('state', $_POST)) {
        $payload['state'] = (string) ($existing['state'] ?? 'provisional');
    }

    if (!empty($schedule['preservedOriginal'])
        && ((string) ($existing['show_start_utc'] ?? '') !== $payload['original_start_utc']
            || (string) ($existing['show_end_utc'] ?? '') !== $payload['original_end_utc'])) {
        setFormFlash('team_show_form', [
            'name' => $payload['name'],
            'show_date' => $payload['show_date'],
            'show_start_time' => $payload['show_start_time'],
            'show_end_date' => $payload['show_end_date'],
            'show_end_time' => $payload['show_end_time'],
            'browser_timezone' => $payload['browser_timezone'],
            'is_all_day' => $payload['is_all_day'],
            'venue_text' => $payload['venue_text'],
            'artist_fee' => $payload['artist_fee'],
            'entrance_fee' => $payload['entrance_fee'],
            'state' => $payload['state'],
            'notes' => $payload['notes'],
            'show_songs' => $songIds,
        ]);
        $redirectParams['show_id'] = $showId;
        $redirectParams['mode'] = 'edit';
        $redirectParams['notice'] = 'show_error';
        $redirectParams['error'] = 'The saved show changed. Reload and try again.';
        header('Location: ' . $baseUrl . '?' . http_build_query($redirectParams));
        exit;
    }

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'UPDATE team_shows
         SET name = :name,
             show_date = :show_date,
             show_time = :show_time,
             show_start_utc = :show_start_utc,
             show_end_utc = :show_end_utc,
             venue_text = :venue_text,
             artist_fee = :artist_fee,
             entrance_fee = :entrance_fee,
             state = :state,
             notes = :notes
         WHERE id = :id AND team_id = :team_id'
    );
    $stmt->execute([
        ':name' => normalizeOptionalString($payload['name']),
        ':show_date' => $schedule['date'],
        ':show_time' => showLegacyTimeForUpdate(isset($existing['show_time']) ? (string) $existing['show_time'] : null, $schedule),
        ':show_start_utc' => $schedule['startUtc'],
        ':show_end_utc' => $schedule['endUtc'],
        ':venue_text' => normalizeOptionalString((string) ($resolvedVenueText ?? '')),
        ':artist_fee' => $artistFee,
        ':entrance_fee' => $entranceFee,
        ':state' => $payload['state'],
        ':notes' => normalizeOptionalString($payload['notes']),
        ':id' => (int) $existing['id'],
        ':team_id' => $teamId,
    ]);

    clearObjectLinks($pdo, 'show', (int) $existing['id'], $teamId, null);
    foreach ($normalizedLinks as $link) {
        createObjectLink($pdo, 'show', (int) $existing['id'], (string) ($link['type'] ?? ''), (int) ($link['id'] ?? 0), $teamId, null);
    }

    replaceShowSongs($pdo, (int) $existing['id'], $teamId, $songIds);

    $pdo->commit();
    logAction($userId, 'team_show_updated', sprintf('Updated show %d', (int) $existing['id']));

    header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, [
        'notice' => 'show_updated',
        'show_id' => (int) $existing['id'],
    ])));
    exit;
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    logAction($userId, 'team_show_save_error', $error->getMessage());
    header('Location: ' . $baseUrl . '?' . http_build_query(array_merge($redirectParams, ['notice' => 'show_error'])));
    exit;
}
