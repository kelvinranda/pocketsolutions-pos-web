<?php
/**
 * 2026-12-07 — Item photos.
 * GET  ?id=<Product ID>&v=<version>  the photo (signed-in staff of the company; cached while the version is unchanged).
 * POST action=upload (file "photo") | action=remove, id, csrf_token  — people who may manage items (JSON answer).
 */
require 'session_check.php';
require 'pockets_config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/role_permissions.php';
require_once __DIR__ . '/includes/product_photos.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    http_response_code(500);
    exit('Database unavailable.');
}
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_set_charset($conn, 'utf8mb4');
$company = trim((string)($_SESSION['the_company'] ?? ''));
$productId = trim((string)($_REQUEST['id'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    psPhotoSend($company !== '' && $productId !== '' ? psPhotoGet($conn, $company, $productId) : null, trim((string)($_GET['v'] ?? '')));
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = static function (array $r, int $code = 200): void {
    http_response_code($code);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
};
if (!psCsrfValidate()) {
    $out(['ok' => false, 'error' => 'Invalid security token. Reload the page and try again.'], 400);
}
if (!psRolePermSession('items_manage', $conn)) {
    $out(['ok' => false, 'error' => 'Your role may not change items.'], 403);
}
if ($company === '' || $productId === '') {
    $out(['ok' => false, 'error' => 'Choose an item.']);
}
$actor = trim((string)($_SESSION['logger'] ?? ''));
$action = (string)($_POST['action'] ?? '');
if ($action === 'remove') {
    $out(psPhotoDelete($conn, $company, $productId, $actor));
}
if ($action !== 'upload') {
    $out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
$f = $_FILES['photo'] ?? null;
if (!is_array($f) || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
    $out(['ok' => false, 'error' => 'Choose a photo.']);
}
$raw = (string)file_get_contents((string)$f['tmp_name']);
$r = psPhotoSave($conn, $company, $productId, $raw, $actor);
if (!empty($r['ok'])) {
    $r['url'] = 'item_photo.php?id=' . rawurlencode($productId) . '&v=' . $r['version'];
}
$out($r);
