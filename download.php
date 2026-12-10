<?php
require_once 'config.php';

$file_name = $_GET['file'] ?? '';
$file_type = $_GET['type'] ?? '';

if (empty($file_name) || empty($file_type)) {
    die('Invalid download link');
}

// Security check
if (strpos($file_name, '..') !== false || strpos($file_name, '/') !== false) {
    die('Invalid file name');
}

$allowed_types = ['apk', 'audio', 'files', 'images', 'video', 'websites'];
if (!in_array($file_type, $allowed_types, true)) {
    die('Invalid type');
}

$file_path = __DIR__ . '/uploads/' . $file_type . '/' . $file_name;

if (!file_exists($file_path)) {
    die('File not found');
}

// Update download count
$db = getDB();
$stmt = $db->prepare('UPDATE files SET downloads = downloads + 1 WHERE stored_name = :stored_name');
$stmt->bindValue(':stored_name', $file_name, SQLITE3_TEXT);
$stmt->execute();

// Get original filename
$stmt = $db->prepare('SELECT original_name FROM files WHERE stored_name = :stored_name');
$stmt->bindValue(':stored_name', $file_name, SQLITE3_TEXT);
$result = $stmt->execute();
$file_data = $result->fetchArray(SQLITE3_ASSOC);
$original_name = $file_data['original_name'] ?? $file_name;

// Check if custom name is provided in URL
$custom_name = $_GET['name'] ?? '';
if (!empty($custom_name)) {
    $original_name = str_replace(['"', "\r", "\n"], '', urldecode($custom_name));
}

// Set headers for download
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $original_name . '"');
header('Content-Length: ' . filesize($file_path));
header('Cache-Control: no-cache');

// Output file
readfile($file_path);
exit;
?>
