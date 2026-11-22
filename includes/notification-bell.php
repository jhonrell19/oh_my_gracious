<?php
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/csrf.php';
if (isset($_SESSION['user_id'])):
?>
<div class="notification-wrap" data-notification-wrap>
  <button class="notification-trigger" type="button" aria-label="Notifications" aria-expanded="false" data-notification-toggle>
    <span aria-hidden="true">🔔</span><span class="notification-label">Notifications</span>
    <span class="notification-count" data-notification-count hidden>0</span>
  </button>
  <section class="notification-panel" data-notification-panel hidden aria-label="Recent notifications">
    <div class="notification-panel-head"><strong>Notifications</strong><button type="button" class="notification-mark-all" data-notification-mark-all>Mark all read</button></div>
    <div class="notification-items" data-notification-items><p class="notification-empty">Loading notifications…</p></div>
    <a class="notification-history-link" href="notifications.php">View notification history</a>
  </section>
  <input type="hidden" data-notification-csrf value="<?=h(csrfToken())?>">
</div>
<script src="js/notifications.js?v=1" defer></script>
<?php endif; ?>
