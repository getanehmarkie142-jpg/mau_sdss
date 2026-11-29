<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/messaging_functions.php';

$messaging = requireMessagingRole();
$user = getCurrentUser();
$pdo = getPDO();
$messageNotice = '';
$noticeType = 'success';
$composeSubject = '';
$composeMessage = '';
$replyTo = null;
$editingMessageId = 0;

$counterpartStmt = $pdo->prepare('SELECT id, full_name, username, phone FROM users WHERE role = :role AND status = "ACTIVE" ORDER BY id LIMIT 1');
$counterpartStmt->execute([':role' => $messaging['counterpart']]);
$counterpart = $counterpartStmt->fetch(PDO::FETCH_ASSOC);
$counterpartPhone = $counterpart ? (preg_replace('/[^0-9+]/', '', trim((string) ($counterpart['phone'] ?? ''))) ?: '') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken()) {
            throw new InvalidArgumentException('Invalid request token. Please refresh and try again.');
        }
        $action = (string) ($_POST['action'] ?? 'send');
        if ($action === 'delete' || $action === 'delete_sent') {
            $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($messageId === false || $messageId === null) {
                throw new InvalidArgumentException('Invalid message selected.');
            }
            if ($action === 'delete_sent') {
                $delete = $pdo->prepare('DELETE FROM messages WHERE id = :id AND sender_id = :sender_id AND sender_role = :sender_role');
                $delete->execute([
                    ':id' => (int) $messageId,
                    ':sender_id' => $messaging['user_id'],
                    ':sender_role' => $messaging['role'],
                ]);
            } else {
                $delete = $pdo->prepare('DELETE FROM messages WHERE id = :id AND receiver_id = :receiver_id AND receiver_role = :receiver_role');
                $delete->execute([
                    ':id' => (int) $messageId,
                    ':receiver_id' => $messaging['user_id'],
                    ':receiver_role' => $messaging['role'],
                ]);
            }
            if ($delete->rowCount() !== 1) {
                throw new InvalidArgumentException('Message not found or already deleted.');
            }
            $messageNotice = 'Message deleted successfully.';
        } elseif ($action === 'update') {
            $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($messageId === false || $messageId === null) {
                throw new InvalidArgumentException('Invalid message selected.');
            }
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $body = trim((string) ($_POST['message'] ?? ''));
            if ($subject === '' || mb_strlen($subject) > 200) {
                throw new InvalidArgumentException('Subject is required and must be 200 characters or fewer.');
            }
            if ($body === '' || mb_strlen($body) > 10000) {
                throw new InvalidArgumentException('Message is required and must be 10,000 characters or fewer.');
            }
            $update = $pdo->prepare('UPDATE messages SET subject = :subject, message = :message WHERE id = :id AND sender_id = :sender_id AND sender_role = :sender_role');
            $update->execute([
                ':subject' => $subject,
                ':message' => $body,
                ':id' => (int) $messageId,
                ':sender_id' => $messaging['user_id'],
                ':sender_role' => $messaging['role'],
            ]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('Message not found or cannot be edited.');
            }
            $messageNotice = 'Message updated successfully.';
        } else {
            if (!$counterpart) {
                throw new InvalidArgumentException('The allowed recipient account is not available.');
            }
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $body = trim((string) ($_POST['message'] ?? ''));
            if ($subject === '' || mb_strlen($subject) > 200) {
                throw new InvalidArgumentException('Subject is required and must be 200 characters or fewer.');
            }
            if ($body === '' || mb_strlen($body) > 10000) {
                throw new InvalidArgumentException('Message is required and must be 10,000 characters or fewer.');
            }
            $send = $pdo->prepare('INSERT INTO messages (sender_id, sender_role, receiver_id, receiver_role, subject, message) VALUES (:sender_id, :sender_role, :receiver_id, :receiver_role, :subject, :message)');
            $send->execute([
                ':sender_id' => $messaging['user_id'],
                ':sender_role' => $messaging['role'],
                ':receiver_id' => (int) $counterpart['id'],
                ':receiver_role' => $messaging['counterpart'],
                ':subject' => $subject,
                ':message' => $body,
            ]);
            $messageNotice = 'Message sent successfully.';
        }
    } catch (InvalidArgumentException $exception) {
        $messageNotice = $exception->getMessage();
        $noticeType = 'error';
        $composeSubject = trim((string) ($_POST['subject'] ?? ''));
        $composeMessage = trim((string) ($_POST['message'] ?? ''));
        if (($action ?? '') === 'update') {
            $editingMessageId = (int) ($_POST['message_id'] ?? 0);
        }
    } catch (Throwable $exception) {
        error_log('Messaging send error: ' . $exception->getMessage());
        $messageNotice = 'Unable to send message. Please try again.';
        $noticeType = 'error';
    }
}

$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($editId !== false && $editId !== null) {
    $edit = $pdo->prepare('SELECT id, subject, message FROM messages WHERE id = :id AND sender_id = :sender_id AND sender_role = :sender_role LIMIT 1');
    $edit->execute([
        ':id' => (int) $editId,
        ':sender_id' => $messaging['user_id'],
        ':sender_role' => $messaging['role'],
    ]);
    $editingMessage = $edit->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($editingMessage) {
        $editingMessageId = (int) $editingMessage['id'];
        $composeSubject = (string) $editingMessage['subject'];
        $composeMessage = (string) $editingMessage['message'];
    }
}

$openId = filter_var($_GET['open'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$openedMessage = null;
if ($openId !== false && $openId !== null) {
    $open = $pdo->prepare('SELECT m.*, sender.full_name AS sender_name, receiver.full_name AS receiver_name FROM messages m INNER JOIN users sender ON sender.id = m.sender_id INNER JOIN users receiver ON receiver.id = m.receiver_id WHERE m.id = :id AND (m.sender_id = :sender_user_id OR m.receiver_id = :receiver_user_id) AND m.sender_role = "registrar_officer" AND m.receiver_role = "registrar_officer" LIMIT 1');
    $open->execute([
        ':id' => (int) $openId,
        ':sender_user_id' => $messaging['user_id'],
        ':receiver_user_id' => $messaging['user_id'],
    ]);
    $openedMessage = $open->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($openedMessage && (int) $openedMessage['receiver_id'] === $messaging['user_id'] && !(int) $openedMessage['is_read']) {
        $markRead = $pdo->prepare('UPDATE messages SET is_read = 1, read_at = CURRENT_TIMESTAMP WHERE id = :id AND receiver_id = :user_id');
        $markRead->execute([':id' => (int) $openId, ':user_id' => $messaging['user_id']]);
        $openedMessage['is_read'] = 1;
    }
    if ($openedMessage && (int) $openedMessage['sender_id'] !== $messaging['user_id']) {
        $composeSubject = str_starts_with((string) $openedMessage['subject'], 'Re: ') ? (string) $openedMessage['subject'] : 'Re: ' . $openedMessage['subject'];
        $replyTo = $openedMessage;
    }
}

$inboxStmt = $pdo->prepare('SELECT m.id, m.subject, m.message, m.is_read, m.created_at, u.full_name AS sender_name FROM messages m INNER JOIN users u ON u.id = m.sender_id WHERE m.receiver_id = :user_id AND m.receiver_role = :role ORDER BY m.created_at DESC');
$inboxStmt->execute([':user_id' => $messaging['user_id'], ':role' => $messaging['role']]);
$inbox = $inboxStmt->fetchAll(PDO::FETCH_ASSOC);
$sentStmt = $pdo->prepare('SELECT m.id, m.subject, m.message, m.is_read, m.created_at, u.full_name AS receiver_name FROM messages m INNER JOIN users u ON u.id = m.receiver_id WHERE m.sender_id = :user_id AND m.sender_role = :role ORDER BY m.created_at DESC');
$sentStmt->execute([':user_id' => $messaging['user_id'], ':role' => $messaging['role']]);
$sent = $sentStmt->fetchAll(PDO::FETCH_ASSOC);
$unreadCount = getUnreadMessageCount($pdo, $messaging['user_id']);
$activePage = 'Messages';

function messagingPageEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function messagingPreview(string $value): string
{
    return messagingPageEscape(mb_strimwidth($value, 0, 90, '...'));
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Messages | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .message-page {
            --message-ink: #14213d;
            --message-teal: #087f8c;
            --message-teal-soft: #e7f7f5;
            --message-coral: #e76f51;
            --message-gold: #e9b949;
            --message-line: #dce7ed;
        }

        .message-page .topbar {
            border-bottom: 3px solid var(--message-teal);
            min-height: 116px;
            padding: 22px 26px;
            background: linear-gradient(120deg, #ffffff 0%, #f5fbff 48%, #e7f7f5 100%);
        }

        .message-page .topbar>div:first-child {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .message-page .header-mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 56px;
            height: 56px;
            flex: 0 0 56px;
            border-radius: 17px;
            background: linear-gradient(145deg, #087f8c, #0f9b9a);
            color: #fff;
            font-size: 1.35rem;
            box-shadow: 0 12px 24px rgba(8, 127, 140, .2);
        }

        .message-page .header-copy {
            min-width: 0;
        }

        .message-page .header-copy .helper-text {
            margin: 0 0 5px;
            color: #087f8c;
            font-size: .75rem;
            font-weight: 800;
            letter-spacing: .11em;
            text-transform: uppercase;
        }

        .message-page .header-copy .header-description {
            margin: 7px 0 0;
            color: #64748b;
            font-size: .9rem;
        }

        .message-page .sidebar .nav-link-messages {
            background: linear-gradient(90deg, rgba(15, 155, 154, .2), rgba(59, 130, 246, .1));
            border-color: rgba(45, 212, 191, .35);
        }

        .message-page .sidebar .nav-link-appeals {
            background: linear-gradient(90deg, rgba(233, 185, 73, .12), rgba(245, 158, 11, .06));
            border-color: rgba(233, 185, 73, .2);
        }

        .message-page .sidebar .nav-link-appeals:hover,
        .message-page .sidebar .nav-link-appeals:focus-visible {
            background: linear-gradient(90deg, rgba(233, 185, 73, .24), rgba(245, 158, 11, .1));
            border-color: rgba(233, 185, 73, .42);
        }

        .message-page .sidebar .nav-link-appeals i {
            color: #f6c453;
        }

        .message-page .page-title {
            color: var(--message-ink);
        }

        .message-page .page-title>.badge,
        .message-page h2>.badge {
            background: var(--message-gold);
            color: #503b08;
            border-radius: 999px;
            padding: .18rem .55rem;
            font-size: .72em;
            vertical-align: middle;
        }

        .message-page .message-compose {
            border-top: 5px solid var(--message-teal);
            background: linear-gradient(135deg, #ffffff 0%, var(--message-teal-soft) 100%);
        }

        .message-page .message-compose h2 {
            color: var(--message-teal);
        }

        .message-page .recipient-line {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            flex-wrap: wrap;
            margin-bottom: 1.1rem;
        }

        .message-page .recipient-line p {
            margin: 0;
        }

        .message-page .call-button {
            display: inline-flex;
            align-items: center;
            gap: .45rem;
            color: #fff;
            background: var(--message-coral);
            border-color: var(--message-coral);
            text-decoration: none;
        }

        .message-page .call-button:hover {
            background: #cf563b;
        }

        .message-page .message-form {
            display: grid;
            gap: 1rem;
        }

        .message-page .message-form label {
            display: grid;
            gap: .42rem;
            color: var(--message-ink);
            font-weight: 700;
        }

        .message-page .message-form input,
        .message-page .message-form textarea {
            width: 100%;
            box-sizing: border-box;
            border: 1px solid #c8d7df;
            border-radius: 9px;
            padding: .78rem .9rem;
            background: #fff;
            color: var(--message-ink);
            font: inherit;
        }

        .message-page .message-form textarea {
            min-height: 140px;
            resize: vertical;
        }

        .message-page .message-form input:focus,
        .message-page .message-form textarea:focus {
            outline: 3px solid rgba(8, 127, 140, .16);
            border-color: var(--message-teal);
        }

        .message-page .message-form .button.primary {
            justify-self: start;
            background: var(--message-teal);
            border-color: var(--message-teal);
        }

        .message-page .message-form .button.primary:hover {
            background: #066771;
        }

        .message-page .message-list {
            border-top: 4px solid var(--message-teal);
        }

        .message-page .message-list.sent-list {
            border-top-color: var(--message-coral);
        }

        .message-page .message-list table {
            min-width: 720px;
        }

        .message-page .message-list tbody tr {
            transition: background .18s ease;
        }

        .message-page .message-list tbody tr:hover {
            background: #f4fbfb;
        }

        .message-page .message-list tbody tr.unread-row {
            background: #fff9e8;
            font-weight: 600;
        }

        .message-page .message-list tbody tr.unread-row:hover {
            background: #fff3c9;
        }

        .message-page .status-pill {
            display: inline-block;
            border-radius: 999px;
            padding: .25rem .62rem;
            font-size: .76rem;
            font-weight: 800;
            white-space: nowrap;
        }

        .message-page .status-pill.unread {
            background: #ffedb0;
            color: #785b00;
        }

        .message-page .status-pill.read {
            background: #dff4ed;
            color: #17634d;
        }

        .message-page .status-pill.delivered {
            background: #e5eefb;
            color: #28558b;
        }

        .message-page .delete-message-form {
            margin: 0;
        }

        .message-page .delete-message-button {
            border: 1px solid #f0b8ad;
            border-radius: 7px;
            padding: .35rem .55rem;
            background: #fff5f2;
            color: #b53d2b;
            cursor: pointer;
            font: inherit;
            font-size: .82rem;
            font-weight: 700;
        }

        .message-page .delete-message-button:hover {
            background: #ffe4de;
        }

        .message-page .edit-message-button {
            border-color: #b8d5ef;
            background: #f1f7ff;
            color: #28558b;
        }

        .message-page .edit-message-button:hover {
            background: #deedff;
        }

        .message-page .message-actions {
            display: flex;
            align-items: center;
            gap: .45rem;
            flex-wrap: wrap;
        }

        .message-page .message-list a:not(.button) {
            color: var(--message-teal);
            font-weight: 700;
        }

        @media (max-width: 760px) {
            .message-page .message-list {
                overflow-x: auto;
            }

            .message-page .message-list table {
                min-width: 640px;
            }

            .message-page .recipient-line {
                align-items: flex-start;
                flex-direction: column;
            }

            .message-page .call-button {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>

<body class="message-page registrar-dashboard-page">
    <div class="layout">
        <?php require __DIR__ . '/../registrar/_sidebar.php'; ?>
        <main class="main-area">
            <?php if (($messaging['role'] ?? '') === 'registrar_officer'): ?>
                <?php
                $pageTitle = 'Messages' . ($unreadCount > 0 ? ' (' . $unreadCount . ')' : '');
                $pageEyebrow = 'Internal communication';
                $registrarHeaderIcon = 'fa-envelope-open-text';
                include __DIR__ . '/../registrar/includes/header.php';
                ?>
            <?php else: ?>
                <header class="topbar">
                    <div>
                        <span class="header-mark" aria-hidden="true"><i class="fa-solid fa-envelope-open-text"></i></span>
                        <div class="header-copy">
                            <p class="helper-text">Internal communication</p>
                            <h1 class="page-title">Messages<?php if ($unreadCount > 0): ?> <span
                                        class="badge"><?= $unreadCount ?></span><?php endif; ?></h1>
                            <p class="header-description">Stay connected with the academic placement team.</p>
                        </div>
                    </div>
                </header>
            <?php endif; ?>
            <?php if ($messageNotice !== ''): ?>
                <div class="card">
                    <p><?= messagingPageEscape($messageNotice) ?></p>
                </div><?php endif; ?>
            <section class="card message-compose" id="compose">
                <h2><?= $editingMessageId > 0 ? 'Edit Message' : 'Compose Message' ?></h2>
                <div class="recipient-line">
                    <p>To: <strong><?= messagingPageEscape($messaging['label']) ?></strong></p>
                    <?php if ($counterpartPhone !== ''): ?><a class="button call-button"
                            href="tel:<?= messagingPageEscape($counterpartPhone) ?>"
                            aria-label="Call <?= messagingPageEscape($messaging['label']) ?>"><i
                                class="fa-solid fa-phone"></i> Call
                            <?= messagingPageEscape($messaging['label']) ?></a><?php endif; ?>
                </div>
                <form method="post" class="message-form"><?php if ($editingMessageId > 0): ?><input type="hidden"
                            name="action" value="update"><input type="hidden" name="message_id"
                            value="<?= $editingMessageId ?>"><?php endif; ?><label for="subject">Subject<input id="subject"
                            name="subject" maxlength="200" required
                            value="<?= messagingPageEscape($composeSubject) ?>"></label><label
                        for="message">Message<textarea id="message" name="message" rows="5" maxlength="10000"
                            required><?= messagingPageEscape($composeMessage) ?></textarea></label><?= csrfField() ?><button
                        class="button primary" type="submit"><i
                            class="fa-solid <?= $editingMessageId > 0 ? 'fa-check' : 'fa-paper-plane' ?>"></i>
                        <?= $editingMessageId > 0 ? 'Save Changes' : 'Send Message' ?></button><?php if ($editingMessageId > 0): ?><a
                            class="button secondary" href="messages.php#compose">Cancel</a><?php endif; ?></form>
            </section>
            <?php if ($openedMessage): ?>
                <section class="card">
                    <h2><?= messagingPageEscape($openedMessage['subject']) ?></h2>
                    <p><strong>From:</strong>
                        <?= messagingPageEscape($openedMessage['sender_name']) ?><br><strong>Date:</strong>
                        <?= messagingPageEscape(date('F j, Y g:i A', strtotime((string) $openedMessage['created_at']))) ?>
                    </p>
                    <p><?= nl2br(messagingPageEscape($openedMessage['message'])) ?></p><?php if ($replyTo): ?><a
                            class="button secondary"
                            href="?open=<?= (int) $openedMessage['id'] ?>#compose">Reply</a><?php endif; ?>
                </section><?php endif; ?>
            <section class="card table-card message-list">
                <h2>Inbox <span class="badge"><?= $unreadCount ?></span></h2>
                <table>
                    <thead>
                        <tr>
                            <th>Sender</th>
                            <th>Subject</th>
                            <th>Preview</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Action</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody><?php foreach ($inbox as $item): ?>
                            <tr class="<?= (int) $item['is_read'] ? '' : 'unread-row' ?>">
                                <td><?= messagingPageEscape($item['sender_name']) ?></td>
                                <td><a
                                        href="?open=<?= (int) $item['id'] ?>"><?= messagingPageEscape($item['subject']) ?></a>
                                </td>
                                <td><?= messagingPreview((string) $item['message']) ?></td>
                                <td><?= messagingPageEscape(date('M j, Y g:i A', strtotime((string) $item['created_at']))) ?>
                                </td>
                                <td><span
                                        class="status-pill <?= (int) $item['is_read'] ? 'read' : 'unread' ?>"><?= (int) $item['is_read'] ? 'Read' : 'Unread' ?></span>
                                </td>
                                <td>
                                    <form method="post" class="delete-message-form"
                                        onsubmit="return confirm('Delete this message? This cannot be undone.');">
                                        <?= csrfField() ?><input type="hidden" name="action" value="delete"><input
                                            type="hidden" name="message_id" value="<?= (int) $item['id'] ?>"><button
                                            class="delete-message-button" type="submit"><i class="fa-solid fa-trash"
                                                aria-hidden="true"></i> Delete</button>
                                    </form>
                                </td>
                            </tr><?php endforeach; ?><?php if (!$inbox): ?>
                            <tr>
                                <td colspan="6">No messages in your inbox.</td>
                            </tr><?php endif; ?>
                    </tbody>
                </table>
            </section>
            <section class="card table-card message-list sent-list">
                <h2>Sent Messages</h2>
                <table>
                    <thead>
                        <tr>
                            <th>Recipient</th>
                            <th>Subject</th>
                            <th>Preview</th>
                            <th>Date</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody><?php foreach ($sent as $item): ?>
                            <tr>
                                <td><?= messagingPageEscape($item['receiver_name']) ?></td>
                                <td><a
                                        href="?open=<?= (int) $item['id'] ?>"><?= messagingPageEscape($item['subject']) ?></a>
                                </td>
                                <td><?= messagingPreview((string) $item['message']) ?></td>
                                <td><?= messagingPageEscape(date('M j, Y g:i A', strtotime((string) $item['created_at']))) ?>
                                </td>
                                <td><span
                                        class="status-pill <?= (int) $item['is_read'] ? 'read' : 'delivered' ?>"><?= (int) $item['is_read'] ? 'Read' : 'Delivered' ?></span>
                                </td>
                                <td>
                                    <div class="message-actions">
                                        <a class="delete-message-button edit-message-button"
                                            href="?edit=<?= (int) $item['id'] ?>#compose"><i class="fa-solid fa-pen"
                                                aria-hidden="true"></i> Edit</a>
                                        <form method="post" class="delete-message-form"
                                            onsubmit="return confirm('Delete this sent message? This cannot be undone.');">
                                            <?= csrfField() ?><input type="hidden" name="action" value="delete_sent"><input
                                                type="hidden" name="message_id" value="<?= (int) $item['id'] ?>"><button
                                                class="delete-message-button" type="submit"><i class="fa-solid fa-trash"
                                                    aria-hidden="true"></i> Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr><?php endforeach; ?><?php if (!$sent): ?>
                            <tr>
                                <td colspan="6">No sent messages.</td>
                            </tr><?php endif; ?>
                    </tbody>
                </table>
            </section>
        </main>
        <?php include __DIR__ . '/../registrar/includes/footer.php'; ?>
    </div>
</body>

</html>