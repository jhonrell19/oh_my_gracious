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
    $stmt = $conn->prepare('SELECT id,title,message,link,is_read,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 10');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $count = $conn->prepare('SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0');
    $count->bind_param('i', $userId);
    $count->execute();
    $unread = (int)$count->get_result()->fetch_assoc()['total'];
    jsonResponse('success', 'OK', [
        'unread' => $unread,
        'notifications' => $items,
        'csrf_token' => csrfToken()
    ]);
} catch (Throwable $e) {
    error_log('Notifications API: ' . $e->getMessage());
    jsonResponse('error', 'Notifications are temporarily unavailable.', [], 500);
}