<?php
require_once __DIR__ . '/../../models/auth/check.php';
require_once __DIR__ . '/../../models/core/database.php';
require_once __DIR__ . '/../../models/communication/email_helpers.php';
require_once __DIR__ . '/../../models/communication/unsubscribe_helpers.php';
require_once __DIR__ . '/../../models/core/form_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

verifyCsrfToken();

$userId = (int) ($currentUser['user_id'] ?? 0);
$mailboxId = (int) ($_POST['mailbox_id'] ?? 0);
$emailId = (int) ($_POST['email_id'] ?? 0);

$redirectParams = [
    'tab' => 'email',
    'mailbox_id' => $mailboxId,
    'folder' => (string) ($_POST['folder'] ?? 'inbox'),
    'sort' => (string) ($_POST['sort'] ?? 'received_desc'),
    'filter' => (string) ($_POST['filter'] ?? ''),
    'page' => (int) ($_POST['page'] ?? 1),
    'message_id' => $emailId
];
$redirectWithNotice = static function (string $notice) use (&$redirectParams): void {
    $redirectParams['notice'] = $notice;
    header('Location: ' . BASE_PATH . '/app/controllers/communication/index.php?' . http_build_query($redirectParams));
    exit;
};

if ($mailboxId <= 0 || $emailId <= 0) {
    $redirectWithNotice('unsubscribe_failed');
}

try {
    $pdo = getDatabaseConnection();
    $mailbox = ensureMailboxAccess($pdo, $mailboxId, $userId);
    if (!$mailbox) {
        $redirectWithNotice('unsubscribe_failed');
    }

    $message = fetchEmailMessageForMailbox($emailId, $mailboxId, $userId);
    if (!$message) {
        $redirectWithNotice('unsubscribe_failed');
    }

    $info = extractUnsubscribeInfo((string) ($message['raw_headers'] ?? ''));
    if (empty($info['oneClick']) || empty($info['http'])) {
        $redirectWithNotice('unsubscribe_failed');
    }

    $target = extractUnsubscribeTarget($info['http']);
    if ($target === null) {
        $redirectWithNotice('unsubscribe_failed');
    }

    $host = $target['host'];
    session_write_close();
    $result = sendOneClickUnsubscribeRequest($target['url']);
    if (!empty($result['ok'])) {
        logAction($userId, 'email_unsubscribe', sprintf('Email %d unsubscribed via %s', $emailId, $host));
        $redirectWithNotice('unsubscribed');
    }

    $status = (int) ($result['status'] ?? 0);
    $error = (string) ($result['error'] ?? 'Unknown unsubscribe error');
    logAction(
        $userId,
        'email_unsubscribe_error',
        sprintf('Email %d unsubscribe via %s failed (status %d, error %s)', $emailId, $host, $status, $error)
    );
    $redirectWithNotice('unsubscribe_failed');
} catch (Throwable $error) {
    logAction(
        $userId,
        'email_unsubscribe_error',
        sprintf('Email %d unsubscribe failed during processing', $emailId)
    );
    $redirectWithNotice('unsubscribe_failed');
}
