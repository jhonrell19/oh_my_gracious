<?php
// Public gallery of finished salon work. Anyone can browse; booking needs an account.
require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/helpers.php';require_once __DIR__.'/backend/gallery-helper.php';
$isCustomer=($_SESSION['role']??'')==='user'&&!empty($_SESSION['user_id']);
$photos=galleryPublished($conn);
$cats=array_values(array_unique(array_map(fn($p)=>(string)$p['category'],$photos)));
$cat=(string)($_GET['category']??'');if(!in_array($cat,$cats,true))$cat='';
$shown=$cat===''?$photos:array_values(array_filter($photos,fn($p)=>$p['category']===$cat));
$bookUrl=fn(int $id)=>$isCustomer?'booking.php?inspiration='.$id:'login.html#register';
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Our work | Oh My Gracious</title><meta name="description" content="Nail designs finished at Oh My Gracious, Tanza. Browse for ideas and book the look."><link rel="stylesheet" href="css/style.css?v=panel1"><?php if(!$isCustomer):?><link rel="stylesheet" href="css/landing.css?v=menu2"><?php endif;?><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body class="<?=$isCustomer?'':'home'?>">
<?php if($isCustomer):require __DIR__.'/includes/customer-nav.php';else:?>
<header class="home-nav"><a class="home-brand" href="index.html"><img src="assets/oh-my-gracious-logo.png" alt="" width="64" height="48"><span>Oh My Gracious</span></a><nav aria-label="Main navigation"><a href="index.html#menu">Menu</a><a href="gallery.php" aria-current="page">Our work</a><a href="index.html#visit">Visit us</a><a href="/login.html">Sign in</a></nav><a class="btn primary home-book" href="/login.html#register">Book a visit</a></header>
<?php endif;?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Our work</h1><p>Sets finished at the salon. Tap a photo to see it larger, then book the look.</p></div></div>
<?php if($cats && count($cats)>1):?><nav class="chip-filter" aria-label="Filter by category"><a href="gallery.php"<?=$cat===''?' aria-current="page"':''?>>All</a><?php foreach($cats as $c):?><a href="?category=<?=h(rawurlencode($c))?>"<?=$cat===$c?' aria-current="page"':''?>><?=h($c)?></a><?php endforeach;?></nav><?php endif;?>
<?php if(!$shown):?><p class="empty-state">New photos are on the way. Meanwhile, <a href="<?=$isCustomer?'ar-3d-nails.php':'index.html#try-on'?>">try shades on your own hand</a>.</p><?php else:?>
<ul class="gallery-grid"><?php foreach($shown as $p):$pid=(int)$p['id'];?>
<li><button type="button" class="gallery-tile" data-open-dialog="photo-<?=$pid?>"><img src="backend/gallery-image.php?id=<?=$pid?>&amp;thumb=1" alt="<?=h($p['title'])?>" loading="lazy" width="320" height="<?=(int)round(320*$p['height']/max(1,$p['width']))?>"><span class="gallery-tile-text"><strong><?=h($p['title'])?></strong><span><?=h($p['category'])?></span></span></button></li>
<?php endforeach;?></ul>
<?php foreach($shown as $p):$pid=(int)$p['id'];?>
<dialog class="record-dialog photo-dialog" id="photo-<?=$pid?>" aria-labelledby="photo-<?=$pid?>-t"><div class="record-head"><div><h2 id="photo-<?=$pid?>-t"><?=h($p['title'])?></h2><p class="muted"><?=h($p['category'])?></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<div class="record-form"><img class="dialog-photo" src="backend/gallery-image.php?id=<?=$pid?>" alt="<?=h($p['title'])?>" loading="lazy" width="<?=(int)$p['width']?>" height="<?=(int)$p['height']?>"><?php if(!empty($p['caption'])):?><p><?=h($p['caption'])?></p><?php endif;?>
<div class="record-actions"><button type="button" class="btn ghost" data-close-dialog>Back to gallery</button><a class="btn primary" href="<?=h($bookUrl($pid))?>"><?=$isCustomer?'Book with this look':'Create an account to book'?></a></div></div></dialog>
<?php endforeach;?>
<?php endif;?>
</main>
<script src="js/record-dialogs.js?v=2" defer></script><script src="js/site-ui.js?v=7" defer></script></body></html>
