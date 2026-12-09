<?php
require_once 'config.php';

$file_name = $_GET['file'] ?? '';
$file_type = $_GET['type'] ?? '';

if ($file_name === '' || $file_type === '') {
    http_response_code(400);
    die('Invalid download link');
}

// Security check
if (strpos($file_name, '..') !== false || strpos($file_name, '/') !== false || strpos($file_name, '\\') !== false) {
    http_response_code(400);
    die('Invalid file name');
}

$allowed_types = ['apk', 'audio', 'files', 'images', 'video', 'websites'];
if (!in_array($file_type, $allowed_types, true)) {
    http_response_code(400);
    die('Invalid type');
}

$file_path = __DIR__ . '/uploads/' . $file_type . '/' . $file_name;

if (!is_file($file_path)) {
    klog('download', 'file nahi mili: ' . $file_type . '/' . $file_name, 'WARN');
    http_response_code(404);
    die('File not found');
}

$db = getDB();

// Update download count
$stmt = $db->prepare('UPDATE files SET downloads = downloads + 1 WHERE stored_name = :stored_name');
$stmt->bindValue(':stored_name', $file_name, SQLITE3_TEXT);
$stmt->execute();

// Get original filename
$stmt = $db->prepare('SELECT original_name FROM files WHERE stored_name = :stored_name');
$stmt->bindValue(':stored_name', $file_name, SQLITE3_TEXT);
$file_data = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
$original_name = $file_data['original_name'] ?? $file_name;
$db->close();

// Custom name URL se (header injection se safe)
$custom_name = $_GET['name'] ?? '';
if ($custom_name !== '') {
    $original_name = basename(str_replace(['"', "\r", "\n", '\\'], '', $custom_name));
}
if ($original_name === '') {
    $original_name = $file_name;
}
$ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $original_name);

klog('download', $original_name . ' (' . $file_type . ') · ' . ip());

// Set headers for download
while (ob_get_level()) { ob_end_clean(); }
set_time_limit(0);
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($original_name));
header('Content-Length: ' . filesize($file_path));
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

readfile($file_path);
exit;
?>
