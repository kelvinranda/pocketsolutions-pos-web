<?php
/**
 * 2026-12-07 — Item photos for the POS (web cards, Windows tills).
 *
 * One photo per company + Product ID, stored in the database like the invoice logo (nothing is written to the webroot,
 * and backups carry it). The browser shrinks the picture before upload (about 640 px, JPEG), so the server needs no
 * image library: it only checks the type, size and dimensions. Each photo has a version (the first 12 characters of
 * its SHA-1), which is in every URL, so browsers and tills cache a photo until it changes.
 */

const PS_PHOTO_MAX_BYTES = 450000;
const PS_PHOTO_MAX_SIDE = 2000;

function psPhotoEnsureSchema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $ok = (bool)mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_photos (
        company_name VARCHAR(250) NOT NULL,
        product_id VARCHAR(100) NOT NULL,
        mime VARCHAR(20) NOT NULL,
        data MEDIUMBLOB NOT NULL,
        version CHAR(12) NOT NULL,
        updated_by VARCHAR(250) NULL,
        updated_at DATETIME NULL,
        PRIMARY KEY (company_name, product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok;
}

/** [product_id => version] for every item of the company that has a photo. */
function psPhotoVersions(mysqli $conn, string $company): array
{
    $company = trim($company);
    if ($company === '' || !psPhotoEnsureSchema($conn)) {
        return [];
    }
    $stmt = mysqli_prepare($conn, 'SELECT product_id, version FROM product_photos WHERE company_name = ?');
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 's', $company);
    mysqli_stmt_execute($stmt);
    $out = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
        $out[(string)$r['product_id']] = (string)$r['version'];
    }
    mysqli_stmt_close($stmt);
    return $out;
}

/** @return array{mime:string,data:string,version:string}|null */
function psPhotoGet(mysqli $conn, string $company, string $productId): ?array
{
    if (trim($company) === '' || trim($productId) === '' || !psPhotoEnsureSchema($conn)) {
        return null;
    }
    $stmt = mysqli_prepare($conn, 'SELECT mime, data, version FROM product_photos WHERE company_name = ? AND product_id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $c = trim($company);
    $p = trim($productId);
    mysqli_stmt_bind_param($stmt, 'ss', $c, $p);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ? ['mime' => (string)$row['mime'], 'data' => (string)$row['data'], 'version' => (string)$row['version']] : null;
}

/** Check an uploaded picture. @return array{ok:bool,error?:string,mime?:string} */
function psPhotoCheck(string $raw): array
{
    $n = strlen($raw);
    if ($n < 100) {
        return ['ok' => false, 'error' => 'Choose a photo.'];
    }
    if ($n > PS_PHOTO_MAX_BYTES) {
        return ['ok' => false, 'error' => 'That photo is too large. Choose a smaller one (it is shrunk before upload; reload the page and try again).'];
    }
    $info = @getimagesizefromstring($raw);
    $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return ['ok' => false, 'error' => 'The photo must be a JPEG, PNG or WebP picture.'];
    }
    if ($info[0] < 32 || $info[1] < 32 || $info[0] > PS_PHOTO_MAX_SIDE || $info[1] > PS_PHOTO_MAX_SIDE) {
        return ['ok' => false, 'error' => 'The photo must be between 32 and ' . PS_PHOTO_MAX_SIDE . ' pixels wide and high.'];
    }
    return ['ok' => true, 'mime' => $mime];
}

/** Save (or replace) an item's photo. $raw = the picture's bytes. */
function psPhotoSave(mysqli $conn, string $company, string $productId, string $raw, string $actor): array
{
    $company = trim($company);
    $productId = trim($productId);
    if ($company === '' || $productId === '' || !psPhotoEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'The photo could not be saved.'];
    }
    $chk = psPhotoCheck($raw);
    if (!$chk['ok']) {
        return $chk;
    }
    $e = mysqli_prepare($conn, "SELECT 1 FROM goods WHERE product_id = ? AND (company_name = ? OR company_name IS NULL OR company_name = '') LIMIT 1");
    if ($e) {
        mysqli_stmt_bind_param($e, 'ss', $productId, $company);
        mysqli_stmt_execute($e);
        $found = (bool)mysqli_fetch_row(mysqli_stmt_get_result($e));
        mysqli_stmt_close($e);
        if (!$found) {
            return ['ok' => false, 'error' => 'That item was not found.'];
        }
    }
    $version = substr(sha1($raw), 0, 12);
    $now = date('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, 'INSERT INTO product_photos (company_name, product_id, mime, data, version, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE mime = VALUES(mime), data = VALUES(data), version = VALUES(version), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
    if (!$stmt) {
        return ['ok' => false, 'error' => 'The photo could not be saved.'];
    }
    $null = null;
    $mime = (string)$chk['mime'];
    mysqli_stmt_bind_param($stmt, 'sssbsss', $company, $productId, $mime, $null, $version, $actor, $now);
    mysqli_stmt_send_long_data($stmt, 3, $raw);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if (!$ok) {
        return ['ok' => false, 'error' => 'The photo could not be saved.'];
    }
    if (function_exists('psSecurityAudit')) {
        psSecurityAudit($conn, 'SETTING_CHANGE', ['target_type' => 'product', 'target_id' => $productId, 'summary' => 'Item photo uploaded for ' . $productId]);
    }
    return ['ok' => true, 'version' => $version];
}

function psPhotoDelete(mysqli $conn, string $company, string $productId, string $actor): array
{
    if (!psPhotoEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'The photo could not be removed.'];
    }
    $stmt = mysqli_prepare($conn, 'DELETE FROM product_photos WHERE company_name = ? AND product_id = ?');
    if (!$stmt) {
        return ['ok' => false, 'error' => 'The photo could not be removed.'];
    }
    $c = trim($company);
    $p = trim($productId);
    mysqli_stmt_bind_param($stmt, 'ss', $c, $p);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($ok && function_exists('psSecurityAudit')) {
        psSecurityAudit($conn, 'SETTING_CHANGE', ['target_type' => 'product', 'target_id' => $p, 'summary' => 'Item photo removed for ' . $p]);
    }
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'The photo could not be removed.'];
}

/** Send the picture (a versioned URL may be cached for a year). Ends the request. */
function psPhotoSend(?array $photo, string $askedVersion): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if ($photo === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'No photo.';
        exit;
    }
    header_remove('Content-Type');
    header('Content-Type: ' . $photo['mime']);
    header('Content-Length: ' . strlen($photo['data']));
    header('X-Content-Type-Options: nosniff');
    header('ETag: "' . $photo['version'] . '"');
    header($askedVersion !== '' && hash_equals($photo['version'], $askedVersion)
        ? 'Cache-Control: private, max-age=31536000, immutable'
        : 'Cache-Control: private, no-cache');
    echo $photo['data'];
    exit;
}
