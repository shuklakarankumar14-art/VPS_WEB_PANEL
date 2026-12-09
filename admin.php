<?php
require_once 'config.php';
requireAdmin();

$db = getDB();
$admin_id = (int)getCurrentUserId();
$admin_name = getCurrentUsername();
$env_admin = getenv('ADMIN_USERNAME') ?: '';
$message = '';
$message_type = '';

function dbRun($db, $sql, $params = []) {
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    return $stmt->execute();
}

function deleteStoredFile($file) {
    $path = __DIR__ . '/uploads/' . basename($file['file_type']) . '/' . basename($file['stored_name']);
    if (is_file($path)) {
        @unlink($path);
    }
}

function getUserById($db, $id) {
    return dbRun($db, 'SELECT id, username, is_admin FROM users WHERE id = :id', ['id' => $id])
        ->fetchArray(SQLITE3_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $message = 'Invalid request. Page refresh karke dobara try karo.';
        $message_type = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $target_id = (int)($_POST['target_id'] ?? 0);
        klog('admin', $admin_name . ': ' . $action . ' #' . $target_id);

        if ($action === 'toggle_admin') {
            $user = getUserById($db, $target_id);
            if (!$user) {
                $message = 'User nahi mila.';
                $message_type = 'error';
            } elseif ($target_id === $admin_id) {
                $message = 'Apni admin role change nahi kar sakte.';
                $message_type = 'error';
            } elseif ($user['username'] === $env_admin) {
                $message = 'Main admin (ADMIN_USERNAME) ki role change nahi ho sakti.';
                $message_type = 'error';
            } else {
                $new_role = $user['is_admin'] ? 0 : 1;
                dbRun($db, 'UPDATE users SET is_admin = :role WHERE id = :id', ['role' => $new_role, 'id' => $target_id]);
                $message = $user['username'] . ($new_role ? ' ab admin hai.' : ' ki admin role hata di gayi.');
                $message_type = 'success';
            }
        } elseif ($action === 'delete_user') {
            $user = getUserById($db, $target_id);
            if (!$user) {
                $message = 'User nahi mila.';
                $message_type = 'error';
            } elseif ($target_id === $admin_id) {
                $message = 'Apni account delete nahi kar sakte.';
                $message_type = 'error';
            } elseif ($user['username'] === $env_admin) {
                $message = 'Main admin (ADMIN_USERNAME) delete nahi ho sakta.';
                $message_type = 'error';
            } else {
                $db->exec('BEGIN');
                $files = dbRun($db, 'SELECT id, stored_name, file_type FROM files WHERE user_id = :id', ['id' => $target_id]);
                while ($file = $files->fetchArray(SQLITE3_ASSOC)) {
                    deleteStoredFile($file);
                }
                dbRun($db, 'DELETE FROM image_shares WHERE file_id IN (SELECT id FROM files WHERE user_id = :id) OR shared_with_user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM files WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM websites WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM remember_tokens WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM users WHERE id = :id', ['id' => $target_id]);
                $db->exec('COMMIT');
                $message = $user['username'] . ' aur uski saari files delete ho gayi.';
                $message_type = 'success';
            }
        } elseif ($action === 'add_user') {
            $nu = trim($_POST['new_username'] ?? '');
            $ne = trim($_POST['new_email'] ?? '');
            $np = (string)($_POST['new_password'] ?? '');
            $na = isset($_POST['new_admin']) ? 1 : 0;
            if (strlen($nu) < 3 || !filter_var($ne, FILTER_VALIDATE_EMAIL) || strlen($np) < 6) {
                $message = 'Username (3+), valid email aur password (6+) zaroori hai.';
                $message_type = 'error';
            } elseif (dbRun($db, 'SELECT id FROM users WHERE username = :u OR email = :e', ['u' => $nu, 'e' => $ne])->fetchArray()) {
                $message = 'Username ya email pehle se maujood hai.';
                $message_type = 'error';
            } else {
                dbRun($db, 'INSERT INTO users (username, email, password, is_admin) VALUES (:u, :e, :p, :a)', ['u' => $nu, 'e' => $ne, 'p' => password_hash($np, PASSWORD_DEFAULT), 'a' => $na]);
                $message = $nu . ' ban gaya' . ($na ? ' (admin)' : '') . '.';
                $message_type = 'success';
            }
        } elseif ($action === 'delete_file') {
            $file = dbRun($db, 'SELECT id, stored_name, file_type, original_name FROM files WHERE id = :id', ['id' => $target_id])
                ->fetchArray(SQLITE3_ASSOC);
            if (!$file) {
                $message = 'File nahi mili.';
                $message_type = 'error';
            } else {
                deleteStoredFile($file);
                dbRun($db, 'DELETE FROM image_shares WHERE file_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM files WHERE id = :id', ['id' => $target_id]);
                $message = '"' . $file['original_name'] . '" delete ho gayi.';
                $message_type = 'success';
            }
        }
    }
}

// Stats
$stats = [
    'users'     => dbRun($db, 'SELECT COUNT(*) AS c FROM users')->fetchArray(SQLITE3_ASSOC)['c'],
    'admins'    => dbRun($db, 'SELECT COUNT(*) AS c FROM users WHERE is_admin = 1')->fetchArray(SQLITE3_ASSOC)['c'],
    'files'     => dbRun($db, 'SELECT COUNT(*) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
    'websites'  => dbRun($db, 'SELECT COUNT(*) AS c FROM websites')->fetchArray(SQLITE3_ASSOC)['c'],
    'storage'   => dbRun($db, 'SELECT COALESCE(SUM(file_size), 0) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
    'downloads' => dbRun($db, 'SELECT COALESCE(SUM(downloads), 0) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
];

// Users list
$users = [];
$res = dbRun($db, 'SELECT u.id, u.username, u.email, u.is_admin, u.created_at, u.last_login,
                          (SELECT COUNT(*) FROM files f WHERE f.user_id = u.id) AS file_count
                   FROM users u ORDER BY u.id DESC LIMIT 200');
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $users[] = $row;
}

// Files list
$files = [];
$res = dbRun($db, 'SELECT f.id, f.original_name, f.file_type, f.file_size, f.downloads, f.created_at, u.username
                   FROM files f JOIN users u ON u.id = f.user_id
                   ORDER BY f.id DESC LIMIT 200');
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $files[] = $row;
}

$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - FileShare Pro</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f5f7fa; color: #333; }
        .navbar {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: #fff; padding: 12px 16px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;
        }
        .navbar h1 { font-size: 20px; }
        .navbar a { color: #fff; text-decoration: none; background: rgba(255,255,255,0.2); padding: 6px 12px; border-radius: 6px; margin-left: 6px; font-size: 14px; }
        .container { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .stat { background: #fff; border-radius: 10px; padding: 16px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); }
        .stat .value { font-size: 22px; font-weight: 700; color: #667eea; }
        .stat .label { font-size: 13px; color: #777; margin-top: 4px; }
        .card { background: #fff; border-radius: 10px; padding: 16px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); margin-bottom: 20px; }
        .card h2 { font-size: 18px; margin-bottom: 12px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; min-width: 600px; }
        th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #eee; white-space: nowrap; }
        th { background: #fafafa; color: #555; font-weight: 600; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 12px; }
        .badge-admin { background: #e8e3ff; color: #5a3fc0; }
        .badge-user { background: #eee; color: #666; }
        .btn { border: none; border-radius: 6px; padding: 6px 10px; font-size: 13px; cursor: pointer; color: #fff; }
        .btn-blue { background: #667eea; }
        .btn-red { background: #e5484d; }
        .btn-gray { background: #999; }
        .msg { padding: 12px; border-radius: 8px; margin-bottom: 16px; font-size: 14px; }
        .msg-success { background: #e6f7ed; color: #17703a; }
        .msg-error { background: #fdecec; color: #b42318; }
        .muted { color: #999; font-size: 12px; }
        form { display: inline; }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>🛡️ Admin Panel</h1>
        <div>
            <span>👤 <?= htmlspecialchars($admin_name) ?></span>
            <a href="dashboard.php">Dashboard</a>
            <a href="keygate.php?panel">🔑 Key Panel</a>
            <a href="logout.php">Logout</a>
        </div>
    </div>

    <div class="container">
        <?php if ($message): ?>
            <div class="msg msg-<?= $message_type === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <div class="stats">
            <div class="stat"><div class="value"><?= (int)$stats['users'] ?></div><div class="label">Users</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['admins'] ?></div><div class="label">Admins</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['files'] ?></div><div class="label">Files</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['websites'] ?></div><div class="label">Websites</div></div>
            <div class="stat"><div class="value"><?= formatFileSize((int)$stats['storage']) ?></div><div class="label">Storage</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['downloads'] ?></div><div class="label">Downloads</div></div>
        </div>

        <div class="card">
            <h2>➕ Quick Actions</h2>
            <p class="muted" style="margin-bottom:10px">Keys banana, plans, orders, bot settings aur logs: <a href="keygate.php?panel">🔑 Key Panel</a> · Files/APK/Video/Audio/Image/Website upload: <a href="dashboard.php">Dashboard</a></p>
            <form method="post" style="display:block">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="add_user">
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <input name="new_username" placeholder="Username" required style="padding:8px;border:1px solid #ddd;border-radius:6px">
                    <input name="new_email" type="email" placeholder="Email" required style="padding:8px;border:1px solid #ddd;border-radius:6px">
                    <input name="new_password" type="password" placeholder="Password (6+)" required style="padding:8px;border:1px solid #ddd;border-radius:6px">
                    <label style="display:flex;align-items:center;gap:4px;font-size:14px"><input type="checkbox" name="new_admin" value="1"> Admin</label>
                    <button class="btn btn-blue">➕ User jodein</button>
                </div>
            </form>
        </div>

        <div class="card">
            <h2>Users (latest 200)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Username</th><th>Email</th><th>Role</th><th>Files</th><th>Joined</th><th>Last login</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php $is_self = (int)$u['id'] === $admin_id; $is_main = $u['username'] === $env_admin; ?>
                        <tr>
                            <td><?= (int)$u['id'] ?></td>
                            <td><?= htmlspecialchars($u['username']) ?><?= $is_self ? ' <span class="muted">(you)</span>' : '' ?></td>
                            <td><?= htmlspecialchars($u['email']) ?></td>
                            <td><span class="badge <?= $u['is_admin'] ? 'badge-admin' : 'badge-user' ?>"><?= $u['is_admin'] ? 'Admin' : 'User' ?></span></td>
                            <td><?= (int)$u['file_count'] ?></td>
                            <td><?= htmlspecialchars($u['created_at']) ?></td>
                            <td><?= htmlspecialchars($u['last_login'] ?? '-') ?></td>
                            <td>
                                <?php if (!$is_self && !$is_main): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="toggle_admin">
                                        <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-blue" type="submit"><?= $u['is_admin'] ? 'Remove admin' : 'Make admin' ?></button>
                                    </form>
                                    <form method="post" onsubmit="return confirm('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?> aur uski saari files permanently delete ho jayengi. Pakka?');">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-red" type="submit">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">protected</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h2>Files (latest 200)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Name</th><th>Type</th><th>Size</th><th>Owner</th><th>Downloads</th><th>Uploaded</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($files as $f): ?>
                        <tr>
                            <td><?= (int)$f['id'] ?></td>
                            <td><?= htmlspecialchars($f['original_name']) ?></td>
                            <td><?= htmlspecialchars($f['file_type']) ?></td>
                            <td><?= formatFileSize((int)$f['file_size']) ?></td>
                            <td><?= htmlspecialchars($f['username']) ?></td>
                            <td><?= (int)$f['downloads'] ?></td>
                            <td><?= htmlspecialchars($f['created_at']) ?></td>
                            <td>
                                <form method="post" onsubmit="return confirm('Ye file permanently delete ho jayegi. Pakka?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="delete_file">
                                    <input type="hidden" name="target_id" value="<?= (int)$f['id'] ?>">
                                    <button class="btn btn-red" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>
