<?php
require_once 'config.php';

/*
 * Hosted websites ab  /view_site.php/<user_id>/<site>/<file>  URL par chalti hain,
 * taaki site ke andar ke relative links (style.css, js, images) sahi chalein.
 * Purane ?user=&site= links apne aap naye URL par redirect ho jate hain.
 * Uploaded PHP kabhi execute nahi hota (security).
 */
$script = $_SERVER['SCRIPT_NAME'];
$pi = $_SERVER['PATH_INFO'] ?? '';

if ($pi === '' && isset($_GET['user'], $_GET['site'])) {
    $to = $script . '/' . (int)$_GET['user'] . '/' . rawurlencode((string)$_GET['site']) . '/' . ltrim((string)($_GET['file'] ?? ''), '/');
    header('Location: ' . $to, true, 301);
    exit;
}

$parts = explode('/', ltrim($pi, '/'), 3);
$user_id = (int)($parts[0] ?? 0);
$site = $parts[1] ?? '';
$rel = $parts[2] ?? '';

if ($user_id <= 0 || !preg_match('/^[a-z0-9-]+$/', $site)) {
    http_response_code(400);
    die('Invalid website URL');
}

if (count($parts) < 3) {
    header('Location: ' . $script . '/' . $user_id . '/' . $site . '/', true, 302);
    exit;
}

$base = realpath(__DIR__ . '/uploads/websites/' . $user_id . '/' . $site);
if (!$base || !is_dir($base)) {
    klog('site', 'website nahi mili: ' . $user_id . '/' . $site, 'WARN');
    http_response_code(404);
    die('Website not found');
}

$path = realpath($base . '/' . ($rel === '' ? '.' : $rel));
if ($path && is_dir($path)) {
    foreach (['index.html', 'index.htm'] as $i) {
        if (is_file($path . '/' . $i)) { $path = $path . '/' . $i; break; }
    }
}
if (!$path || !is_file($path) || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(404);
    die('File not found in website');
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
if (preg_match('/^(php[0-9]*|phtml|phar|pht|phps|cgi|pl|py|sh|htaccess)$/', $ext)) {
    http_response_code(403);
    die('Forbidden');
}

// Sirf main page par view count
if (in_array(basename($path), ['index.html', 'index.htm'], true) && dirname($path) === $base) {
    $db = getDB();
    $stmt = $db->prepare('UPDATE websites SET views = views + 1 WHERE user_id = :user_id AND site_name = :site_name');
    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
    $stmt->bindValue(':site_name', $site, SQLITE3_TEXT);
    $stmt->execute();
    $db->close();
}

$types = [
    'html' => 'text/html; charset=UTF-8', 'htm' => 'text/html; charset=UTF-8',
    'css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'mjs' => 'application/javascript; charset=UTF-8',
    'json' => 'application/json; charset=UTF-8', 'txt' => 'text/plain; charset=UTF-8', 'xml' => 'application/xml; charset=UTF-8',
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'pdf' => 'application/pdf',
];
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
// Hosted site ko main site ki cookies/session tak pahunchne se rokta hai
header('Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-modals allow-downloads');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($path));
while (ob_get_level()) { ob_end_clean(); }
readfile($path);
exit;
?>
