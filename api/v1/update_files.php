<?php
/**
 * GET ?version=1.2.0 — every file of that release with its size and SHA-256 (till token required). The till compares
 * them with its own program files and downloads only the ones that differ (update_download.php?version=…&file=…).
 */
require __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/desktop_updates.php';
apiRequireMethod('GET');
apiTill($conn);
$version = trim((string)($_GET['version'] ?? ''));
$r = psDuValidVersion($version) ? psDuFind($conn, $version) : null;
if (!$r || (int)$r['active'] !== 1) {
    apiFail('That release is not available.', 404, 'not_found');
}
$path = psDuRoot() . DIRECTORY_SEPARATOR . basename((string)$r['filename']);
$m = is_file($path) ? psDuManifest($path) : null;
if ($m === null) {
    apiFail('A file list is not available for this release.', 404, 'not_found');
}
psDuCountDownload($conn, $version);
apiRespond(['success' => true, 'version' => $version, 'files' => $m['files']]);
