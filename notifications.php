<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';
requireLogin();
$uid=(int)$_SESSION['user_id'];
$s=$conn->prepare('SELECT id,title,message,link,is_read,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC,id DESC');
$s->bind_param('i',$uid);$s->execute();$rows=$s->get_result();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Notifications | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body>
<header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt=""><span class="salon-brand-title">Oh My Gracious</span></div><nav><a href="<?=h(roleRedirect((string)$_SESSION['role']))?>">Dashboard</a><a class="active" href="notifications.php">Notifications</a><?php include __DIR__ . '/includes/notification-bell.php'; ?><a href="logout.php" class="logout-btn">Logout</a></nav></header>
<main class="page-wrap"><div class="page-heading"><div><p class="eyebrow">ACCOUNT UPDATES</p><h1>Notification History</h1><p>Booking and account updates for your account.</p></div><form method="post" action="backend/notifications-mark-all.php"><?=csrfInput()?><button class="btn secondary">Mark all as read</button></form></div>
<div class="panel notification-history"><?php if(!$rows->num_rows):?><p class="notification-empty">You have no notifications yet.</p><?php endif;?><?php while($n=$rows->fetch_assoc()):?><article class="notification-item <?=((int)$n['is_read']===0?'unread':'')?>"><strong><?=h($n['title'])?></strong><p><?=h($n['message'])?></p><small><?=h(date('M j, Y g:i A',strtotime($n['created_at'])))?></small><?php if($n['link']!==''):?> <a href="<?=h($n['link'])?>">Open</a><?php endif;?></article><?php endwhile;?></div></main><script src="js/site-ui.js?v=2" defer></script></body></html>