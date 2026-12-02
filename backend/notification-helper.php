<?php
declare(strict_types=1);

function createNotification(
    mysqli|PgMysqliConnection $conn,
    int $userId,
    string $title,
    string $message,
    string $link = ''
): void {
    if ($userId <= 0) return;

    $stmt = $conn->prepare(
        'INSERT INTO notifications
         (user_id, title, message, link)
         VALUES (?, ?, ?, ?)'
    );

    $stmt->bind_param(
        'isss',
        $userId,
        $title,
        $message,
        $link
    );

    $stmt->execute();
}

function notifyActiveStaff(
    mysqli|PgMysqliConnection $conn,
    string $title,
    string $message,
    string $link = ''
): void {
    $users = $conn->query(
        "SELECT id FROM users
         WHERE role IN ('admin', 'super_admin')
         AND account_status = 'active'"
    );

    while ($user = $users->fetch_assoc()) {
        createNotification(
            $conn,
            (int)$user['id'],
            $title,
            $message,
            $link
        );
    }
}
