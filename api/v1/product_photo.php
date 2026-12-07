<?php
/** 2026-12-07 — GET ?product_id=…&v=… — one item photo for this till's company (till token required). The till keeps it
 * on the PC and asks again only when the catalogue shows another version. */
require __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/product_photos.php';
apiRequireMethod('GET');
$till = apiTill($conn);
$productId = trim((string)($_GET['product_id'] ?? ''));
if ($productId === '') {
    apiFail('Which item?', 400);
}
$photo = psPhotoGet($conn, (string)$till['company_name'], $productId);
mysqli_close($conn);
psPhotoSend($photo, trim((string)($_GET['v'] ?? '')));
