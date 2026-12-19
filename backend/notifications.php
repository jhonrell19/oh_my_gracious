<?php
declare(strict_types=1);
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csrf.php';
requireLogin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
$userId = (int)$_SESSION['user_id'];
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
try {
    if ($method === 'POST') {
        verifyCsrf();
        $id = (int)($_POST['notification_id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');
            $stmt->bind_param('ii', $id, $userId);
        } elseif (($_POST['mark_all'] ?? '') === '1') {
            $stmt = $conn->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0');
            $stmt->bind_param('i', $userId);
        } else {
            jsonResponse('error', 'Invalid notification action.', [], 400);
        }
        $stmt->execute();
        jsonResponse('success', 'Notification updated.');
    }
    if ($method !== 'GET') {
        header('Allow: GET, POST');
        jsonResponse('error', 'Method not allowed.', [], 405);
    }
    // One query: latest 10 plus the unread total (window count over the user's unread rows).
    $stmt = $conn->prepare('SELECT n.id,n.title,n.message,n.link,n.is_read,n.created_at,(SELECT COUNT(*) FROM notifications u WHERE u.user_id=? AND u.is_read=0) AS unread_total FROM notifications n WHERE n.user_id=? ORDER BY n.created_at DESC,n.id DESC LIMIT 10');
    $stmt->bind_param('ii', $userId, $userId);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if ($items) { $unread = (int)$items[0]['unread_total']; foreach ($items as &$it) unset($it['unread_total']); unset($it); }
    else { $unread = 0; }
    jsonResponse('success', 'OK', [
        'unread' => $unread,
        'notifications' => $items,
        'csrf_token' => csrfToken()
    ]);
} catch (Throwable $e) {
    error_log('Notifications API: ' . $e->getMessage());
    jsonResponse('error', 'Notifications are temporarily unavailable.', [], 500);
}