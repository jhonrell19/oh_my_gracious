<?php

declare(strict_types=1);

// Serves a gallery photo. Published photos are public; hidden ones only to the owner.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/gallery-helper.php';
header('X-Content-Type-Options: nosniff');

$id = (int)($_GET['id'] ?? 0);
$thumb = isset($_GET['thumb']);
if ($id <= 0 || !galleryReady($conn)) { http_response_code(404); exit; }
$column = $thumb ? 'thumb_bytes' : 'image_bytes';
$s = $conn->prepare("SELECT encode($column,'hex') AS hex_bytes, sha256, is_published FROM gallery_photos WHERE id=?");
$s->bind_param('i', $id); $s->execute();
$row = $s->get_result()->fetch_assoc();
$isOwner = ($_SESSION['role'] ?? '') === 'super_admin' && !empty($_SESSION['mfa_verified']);
if (!$row || (!in_array($row['is_published'], [true, 1, '1', 't', 'true'], true) && !$isOwner)) { http_response_code(404); exit; }
$etag = '"' . substr((string)$row['sha256'], 0, 32) . ($thumb ? 't' : 'f') . '"';
header('ETag: ' . $etag);
header('Cache-Control: ' . ($isOwner ? 'private, max-age=60' : 'public, max-age=86400'));
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
$bytes = (string)hex2bin((string)$row['hex_bytes']);
header('Content-Type: image/jpeg');
header('Content-Length: ' . strlen($bytes));
echo $bytes;
