<?php
declare(strict_types=1);
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csrf.php';
requireLogin();

$userId = (int)$_SESSION['user_id'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verifyCsrf();
    $id = (int)($_POST['notification_id'] ?? 0);
    if ($id > 0) {
        $stmt = $conn->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
    } elseif (($_POST['mark_all'] ?? '') === '1') {
        $stmt = $conn->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
    }
    jsonResponse('success', 'Notification status updated.');
}

header('Content-Type: application/json; charset=utf-8');
$stmt = $conn->prepare('SELECT id,title,message,link,is_read,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 10');
$stmt->bind_param('i', $userId);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0');
$countStmt->bind_param('i', $userId);
$countStmt->execute();
$unread = (int)$countStmt->get_result()->fetch_assoc()['total'];
echo json_encode(['status'=>'success','unread'=>$unread,'notifications'=>$items], JSON_UNESCAPED_SLASHES);
