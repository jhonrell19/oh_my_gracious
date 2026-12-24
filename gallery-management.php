<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/gallery-helper.php';requireSuperAdmin();
$error='';$ready=galleryReady($conn);if($ready)galleryImportSeeds($conn);
if($_SERVER['REQUEST_METHOD']==='POST'&&$ready){
    verifyCsrf();$action=(string)($_POST['action']??'');$id=(int)($_POST['photo_id']??0);
    try{
        if($action==='upload'){
            $title=galleryCleanText((string)($_POST['title']??''),80);$caption=galleryCleanText((string)($_POST['caption']??''),240);
            $category=in_array($_POST['category']??'',GALLERY_CATEGORIES,true)?(string)$_POST['category']:'Nails';
            if($title==='')throw new DomainException('Give the photo a short title, such as "Chrome French tips".');
            [$full,$thumb,$w,$h]=galleryProcessUpload($_FILES['photo']??[]);$hash=hash('sha256',$full);
            $dup=$conn->prepare('SELECT id FROM gallery_photos WHERE sha256=?');$dup->bind_param('s',$hash);$dup->execute();
            if($dup->get_result()->fetch_assoc())throw new DomainException('That photo is already in the gallery.');
            $uid=(int)$_SESSION['user_id'];$cap=$caption!==''?$caption:null;$fh=bin2hex($full);$th=bin2hex($thumb);
            $s=$conn->prepare("INSERT INTO gallery_photos(title,caption,category,image_bytes,thumb_bytes,width,height,sha256,uploaded_by) VALUES(?,?,?,decode(?,'hex'),decode(?,'hex'),?,?,?,?) RETURNING id");
            $s->bind_param('sssssiisi',$title,$cap,$category,$fh,$th,$w,$h,$hash,$uid);$s->execute();
            audit($conn,'gallery_photo_added','gallery_photo',(int)$conn->insert_id);redirectTo('gallery-management.php?added=1');
        }elseif($action==='update'&&$id>0){
            $title=galleryCleanText((string)($_POST['title']??''),80);$caption=galleryCleanText((string)($_POST['caption']??''),240);
            $category=in_array($_POST['category']??'',GALLERY_CATEGORIES,true)?(string)$_POST['category']:'Nails';
            $published=!empty($_POST['is_published'])?'true':'false';$order=max(0,min(9999,(int)($_POST['display_order']??0)));
            if($title==='')throw new DomainException('A title is required.');
            $cap=$caption!==''?$caption:null;
            $s=$conn->prepare("UPDATE gallery_photos SET title=?,caption=?,category=?,is_published=$published,display_order=?,updated_at=now() WHERE id=?");
            $s->bind_param('sssii',$title,$cap,$category,$order,$id);$s->execute();
            audit($conn,'gallery_photo_updated','gallery_photo',$id);redirectTo('gallery-management.php?saved=1');
        }elseif($action==='delete'&&$id>0){
            $s=$conn->prepare('DELETE FROM gallery_photos WHERE id=?');$s->bind_param('i',$id);$s->execute();
            audit($conn,'gallery_photo_deleted','gallery_photo',$id);redirectTo('gallery-management.php?deleted=1');
        }else throw new DomainException('That action is not available.');
    }catch(DomainException $e){$error=$e->getMessage();}
    catch(Throwable $e){error_log('Gallery: '.$e->getMessage());$error='The photo could not be saved. Try again.';}
}
$photos=$ready?$conn->query('SELECT id,title,caption,category,is_published,display_order,width,height,created_at FROM gallery_photos ORDER BY display_order,created_at DESC,id DESC')->fetch_all(MYSQLI_ASSOC):[];
$isPub=fn($v)=>in_array($v,[true,1,'1','t','true'],true);
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Gallery | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body<?=$error!==''&&($_POST['action']??'')==='update'?' data-reopen="photo-'.(int)($_POST['photo_id']??0).'"':''?>>
<?php require __DIR__.'/includes/owner-nav.php';?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Gallery</h1><p>Photos of finished work. Customers browse them for ideas and can pick one when they book.</p></div></div>
<?php if(!$ready):?><div class="alert warning">The gallery needs a database update before photos can be added. Apply migration 20261208130000_nail_gallery.sql.</div><?php endif;?>
<?php foreach(['added'=>'Photo added to the gallery.','saved'=>'Photo details saved.','deleted'=>'Photo removed.'] as $k=>$msg):if(isset($_GET[$k])):?><div class="alert success" role="status"><?=$msg?></div><?php endif;endforeach;?>
<?php if($error!==''):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<?php if($ready):?>
<form method="post" enctype="multipart/form-data" class="panel gallery-upload" id="galleryUpload"><?=csrfInput()?><input type="hidden" name="action" value="upload">
<fieldset class="form-section"><legend>Add a photo</legend>
<div class="gallery-upload-grid">
<label class="photo-drop" for="photoFile"><input id="photoFile" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required><img id="photoPreview" alt="" hidden><span id="photoDropText">Choose a photo<br><small>JPEG, PNG or WebP, up to 10 MB. Location data is removed.</small></span></label>
<div>
<div class="field"><label for="photoTitle">Title</label><input id="photoTitle" name="title" maxlength="80" required placeholder="Chrome French tips"></div>
<div class="field"><label for="photoCategory">Category</label><select id="photoCategory" name="category"><?php foreach(GALLERY_CATEGORIES as $c):?><option><?=h($c)?></option><?php endforeach;?></select></div>
<div class="field"><label for="photoCaption">Caption <span class="optional">optional</span></label><textarea id="photoCaption" name="caption" rows="2" maxlength="240" placeholder="Soft gel, almond shape, two accent nails"></textarea></div>
</div></div></fieldset>
<div class="form-actions"><button class="btn primary">Add to gallery</button></div>
</form>
<h2 class="gallery-count"><?=count($photos)?> <?=count($photos)===1?'photo':'photos'?></h2>
<?php if(!$photos):?><p class="muted">No photos yet. Add your first finished set above.</p><?php else:?>
<ul class="gallery-grid owner"><?php foreach($photos as $p):$pid=(int)$p['id'];?>
<li><button type="button" class="gallery-tile" data-open-dialog="photo-<?=$pid?>"><img src="backend/gallery-image.php?id=<?=$pid?>&amp;thumb=1" alt="<?=h($p['title'])?>" loading="lazy" width="320" height="<?=(int)round(320*$p['height']/max(1,$p['width']))?>"><span class="gallery-tile-text"><strong><?=h($p['title'])?></strong><span><?=h($p['category'])?><?=$isPub($p['is_published'])?'':' '.statusPill('Hidden')?></span></span></button></li>
<?php endforeach;?></ul>
<?php foreach($photos as $p):$pid=(int)$p['id'];?>
<dialog class="record-dialog" id="photo-<?=$pid?>" aria-labelledby="photo-<?=$pid?>-t"><div class="record-head"><div><h2 id="photo-<?=$pid?>-t"><?=h($p['title'])?></h2><p class="muted">Added <?=h(date('M j, Y',strtotime((string)$p['created_at'])))?></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" class="record-form"><?=csrfInput()?><input type="hidden" name="action" value="update"><input type="hidden" name="photo_id" value="<?=$pid?>">
<img class="dialog-photo" src="backend/gallery-image.php?id=<?=$pid?>&amp;thumb=1" alt="" loading="lazy">
<div class="form-section"><div class="field"><label for="t<?=$pid?>">Title</label><input id="t<?=$pid?>" name="title" maxlength="80" required value="<?=h($p['title'])?>"></div>
<div class="form-grid two"><div class="field"><label for="c<?=$pid?>">Category</label><select id="c<?=$pid?>" name="category"><?php foreach(GALLERY_CATEGORIES as $c):?><option <?=$c===$p['category']?'selected':''?>><?=h($c)?></option><?php endforeach;?></select></div>
<div class="field"><label for="o<?=$pid?>">Order <span class="optional">lower shows first</span></label><input id="o<?=$pid?>" name="display_order" type="number" min="0" max="9999" value="<?=(int)$p['display_order']?>"></div></div>
<div class="field"><label for="cap<?=$pid?>">Caption <span class="optional">optional</span></label><textarea id="cap<?=$pid?>" name="caption" rows="2" maxlength="240"><?=h($p['caption'])?></textarea></div>
<label class="check-row"><input type="checkbox" name="is_published" value="1" <?=$isPub($p['is_published'])?'checked':''?>> Show to customers</label></div>
<div class="record-actions"><button class="btn danger" name="action" value="delete" formnovalidate data-confirm="Remove this photo from the gallery?" data-confirm-detail="Customers will no longer see it. Bookings that used it as inspiration keep their notes." data-confirm-yes="Yes, remove">Remove photo</button><span class="spacer"></span><button type="button" class="btn ghost" data-close-dialog>Cancel</button><button class="btn primary">Save</button></div>
</form></dialog>
<?php endforeach;?>
<?php endif;?>
<?php endif;?>
</main>
<script src="js/gallery-upload.js?v=1" defer></script><script src="js/record-dialogs.js?v=2" defer></script><script src="js/site-ui.js?v=7" defer></script></body></html>
