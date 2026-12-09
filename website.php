<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Handle website upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        // Delete website
        $site_id = $_POST['site_id'] ?? 0;
        $stmt = $db->prepare('SELECT site_name FROM websites WHERE id = :id AND user_id = :user_id');
        $stmt->bindValue(':id', $site_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $site = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($site) {
            $site_path = __DIR__ . '/uploads/websites/' . $user_id . '/' . $site['site_name'];
            if ($site['site_name'] !== '' && is_dir($site_path)) {
                deleteDirectory($site_path);
            }
            
            $stmt = $db->prepare('DELETE FROM websites WHERE id = :id');
            $stmt->bindValue(':id', $site_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'Website deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['website_file']) || isset($_POST['html_code'])) {
        $site_name = trim($_POST['site_name'] ?? '');
        
        if (empty($site_name)) {
            $message = 'Please enter a site name';
            $message_type = 'error';
        } else {
            $site_name = preg_replace('/[^a-z0-9-]/', '', strtolower($site_name));
            
            // Check if site name exists
            $stmt = $db->prepare('SELECT id FROM websites WHERE site_name = :site_name');
            $stmt->bindValue(':site_name', $site_name, SQLITE3_TEXT);
            $result = $stmt->execute();
            
            if ($site_name === '' || $result->fetchArray()) {
                $message = $site_name === '' ? 'Invalid site name (sirf a-z, 0-9 aur - allowed)' : 'Site name already taken. Please choose another.';
                $message_type = 'error';
            } else {
                $upload_dir = __DIR__ . '/uploads/websites/' . $user_id . '/' . $site_name;
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                
                $success = false;
                
                // Handle file upload
                if (isset($_FILES['website_file']) && $_FILES['website_file']['error'] === UPLOAD_ERR_OK) {
                    $file = $_FILES['website_file'];
                    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    
                    if ($file_ext === 'zip') {
                        // Extract ZIP
                        if (!class_exists('ZipArchive')) {
                            klog('site', 'ZipArchive extension missing', 'ERROR');
                        } else {
                            $zip = new ZipArchive();
                            if ($zip->open($file['tmp_name']) === TRUE) {
                                $zip->extractTo($upload_dir);
                                $zip->close();
                                kg_purge_dangerous($upload_dir); // PHP/script files hata do
                                $success = true;
                            }
                        }
                    } elseif (in_array($file_ext, ['html', 'htm', 'txt', 'css', 'js'], true)) {
                        // Single file
                        $target_file = $upload_dir . '/index.' . ($file_ext === 'htm' ? 'html' : $file_ext);
                        if (move_uploaded_file($file['tmp_name'], $target_file)) {
                            $success = true;
                        }
                    }
                }
                
                // Handle code editor
                if (isset($_POST['html_code']) && !empty($_POST['html_code'])) {
                    $html_code = $_POST['html_code'];
                    file_put_contents($upload_dir . '/index.html', $html_code);
                    $success = true;
                }
                
                if ($success) {
                    $site_url = getBaseUrl() . '/view_site.php/' . $user_id . '/' . $site_name . '/';
                    klog('site', getCurrentUsername() . ' ne website banayi: ' . $site_name);
                    
                    $stmt = $db->prepare('INSERT INTO websites (user_id, site_name, site_url) VALUES (:user_id, :site_name, :site_url)');
                    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                    $stmt->bindValue(':site_name', $site_name, SQLITE3_TEXT);
                    $stmt->bindValue(':site_url', $site_url, SQLITE3_TEXT);
                    $stmt->execute();
                    
                    $message = 'Website uploaded successfully!';
                    $message_type = 'success';
                } else {
                    $message = 'Failed to upload website';
                    $message_type = 'error';
                }
            }
        }
    }
}

// Get user websites
$stmt = $db->prepare('SELECT * FROM websites WHERE user_id = :user_id ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$websites = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $websites[] = $row;
}

function deleteDirectory($dir) {
    if (!is_dir($dir)) return;
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = $dir . '/' . $file;
        is_dir($path) ? deleteDirectory($path) : unlink($path);
    }
    rmdir($dir);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Website Hosting - FileShare Pro</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f5f7fa;
        }
        
        .navbar {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 24px;
        }
        
        .navbar a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 8px 20px;
            border-radius: 6px;
            text-decoration: none;
            transition: background 0.3s;
        }
        
        .navbar a:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 0 20px;
        }
        
        .upload-section {
            background: white;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            margin-bottom: 30px;
        }
        
        .section-title {
            font-size: 24px;
            margin-bottom: 20px;
            color: #333;
        }
        
        .tabs {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            border-bottom: 2px solid #e0e0e0;
        }
        
        .tab {
            padding: 12px 24px;
            cursor: pointer;
            border: none;
            background: none;
            font-size: 16px;
            color: #666;
            transition: all 0.3s;
        }
        
        .tab.active {
            color: #667eea;
            border-bottom: 3px solid #667eea;
            font-weight: 600;
        }
        
        .tab-content {
            display: none;
        }
        
        .tab-content.active {
            display: block;
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 500;
        }
        
        .form-group input[type="text"],
        .form-group input[type="file"],
        .form-group textarea {
            width: 100%;
            padding: 12px;
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            font-size: 14px;
            font-family: inherit;
        }
        
        .form-group textarea {
            min-height: 300px;
            font-family: 'Courier New', monospace;
        }
        
        .form-group input:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .btn {
            padding: 12px 30px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }
        
        .alert {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        
        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .websites-list {
            background: white;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        
        .website-item {
            padding: 20px;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            margin-bottom: 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .website-info h3 {
            color: #333;
            margin-bottom: 8px;
        }
        
        .website-info p {
            color: #666;
            font-size: 14px;
        }
        
        .website-info a {
            color: #667eea;
            text-decoration: none;
            word-break: break-all;
        }
        
        .website-actions {
            display: flex;
            gap: 10px;
        }
        
        .btn-small {
            padding: 8px 16px;
            font-size: 14px;
        }
        
        .btn-danger {
            background: #dc3545;
        }
        
        .btn-danger:hover {
            background: #c82333;
        }
        
        .empty-state {
            text-align: center;
            padding: 40px;
            color: #999;
        }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>🌐 Website Hosting</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Website</h2>
            
            <div class="tabs">
                <button class="tab active" onclick="switchTab('file')">📁 Upload File</button>
                <button class="tab" onclick="switchTab('code')">💻 Code Editor</button>
            </div>
            
            <div id="file-tab" class="tab-content active">
                <form method="POST" enctype="multipart/form-data">
                    <div class="form-group">
                        <label>Site Name (URL)</label>
                        <input type="text" name="site_name" placeholder="my-awesome-site" required>
                        <small style="color: #666;">Only lowercase letters, numbers, and hyphens allowed</small>
                    </div>
                    
                    <div class="form-group">
                        <label>Upload File (HTML, CSS, JS, PHP, or ZIP)</label>
                        <input type="file" name="website_file" accept=".html,.htm,.css,.js,.php,.zip" required>
                    </div>
                    
                    <button type="submit" class="btn">Upload Website</button>
                </form>
            </div>
            
            <div id="code-tab" class="tab-content">
                <form method="POST">
                    <div class="form-group">
                        <label>Site Name (URL)</label>
                        <input type="text" name="site_name" placeholder="my-awesome-site" required>
                    </div>
                    
                    <div class="form-group">
                        <label>HTML Code</label>
                        <textarea name="html_code" placeholder="<!DOCTYPE html>&#10;<html>&#10;<head>&#10;    <title>My Website</title>&#10;</head>&#10;<body>&#10;    <h1>Hello World!</h1>&#10;</body>&#10;</html>" required></textarea>
                    </div>
                    
                    <button type="submit" class="btn">Create Website</button>
                </form>
            </div>
        </div>
        
        <div class="websites-list">
            <h2 class="section-title">Your Websites (<?= count($websites) ?>)</h2>
            
            <?php if (empty($websites)): ?>
                <div class="empty-state">
                    <p>No websites uploaded yet. Upload your first website above!</p>
                </div>
            <?php else: ?>
                <?php foreach ($websites as $site): ?>
                    <div class="website-item">
                        <div class="website-info">
                            <h3><?= htmlspecialchars($site['site_name']) ?></h3>
                            <p><a href="<?= htmlspecialchars($site['site_url']) ?>" target="_blank"><?= htmlspecialchars($site['site_url']) ?></a></p>
                            <p style="margin-top: 5px;">Views: <?= $site['views'] ?> | Created: <?= date('M d, Y', strtotime($site['created_at'])) ?></p>
                        </div>
                        <div class="website-actions">
                            <a href="<?= htmlspecialchars($site['site_url']) ?>" target="_blank" class="btn btn-small">Visit</a>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this website?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="site_id" value="<?= $site['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function switchTab(tab) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            
            if (tab === 'file') {
                document.querySelector('.tab:nth-child(1)').classList.add('active');
                document.getElementById('file-tab').classList.add('active');
            } else {
                document.querySelector('.tab:nth-child(2)').classList.add('active');
                document.getElementById('code-tab').classList.add('active');
            }
        }
    </script>
</body>
</html>
