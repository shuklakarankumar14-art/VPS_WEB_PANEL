<?php
require_once 'config.php';

$user_id = $_GET['user'] ?? 0;
$site_name = $_GET['site'] ?? '';
$file = $_GET['file'] ?? 'index.html';

if (empty($user_id) || empty($site_name)) {
    die('Invalid website URL');
}

// Security check
if (strpos($site_name, '..') !== false || strpos($site_name, '/') !== false) {
    die('Invalid site name');
}

if (strpos($file, '..') !== false) {
    die('Invalid file name');
}

$site_path = __DIR__ . '/uploads/websites/' . $user_id . '/' . $site_name;

if (!is_dir($site_path)) {
    die('Website not found');
}

// Update view count
$db = getDB();
$stmt = $db->prepare('UPDATE websites SET views = views + 1 WHERE user_id = :user_id AND site_name = :site_name');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$stmt->bindValue(':site_name', $site_name, SQLITE3_TEXT);
$stmt->execute();

// Find the requested file
$file_path = $site_path . '/' . $file;

// If file doesn't exist, try common index files
if (!file_exists($file_path)) {
    $index_files = ['index.html', 'index.htm', 'index.php'];
    foreach ($index_files as $index) {
        if (file_exists($site_path . '/' . $index)) {
            $file_path = $site_path . '/' . $index;
            break;
        }
    }
}

if (!file_exists($file_path)) {
    die('File not found in website');
}

// Get file extension and set content type
$file_ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
$content_types = [
    'html' => 'text/html; charset=UTF-8',
    'htm' => 'text/html; charset=UTF-8',
    'css' => 'text/css; charset=UTF-8',
    'js' => 'application/javascript; charset=UTF-8',
    'php' => 'text/html; charset=UTF-8',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon'
];

if (isset($content_types[$file_ext])) {
    header('Content-Type: ' . $content_types[$file_ext]);
}

// Execute PHP files
if ($file_ext === 'php') {
    // Change directory to site path for relative includes
    chdir($site_path);
    include($file_path);
} else {
    // Output other files directly
    readfile($file_path);
}

exit;
?>
