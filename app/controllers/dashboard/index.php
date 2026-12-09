<?php
require_once __DIR__ . '/../../models/auth/check.php';
require_once __DIR__ . '/../../models/core/database.php';
require_once __DIR__ . '/../../models/communication/email_helpers.php';
require_once __DIR__ . '/../../models/communication/team_helpers.php';
require_once __DIR__ . '/../../models/dashboard/email_helpers.php';
require_once __DIR__ . '/../../models/calendar/subscriptions.php';
require_once __DIR__ . '/../../views/core/layout.php';

$calendarTeams = [];
$calendarSubscriptionTeamIds = [];
$calendarSubscriptionError = '';
$calendarError = '';
try {
    $calendarPdo = getDatabaseConnection();
    $calendarTeams = fetchUserTeams($calendarPdo, (int) ($currentUser['user_id'] ?? 0));
} catch (Throwable $error) {
    $calendarError = 'Unable to load your teams for the calendar.';
    try {
        logAction($currentUser['user_id'] ?? null, 'dashboard_calendar_teams_error', $error->getMessage());
    } catch (Throwable $loggingError) {
        // Keep the dashboard's team-loading error visible when the database is unavailable.
    }
}

$unreadEmails = [];

if ($calendarError === '' && $calendarTeams !== []) {
    try {
        $calendarSubscriptionTeamIds = fetchCalendarSubscriptionTeamIds($calendarPdo, (int) ($currentUser['user_id'] ?? 0));
    } catch (Throwable $error) {
        $calendarSubscriptionError = 'Unable to load calendar subscription status.';
        try {
            logAction($currentUser['user_id'] ?? null, 'dashboard_calendar_subscription_status_error', 'Failed to load subscription status.');
        } catch (Throwable $loggingError) {
            // Keep the dashboard available when subscription-status logging fails.
        }
    }
}
$unreadEmailsError = '';
try {
    $mailPdo = getDatabaseConnection();
    $accessibleMailboxes = fetchAccessibleMailboxes($mailPdo, (int) ($currentUser['user_id'] ?? 0));
    $unreadEmails = fetchDashboardUnreadEmails($mailPdo, $accessibleMailboxes);
} catch (Throwable $error) {
    $unreadEmailsError = 'Unable to load unread emails.';
    try {
        logAction($currentUser['user_id'] ?? null, 'dashboard_unread_email_load_error', $error->getMessage());
    } catch (Throwable $loggingError) {
        // Keep the unread-mail error visible when logging is unavailable.
    }
}

require __DIR__ . '/../../views/dashboard/index.php';
