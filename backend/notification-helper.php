<?php
declare(strict_types=1);

function createNotification(mysqli $conn, int $userId, string $title, string $message, string $link = ''): void
{
    if ($userId <= 0) return;
    $title = (function_exists('mb_substr') ? mb_substr(trim($title), 0, 160) : substr(trim($title), 0, 160));
    $message = (function_exists('mb_substr') ? mb_substr(trim($message), 0, 500) : substr(trim($message), 0, 500));
    $link = (function_exists('mb_substr') ? mb_substr(trim($link), 0, 255) : substr(trim($link), 0, 255));
    if ($title === '' || $message === '') return;
    $stmt = $conn->prepare('INSERT INTO notifications (user_id,title,message,link) VALUES (?,?,?,?)');
    $stmt->bind_param('isss', $userId, $title, $message, $link);
    $stmt->execute();
}

function notifyActiveStaff(mysqli $conn, string $title, string $message, string $link = ''): void
{
    $result = $conn->query("SELECT id FROM users WHERE role IN ('admin','super_admin') AND account_status='active'");
    while ($row = $result->fetch_assoc()) {
        createNotification($conn, (int)$row['id'], $title, $message, $link);
    }
}
