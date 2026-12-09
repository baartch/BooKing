<?php

/** Create or rotate a private URL token for one user/team pair. */
function generateCalendarSubscription(PDO $pdo, int $userId, int $teamId): string
{
    if (!calendarUserHasTeamAccess($pdo, $userId, $teamId)) {
        throw new RuntimeException('You do not have access to this team.');
    }

    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        'INSERT INTO calendar_subscriptions (user_id, team_id, token_hash)
         VALUES (:user_id, :team_id, :token_hash)
         ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), created_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        ':user_id' => $userId,
        ':team_id' => $teamId,
        ':token_hash' => $tokenHash,
    ]);

    return $token;
}

/** Revoke a user's subscription URL for a team. */
function revokeCalendarSubscription(PDO $pdo, int $userId, int $teamId): void
{
    if (!calendarUserHasTeamAccess($pdo, $userId, $teamId)) {
        throw new RuntimeException('You do not have access to this team.');
    }

    $stmt = $pdo->prepare(
        'DELETE FROM calendar_subscriptions WHERE user_id = :user_id AND team_id = :team_id'
    );
    $stmt->execute([':user_id' => $userId, ':team_id' => $teamId]);
}

/** Resolve a bearer token only when its user still exists and is a team member. */
function resolveCalendarSubscription(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT cs.user_id, cs.team_id
         FROM calendar_subscriptions cs
         JOIN users u ON u.id = cs.user_id
         JOIN team_members tm ON tm.user_id = cs.user_id AND tm.team_id = cs.team_id
         WHERE cs.token_hash = :token_hash
         LIMIT 1'
    );
    $stmt->execute([':token_hash' => hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return ['userId' => (int) $row['user_id'], 'teamId' => (int) $row['team_id']];
}

function calendarUserHasTeamAccess(PDO $pdo, int $userId, int $teamId): bool
{
    if ($userId <= 0 || $teamId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare(
        'SELECT 1 FROM team_members WHERE user_id = :user_id AND team_id = :team_id LIMIT 1'
    );
    $stmt->execute([':user_id' => $userId, ':team_id' => $teamId]);
    return (bool) $stmt->fetchColumn();
}

/** Canonical HTTPS origin/path; never derive subscription URLs from Host. */
function getCalendarCanonicalBaseUrl(): string
{
    if (!defined('CALENDAR_CANONICAL_BASE_URL')) {
        throw new RuntimeException('Calendar canonical base URL is not configured.');
    }
    return normalizeCalendarCanonicalBaseUrl((string) CALENDAR_CANONICAL_BASE_URL);
}

function normalizeCalendarCanonicalBaseUrl(string $baseUrl): string
{
    $baseUrl = rtrim(trim($baseUrl), '/');
    $parts = parse_url($baseUrl);
    if (preg_match('/[\x00-\x20\x7F]/', $baseUrl) || !is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || trim((string) ($parts['host'] ?? '')) === ''
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('Calendar canonical base URL must be an HTTPS origin with an optional base path.');
    }
    return $baseUrl;
}

function buildCalendarSubscriptionUrl(string $token): string
{
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        throw new InvalidArgumentException('Calendar subscription token is invalid.');
    }
    return getCalendarCanonicalBaseUrl() . '/app/controllers/calendar/feed.php?token=' . rawurlencode($token);
}

/** Stable installation UID namespace, generated once and stored in settings. */
function getCalendarUidNamespace(PDO $pdo): string
{
    $key = 'calendar_uid_namespace';
    $select = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = :setting_key LIMIT 1');
    $select->execute([':setting_key' => $key]);
    $namespace = $select->fetchColumn();
    if (is_string($namespace) && preg_match('/^[a-f0-9]{32}$/', $namespace)) {
        return $namespace;
    }

    $candidate = bin2hex(random_bytes(16));
    $insert = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value)
         ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key)'
    );
    $insert->execute([':setting_key' => $key, ':setting_value' => $candidate]);

    $select->execute([':setting_key' => $key]);
    $namespace = $select->fetchColumn();
    if (!is_string($namespace) || !preg_match('/^[a-f0-9]{32}$/', $namespace)) {
        throw new RuntimeException('Unable to create calendar UID namespace.');
    }
    return $namespace;
}

/** Active subscription team IDs for a dashboard owner (never returns tokens). */
function fetchCalendarSubscriptionTeamIds(PDO $pdo, int $userId): array
{
    if ($userId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT team_id FROM calendar_subscriptions WHERE user_id = :user_id');
    $stmt->execute([':user_id' => $userId]);
    return array_values(array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'team_id')));
}

/** Process a CSRF-validated dashboard action. */
function processCalendarSubscriptionAction(PDO $pdo, int $userId, array $input): array
{
    $action = (string) ($input['action'] ?? '');
    $teamValue = $input['team_id'] ?? null;
    if (!in_array($action, ['generate', 'revoke'], true)
        || (!is_string($teamValue) && !is_int($teamValue))) {
        return ['status' => 400, 'body' => ['error' => 'Invalid calendar subscription action.']];
    }
    $teamId = filter_var($teamValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($teamId === false) {
        return ['status' => 400, 'body' => ['error' => 'Invalid calendar subscription action.']];
    }
    if (!calendarUserHasTeamAccess($pdo, $userId, (int) $teamId)) {
        return ['status' => 403, 'body' => ['error' => 'You do not have access to this team.']];
    }

    try {
        if ($action === 'generate') {
            // Validate configuration before rotating a token, so failures do not orphan a secret.
            getCalendarCanonicalBaseUrl();
            $hasActiveSubscription = in_array((int) $teamId, fetchCalendarSubscriptionTeamIds($pdo, $userId), true);
            $confirmReplace = (string) ($input['confirm_replace'] ?? '') === '1';
            if ($hasActiveSubscription && !$confirmReplace) {
                return ['status' => 409, 'body' => ['error' => 'An active URL exists; confirm regeneration.']];
            }
            $token = generateCalendarSubscription($pdo, $userId, (int) $teamId);
            return [
                'status' => 200,
                'body' => ['active' => true, 'url' => buildCalendarSubscriptionUrl($token)],
            ];
        }

        revokeCalendarSubscription($pdo, $userId, (int) $teamId);
        return ['status' => 200, 'body' => ['active' => false]];
    } catch (Throwable) {
        return ['status' => 500, 'body' => ['error' => 'Unable to update calendar subscription.']];
    }
}

/** Permanently remove subscription tokens for users absent from a team roster. */
function revokeCalendarSubscriptionsForNonMembers(PDO $pdo, int $teamId): void
{
    if ($teamId <= 0) {
        return;
    }
    $stmt = $pdo->prepare(
        'DELETE FROM calendar_subscriptions
         WHERE team_id = :team_id
           AND user_id NOT IN (
             SELECT user_id FROM team_members WHERE team_id = :membership_team_id
           )'
    );
    $stmt->execute([
        ':team_id' => $teamId,
        ':membership_team_id' => $teamId,
    ]);
}
