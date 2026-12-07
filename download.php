<?php
/**
 * 受保护的文件下载（MySQL 版）：
 * 只有文件所属工单归属当前卡密、且状态为 done 时才允许下载。
 */
require_once __DIR__ . '/includes/bootstrap.php';

$cardId = require_user();
cleanup_expired_delivery_files();
$fileId = (int)($_GET['file'] ?? 0);

if ($fileId <= 0) {
    http_response_code(400);
    exit('Bad request');
}

$row = db_one(
    'SELECT f.stored_name, f.original_name, f.ticket_id, t.card_id, t.status
     FROM ' . t('delivery_files') . ' f
     JOIN ' . t('tickets') . ' t ON t.id = f.ticket_id
     WHERE f.id = ?',
    [$fileId]
);

if (!$row) {
    http_response_code(404);
    exit('Not found');
}
if (($row['card_id'] ?? '') !== $cardId || ($row['status'] ?? '') !== 'done') {
    http_response_code(403);
    exit('Forbidden');
}
if (!preg_match('/^[a-f0-9]{32}\.bin$/', (string)($row['stored_name'] ?? ''))) {
    http_response_code(404);
    exit('Not found');
}

$path = UPLOAD_DIR . '/' . $row['ticket_id'] . '/' . $row['stored_name'];
if (!is_file($path)) {
    http_response_code(404);
    exit('Not found');
}

$name = safe_filename((string)($row['original_name'] ?? 'download.bin'));
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="download.bin"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Content-Length: ' . (string)filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
while (ob_get_level() > 0) {
    ob_end_clean();
}
readfile($path);
exit;
