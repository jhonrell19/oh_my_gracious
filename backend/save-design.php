<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/csrf.php';

require_once __DIR__.'/faculty.php';
requireCustomer();
verifyCsrf();

const FINISHES = ['natural', 'glossy', 'matte', 'chrome', 'pearl', 'cateye', 'glitter', 'holo'];
const ARTS = ['solid', 'french', 'ombre', 'design'];
const PATTERNS = ['rose-gold-flake','pearl-nude','twilight-ombre','pressed-floral','seafoam-wave','marble-ripple','gilded-wing','silver-french','amber-blossom','flora-gem','gold-marble'];
const LENGTHS = ['short','medium','long'];
const SHAPES   = ['natural', 'oval', 'almond', 'round', 'square', 'coffin', 'stiletto'];
const MAX_DESIGNS_PER_USER = 200;

function cleanHex($v, ?string $fallback = null): ?string
{
    return (is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v)) ? strtolower($v) : $fallback;
}

/** Keeps only known keys with valid values. */
function cleanStyle($s): array
{
    $o = [];
    if (!is_array($s)) return $o;
    if (($c = cleanHex($s['color'] ?? null)) !== null)  $o['color']  = $c;
    if (($c = cleanHex($s['color2'] ?? null)) !== null) $o['color2'] = $c;
    if (isset($s['finish']) && in_array($s['finish'], FINISHES, true)) $o['finish'] = $s['finish'];
    if (isset($s['art'])    && in_array($s['art'], ARTS, true))        $o['art']    = $s['art'];
    if (isset($s['pattern']) && in_array($s['pattern'], PATTERNS, true)) $o['pattern'] = $s['pattern'];
    if (($o['art'] ?? '') === 'design' && !isset($o['pattern'])) $o['art'] = 'solid';
    return $o;
}

function clampNum($v, float $min, float $max, float $default): float
{
    return is_numeric($v) ? max($min, min($max, (float)$v)) : $default;
}

$userId  = (int)$_SESSION['user_id'];
$name    = trim((string)($_POST['design_name'] ?? 'Saved AR Design'));
$color   = trim((string)($_POST['nail_color'] ?? '#ff4f9a'));
$shape   = trim((string)($_POST['nail_shape'] ?? 'almond'));
$finish  = trim((string)($_POST['nail_finish'] ?? 'glossy'));
$size    = (float)($_POST['nail_size'] ?? 1);
$vertical = (int)($_POST['vertical_offset'] ?? 0);
$depth    = (int)($_POST['depth_value'] ?? 0);
$preview  = (string)($_POST['preview_image'] ?? '');
$jsonRaw  = (string)($_POST['design_json'] ?? '');

if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)
    || !in_array($shape, SHAPES, true)
    || !in_array($finish, FINISHES, true)) {
    jsonResponse('error', 'Invalid design settings.', [], 422);
}
if ($name === '' || mb_strlen($name) > 120 || strlen($preview) > 7 * 1024 * 1024 || !is_finite($size)
    || $size < 0.5 || $size > 2.0 || $vertical < -100 || $vertical > 100 || strlen($jsonRaw) > 8192) {
    jsonResponse('error', 'Design is too large or invalid.', [], 422);
}

/* ---- full design (v2): rebuild a canonical copy instead of trusting the client ---- */
$designJson = null;
if ($jsonRaw !== '') {
    $d = json_decode($jsonRaw, true);
    if (!is_array($d) || (int)($d['v'] ?? 0) !== 2) {
        jsonResponse('error', 'Invalid design data.', [], 422);
    }
    $base = cleanStyle($d['base'] ?? []) + ['color' => $color, 'finish' => $finish, 'art' => 'solid', 'color2' => '#ffffff'];
    $overrides = [];
    for ($i = 0; $i < 5; $i++) {
        $o = isset($d['overrides'][$i]) ? cleanStyle($d['overrides'][$i]) : [];
        $overrides[] = $o ?: null;
    }
    $ai = is_array($d['ai'] ?? null) ? $d['ai'] : [];
    $canonical = [
        'v'         => 2,
        'length'    => in_array($d['length'] ?? '', LENGTHS, true) ? $d['length'] : 'medium',
        'base'      => $base,
        'opacity'   => round(clampNum($d['opacity'] ?? 0.92, 0.35, 1.0, 0.92), 2),
        'overrides' => $overrides,
        'ai'        => [
            'confidence' => round(clampNum($ai['confidence'] ?? 0.2, 0.1, 0.6, 0.2), 2),
            'threshold'  => round(clampNum($ai['threshold'] ?? 0.42, 0.28, 0.7, 0.42), 2),
            'boost'      => (int)clampNum($ai['boost'] ?? 1, 0, 4, 1),
            'soft'       => round(clampNum($ai['soft'] ?? 1.2, 0, 3, 1.2), 1),
        ],
    ];
    $designJson = json_encode($canonical, JSON_UNESCAPED_SLASHES);
    // keep the legacy columns consistent with the full design
    $color  = $base['color'];
    $finish = $base['finish'];
}

/* ---- preview image: validate, re-encode (strips any hidden payload), store under a random name ---- */
$previewPath = null;
if ($preview !== '') {
    $prefix = 'data:image/png;base64,';
    $raw = str_starts_with($preview, $prefix) ? base64_decode(substr($preview, strlen($prefix)), true) : false;
    $info = ($raw !== false && $raw !== '') ? @getimagesizefromstring($raw) : false;
    if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 4096 || $info[1] > 4096 || strlen($raw) > 5 * 1024 * 1024) {
        jsonResponse('error', 'Use a valid PNG preview up to 4096 by 4096 pixels.', [], 422);
    }
    if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
        $img = @imagecreatefromstring($raw);
        if ($img !== false) {
            ob_start();
            imagepng($img, null, 6);
            $clean = ob_get_clean();
            imagedestroy($img);
            if (is_string($clean) && $clean !== '') $raw = $clean;
        }
    }
}

// A missing migration must fail before any preview file is created.
$filePath=null;
try {
    $stmt=$conn->prepare('INSERT INTO saved_designs(user_id,design_name,nail_color,nail_shape,nail_finish,nail_size,vertical_offset,depth_value,preview_path,design_json) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $conn->begin_transaction();
    $lock=$conn->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $lock->bind_param('i',$userId);$lock->execute();$lock->get_result()->fetch_row();
    $cnt=$conn->prepare('SELECT COUNT(*) FROM saved_designs WHERE user_id=?');
    $cnt->bind_param('i',$userId);$cnt->execute();
    if((int)$cnt->get_result()->fetch_row()[0]>=MAX_DESIGNS_PER_USER){
        $conn->rollback();jsonResponse('error','Delete an old design before saving another.',[],422);
    }
    if($preview!==''&&!facultyReady($conn)){
        $dir=dirname(__DIR__).'/uploads/designs';
        if(!is_dir($dir) || !is_file($dir.'/.htaccess'))throw new RuntimeException('Protected preview directory missing');
        $file='design_'.$userId.'_'.bin2hex(random_bytes(12)).'.png';
        $filePath=$dir.'/'.$file;
        if(file_put_contents($filePath,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('Preview write failed');
        $previewPath='uploads/designs/'.$file;
    }
    $stmt->bind_param('issssdiiss',$userId,$name,$color,$shape,$finish,$size,$vertical,$depth,$previewPath,$designJson);
    $stmt->execute();$id=(int)$conn->insert_id;
    if($preview!==''&&facultyReady($conn)){$encoded=base64_encode($raw);$path='database-preview';$save=$conn->prepare('UPDATE saved_designs SET preview_base64=?,preview_path=? WHERE id=?');$save->bind_param('ssi',$encoded,$path,$id);$save->execute();}
    audit($conn,'design_saved','saved_design',$id);$conn->commit();
} catch(Throwable $e){
    try{$conn->rollback();}catch(Throwable $ignored){}
    if($filePath!==null && is_file($filePath))unlink($filePath);
    error_log('AR design save failed: '.$e->getMessage());
    jsonResponse('error','Your design was not saved. Please try again or contact the salon.',[],500);
}
jsonResponse('success','Design saved to your account.',['design_id'=>$id]);
