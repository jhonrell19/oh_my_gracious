<?php
declare(strict_types=1);
function qrphReference(string $value,int $min=6,int $max=40): string {
    $value=strtoupper(preg_replace('/[\s-]+/u','',trim($value))??'');
    if(!preg_match('/^[A-Z0-9]{'.$min.','.$max.'}$/D',$value))throw new DomainException('Enter a valid reference: '.$min.'–'.$max.' letters or digits.');
    return $value;
}
function qrphImageMime(string $bytes): string {
    if(strlen($bytes)<12||strlen($bytes)>2097152)throw new DomainException('Upload an image no larger than 2 MB.');
    if(str_starts_with($bytes,"\x89PNG\r\n\x1a\n"))return 'image/png';
    if(str_starts_with($bytes,"\xff\xd8\xff"))return 'image/jpeg';
    if(substr($bytes,0,4)==='RIFF'&&substr($bytes,8,4)==='WEBP')return 'image/webp';
    throw new DomainException('Only PNG, JPEG and WebP images are accepted.');
}
function qrphMayReview(string $role,string $status,string $action): bool {
    return in_array($role,['admin','super_admin'],true)&&(($status==='submitted'&&in_array($action,['confirm','reject'],true))||($status==='confirmed'&&$action==='reverse'));
}
function qrphPaymentStatus(string $action): string {
    return match($action){'confirm'=>'Paid','reverse'=>'To Pay',default=>'To Pay'};
}
function qrphNote(string $note): string {
    $note=trim($note);if(mb_strlen($note)<5||mb_strlen($note)>500)throw new DomainException('Write a review note of 5–500 characters.');return $note;
}

function qrphProviderReference(string $value): string {return qrphReference(str_replace('_','',$value),5,100);}
