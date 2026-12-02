<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');requireLogin();
if(!qrphTablesReady($conn)){http_response_code(404);exit;}
if($_SERVER['REQUEST_METHOD']==='GET'){
 $row=facultyQuery($conn,"SELECT mime,encode(image_bytes,'hex') image_hex FROM payment_qr_code WHERE id=1")[0]??null;
 if(!$row){http_response_code(404);exit;}
 $bytes=hex2bin($row['image_hex']);header('Content-Type: '.$row['mime']);header('Content-Length: '.strlen($bytes));
 if(isset($_GET['download'])){ $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$row['mime']];header('Content-Disposition: attachment; filename="salon-qr.'.$ext.'"');}
 echo $bytes;exit;
}
requireSuperAdmin();qrphRequirePost();
try{
 $file=$_FILES['qr_image']??null;
 if(!$file||$file['error']!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']))throw new DomainException('Choose a PNG, JPEG or WebP image up to 2 MB.');
 $bytes=file_get_contents($file['tmp_name'],false,null,0,2097153);$mime=qrphImageMime($bytes);
 $info=getimagesizefromstring($bytes);
 if(!$info||$info['mime']!==$mime||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>12000000)throw new DomainException('Use a valid QR image up to 4096 pixels per side.');
 if(!function_exists('imagecreatefromstring'))throw new DomainException('Image processing is unavailable. Contact the owner.');
 $im=@imagecreatefromstring($bytes);if(!$im)throw new DomainException('The image could not be decoded.');
 imagealphablending($im,false);imagesavealpha($im,true);ob_start();imagepng($im);$clean=ob_get_clean();imagedestroy($im);
 if(strlen($clean)>2097152)throw new DomainException('The processed QR is larger than 2 MB. Use a smaller image.');
 $hash=hash('sha256',$clean);$conn->begin_transaction();
 facultyQuery($conn,"INSERT INTO payment_qr_code(id,mime,image_bytes,sha256,updated_by) VALUES(1,'image/png',decode(?,'hex'),?,?) ON CONFLICT(id) DO UPDATE SET mime=EXCLUDED.mime,image_bytes=EXCLUDED.image_bytes,sha256=EXCLUDED.sha256,updated_by=EXCLUDED.updated_by,updated_at=now()",[bin2hex($clean),$hash,(int)$_SESSION['user_id']]);
 audit($conn,'qrph_image_uploaded','payment_qr_code',1,['sha256'=>$hash]);$conn->commit();redirectTo('qrph-settings.php?saved=1');
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'qrph-settings.php');}
