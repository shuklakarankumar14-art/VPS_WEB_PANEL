<?php
require_once __DIR__ . '/keygate.php'; // hardcoded settings + logging + KeyGate

// Database Configuration
define('DB_FILE', getenv('DB_FILE') ?: __DIR__ . '/database.db');

// Security Configuration
define('UPLOAD_MAX_SIZE', 100 * 1024 * 1024); // 100MB
define('SESSION_TIMEOUT', 3600 * 24 * 7); // 7 days

// Initialize Database
function initDatabase() {
    $db = new SQLite3(DB_FILE);
    
    // Create users table
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT UNIQUE NOT NULL,
        email TEXT UNIQUE NOT NULL,
        password TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_login DATETIME,
        is_admin INTEGER DEFAULT 0
    )");
    
    // Create files table
    $db->exec("CREATE TABLE IF NOT EXISTS files (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        file_type TEXT NOT NULL,
        original_name TEXT NOT NULL,
        stored_name TEXT NOT NULL,
        file_size INTEGER NOT NULL,
        download_link TEXT NOT NULL,
        downloads INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");
    
    // Create remember tokens table
    $db->exec("CREATE TABLE IF NOT EXISTS remember_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token TEXT UNIQUE NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");
    
    // Create image shares table
    $db->exec("CREATE TABLE IF NOT EXISTS image_shares (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id INTEGER NOT NULL,
        shared_with_user_id INTEGER NOT NULL,
        shared_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (file_id) REFERENCES files(id),
        FOREIGN KEY (shared_with_user_id) REFERENCES users(id)
    )");
    
    // Create websites table
    $db->exec("CREATE TABLE IF NOT EXISTS websites (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        site_name TEXT NOT NULL,
        site_url TEXT NOT NULL,
        views INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");
    
    return $db;
}

// Get database connection
function getDB() {
    $db = new SQLite3(DB_FILE);
    $db->busyTimeout(8000); // 'database is locked' error se bachne ke liye
    return $db;
}

// Start session with security
function startSecureSession() {
    if (session_status() === PHP_SESSION_NONE) {
        kg_sess_path(); // sessions /data me save (redeploy par logout nahi hoga)
        ini_set('session.cookie_httponly', 1);
        ini_set('session.use_only_cookies', 1);
        ini_set('session.cookie_secure', https() ? 1 : 0); // Railway proxy ke piche bhi sahi
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.gc_maxlifetime', SESSION_TIMEOUT);
        session_start();
    }
}

// Check if user is logged in
function isLoggedIn() {
    startSecureSession();
    return isset($_SESSION['user_id']) && isset($_SESSION['username']);
}

// Get current user ID
function getCurrentUserId() {
    return $_SESSION['user_id'] ?? null;
}

// Get current username
function getCurrentUsername() {
    return $_SESSION['username'] ?? null;
}

// Redirect to login if not authenticated
function requireLogin() {
    require_once __DIR__ . '/keygate.php'; keygate_guard();
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

// Format file size
function formatFileSize($bytes) {
    if ($bytes == 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 2) . ' ' . $units[$pow];
}

// Generate random string
function generateRandomString($length = 16) {
    return bin2hex(random_bytes($length / 2));
}

// Clean filename
function cleanFilename($filename) {
    $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
    return $filename;
}

// Get base URL
function getBaseUrl() {
    // Railway proxy ke piche https sahi pakadta hai (pehle http:// link ban rahe the)
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
    if ($dir === '.') $dir = '';
    return rtrim(public_url() . $dir, '/');
}

// Generate remember me token
function generateRememberToken($user_id, $days = 7) {
    $db = getDB();
    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', time() + ($days * 24 * 3600));
    
    $stmt = $db->prepare('INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (:user_id, :token, :expires_at)');
    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $stmt->bindValue(':expires_at', $expires_at, SQLITE3_TEXT);
    $stmt->execute();
    
    return $token;
}

// Verify remember me token
function verifyRememberToken($token) {
    $db = getDB();
    $stmt = $db->prepare('SELECT user_id FROM remember_tokens WHERE token = :token AND expires_at > CURRENT_TIMESTAMP');
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);
    
    if ($row) {
        return $row['user_id'];
    }
    return null;
}

// Clean expired tokens
function cleanExpiredTokens() {
    $db = getDB();
    $db->exec('DELETE FROM remember_tokens WHERE expires_at < CURRENT_TIMESTAMP');
}

// Rename file
function renameFile($file_id, $user_id, $new_name) {
    if (empty($new_name)) {
        return false;
    }
    
    $db = getDB();
    $stmt = $db->prepare('UPDATE files SET original_name = :new_name WHERE id = :id AND user_id = :user_id');
    $stmt->bindValue(':new_name', $new_name, SQLITE3_TEXT);
    $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
    return $stmt->execute();
}

// ---------- Admin & security helpers ----------

// Purane database me is_admin column add karta hai aur ADMIN_USERNAME ko admin banata hai
function ensureSchema() {
    $db = getDB();
    $db->exec('PRAGMA journal_mode=WAL');
    $cols = [];
    $res = $db->query('PRAGMA table_info(users)');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $cols[] = $row['name'];
    }
    if (!in_array('is_admin', $cols, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN is_admin INTEGER DEFAULT 0');
    }
    $ps = admin_passes();
    $adminUser = getenv('ADMIN_USERNAME') ?: KG_ADMIN_USER;
    $adminPass = $ps[0] ?? '';
    $adminEmail = getenv('ADMIN_EMAIL') ?: 'admin@fileshare.local';
    if ($adminUser && $adminPass) {
        $stmt = $db->prepare('SELECT id, is_admin FROM users WHERE username = :u');
        $stmt->bindValue(':u', $adminUser, SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        $marker = dirname(DB_FILE) . '/.admin_sync';
        $sig = sha1($adminUser . '|' . $adminPass);
        if (!$row) {
            // Admin account pehli baar bana do
            $stmt = $db->prepare('INSERT OR IGNORE INTO users (username, email, password, is_admin) VALUES (:u, :e, :p, 1)');
            $stmt->bindValue(':u', $adminUser, SQLITE3_TEXT);
            $stmt->bindValue(':e', $adminEmail, SQLITE3_TEXT);
            $stmt->bindValue(':p', password_hash($adminPass, PASSWORD_DEFAULT), SQLITE3_TEXT);
            $stmt->execute();
            @file_put_contents($marker, $sig);
            klog('admin', 'Admin account bana: ' . $adminUser);
        } else {
            // Password badla ho to hi sync (bcrypt har request par nahi chalta)
            if (@file_get_contents($marker) !== $sig) {
                $stmt = $db->prepare('UPDATE users SET password = :p WHERE id = :id');
                $stmt->bindValue(':p', password_hash($adminPass, PASSWORD_DEFAULT), SQLITE3_TEXT);
                $stmt->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
                $stmt->execute();
                @file_put_contents($marker, $sig);
                klog('admin', 'Admin password sync: ' . $adminUser);
            }
            if ((int)$row['is_admin'] !== 1) {
                $stmt = $db->prepare('UPDATE users SET is_admin = 1 WHERE id = :id');
                $stmt->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
                $stmt->execute();
            }
        }
    }
    $db->close();
}

// Har request me DB se check hota hai, taaki role change turant effect ho
function isAdmin() {
    if (!isLoggedIn()) {
        return false;
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT is_admin FROM users WHERE id = :id');
    $stmt->bindValue(':id', getCurrentUserId(), SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    $db->close();
    return $row && (int)$row['is_admin'] === 1;
}

function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        http_response_code(403);
        die('Access denied: sirf admin ke liye.');
    }
}

function csrfToken() {
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf() {
    $sent = $_POST['csrf_token'] ?? '';
    return is_string($sent) && hash_equals(csrfToken(), $sent);
}

// Admin user (ADMIN_USERNAME ya KG_ADMIN_USER) ki row deta hai
function ensureAdminUser() {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, username FROM users WHERE username = :u');
    $stmt->bindValue(':u', getenv('ADMIN_USERNAME') ?: KG_ADMIN_USER, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    $db->close();
    return $row ?: null;
}

// File ka owner check (IDOR se bachav)
function ownsFile($db, $file_id, $user_id) {
    $stmt = $db->prepare('SELECT id FROM files WHERE id = :id AND user_id = :uid');
    $stmt->bindValue(':id', (int)$file_id, SQLITE3_INTEGER);
    $stmt->bindValue(':uid', (int)$user_id, SQLITE3_INTEGER);
    return (bool)$stmt->execute()->fetchArray();
}

// Initialize database on first load
if (!is_dir(dirname(DB_FILE))) {
    @mkdir(dirname(DB_FILE), 0775, true);
}
if (!file_exists(DB_FILE)) {
    initDatabase();
}
ensureSchema();
?>
