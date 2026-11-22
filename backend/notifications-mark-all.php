<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/csrf.php';
requireLogin();verifyCsrf();
$uid=(int)$_SESSION['user_id'];
$s=$conn->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0');$s->bind_param('i',$uid);$s->execute();
redirectTo('notifications.php');
