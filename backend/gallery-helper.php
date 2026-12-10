<?php

declare(strict_types=1);

// Nail design gallery: photos of finished salon work.
// Uploads are re-encoded as JPEG (which strips phone metadata such as GPS location)
// and stored in the database, because Render's disk is wiped on every deploy.

const GALLERY_MAX_UPLOAD = 10485760;   // 10 MB from the phone
const GALLERY_MAX_SIDE = 1600;         // full view
const GALLERY_THUMB_SIDE = 640;        // grid
const GALLERY_CATEGORIES = ['Nails', 'Nail art', 'Extensions', 'Pedicure', 'Lashes', 'Brows', 'Hair'];

function galleryReady(mysqli|PgMysqliConnection $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $conn->query('SELECT 1 FROM gallery_photos LIMIT 1'); $ready = true; }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

/** Resize to fit $side (never upscale) and return JPEG bytes plus the new size. */
function galleryJpeg(GdImage $src, int $side, int $quality): array
{
    $w = imagesx($src); $h = imagesy($src);
    $scale = min(1, $side / max($w, $h));
    $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten transparency onto white
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imageinterlace($dst, true);
    ob_start(); imagejpeg($dst, null, $quality); $bytes = (string)ob_get_clean();
    imagedestroy($dst);
    return [$bytes, $nw, $nh];
}

/** Turn an uploaded file into [full jpeg, thumb jpeg, width, height]. Throws DomainException with a user-facing message. */
function galleryProcessUpload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE) {
        throw new DomainException('That photo is too large. Use one under 10 MB.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        throw new DomainException('Choose a JPEG, PNG or WebP photo to upload.');
    }
    if ((int)$file['size'] > GALLERY_MAX_UPLOAD) throw new DomainException('That photo is too large. Use one under 10 MB.');
    $bytes = (string)file_get_contents((string)$file['tmp_name']);
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new DomainException('Use a JPEG, PNG or WebP photo.');
    }
    if ($info[0] < 200 || $info[1] < 200) throw new DomainException('That photo is too small. Use one at least 200 pixels wide.');
    if ($info[0] * $info[1] > 40000000) throw new DomainException('That photo has too many pixels. Use one under 40 megapixels.');
    $src = @imagecreatefromstring($bytes);
    if (!$src) throw new DomainException('The photo could not be read. Try exporting it again as JPEG.');
    // Phones store rotation in EXIF; apply it before the metadata is dropped.
    if ($info['mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
        $turn = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($turn !== 0) { $rotated = imagerotate($src, $turn, 0); if ($rotated) { imagedestroy($src); $src = $rotated; } }
    }
    [$full, $w, $h] = galleryJpeg($src, GALLERY_MAX_SIDE, 84);
    [$thumb] = galleryJpeg($src, GALLERY_THUMB_SIDE, 78);
    imagedestroy($src);
    if (strlen($full) > 3145728) throw new DomainException('The processed photo is still too large. Try a smaller photo.');
    return [$full, $thumb, $w, $h];
}

function galleryCleanText(string $value, int $max): string
{
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return mb_substr($value, 0, $max);
}

/** Published photos, newest first within the owner's order. Never includes image bytes. */
function galleryPublished(mysqli|PgMysqliConnection $conn, ?int $limit = null): array
{
    if (!galleryReady($conn)) return [];
    galleryImportSeeds($conn);
    $sql = 'SELECT id,title,caption,category,width,height FROM gallery_photos WHERE is_published=true ORDER BY display_order,created_at DESC,id DESC';
    if ($limit !== null) $sql .= ' LIMIT ' . max(1, $limit);
    return $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
}

/**
 * One-time import of salon photos shipped in assets/gallery-seed/ (listed in manifest.json).
 * Each file is imported once, ever: the import is recorded in audit_logs, so a photo the owner
 * later deletes is not brought back. Uses the same processing as a staff upload.
 */
function galleryImportSeeds(mysqli|PgMysqliConnection $conn): void
{
    $dir = __DIR__ . '/../assets/gallery-seed';
    $manifest = is_file($dir . '/manifest.json') ? json_decode((string)file_get_contents($dir . '/manifest.json'), true) : null;
    if (!is_array($manifest) || !$manifest) return;
    try {
        $done = [];
        $r = $conn->query("SELECT details FROM audit_logs WHERE action='gallery_seed_imported'");
        while ($row = $r->fetch_assoc()) { $d = json_decode((string)$row['details'], true); if (!empty($d['file'])) $done[$d['file']] = true; }
        $todo = array_values(array_filter($manifest, fn($m) => empty($done[$m['file'] ?? ''])));
        if (!$todo) return;
        $conn->begin_transaction();
        $conn->query('SELECT pg_advisory_xact_lock(84112)'); // one importer at a time
        $r = $conn->query("SELECT details FROM audit_logs WHERE action='gallery_seed_imported'");
        $done = []; while ($row = $r->fetch_assoc()) { $d = json_decode((string)$row['details'], true); if (!empty($d['file'])) $done[$d['file']] = true; }
        $owner = $conn->query("SELECT id FROM users WHERE role='super_admin' ORDER BY id LIMIT 1")->fetch_assoc();
        $uid = $owner ? (int)$owner['id'] : null;
        foreach ($todo as $m) {
            $file = basename((string)($m['file'] ?? ''));
            if ($file === '' || !empty($done[$file]) || !is_file("$dir/$file")) continue;
            $src = @imagecreatefromstring((string)file_get_contents("$dir/$file"));
            if (!$src) continue;
            [$full, $w, $h] = galleryJpeg($src, GALLERY_MAX_SIDE, 84);
            [$thumb] = galleryJpeg($src, GALLERY_THUMB_SIDE, 78);
            imagedestroy($src);
            $hash = hash('sha256', $full);
            $title = galleryCleanText((string)($m['title'] ?? ''), 80);
            $caption = galleryCleanText((string)($m['caption'] ?? ''), 240) ?: null;
            $category = in_array($m['category'] ?? '', GALLERY_CATEGORIES, true) ? (string)$m['category'] : 'Nails';
            $fh = bin2hex($full); $th = bin2hex($thumb);
            $s = $conn->prepare("INSERT INTO gallery_photos(title,caption,category,image_bytes,thumb_bytes,width,height,sha256,uploaded_by) VALUES(?,?,?,decode(?,'hex'),decode(?,'hex'),?,?,?,?) RETURNING id");
            $s->bind_param('sssssiisi', $title, $caption, $category, $fh, $th, $w, $h, $hash, $uid); $s->execute();
            audit($conn, 'gallery_seed_imported', 'gallery_photo', (int)$conn->insert_id, ['file' => $file]);
        }
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable) {}
        error_log('Gallery seed import skipped (' . get_class($e) . ').');
    }
}
