<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'rename') {
        $file_id = $_POST['file_id'] ?? 0;
        $new_name = trim($_POST['new_name'] ?? '');
        
        if (renameFile($file_id, $user_id, $new_name)) {
            $message = 'APK renamed successfully!';
            $message_type = 'success';
        } else {
            $message = 'Failed to rename APK';
            $message_type = 'error';
        }
    } elseif (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $file_id = $_POST['file_id'] ?? 0;
        $stmt = $db->prepare('SELECT stored_name FROM files WHERE id = :id AND user_id = :user_id AND file_type = :file_type');
        $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $stmt->bindValue(':file_type', 'apk', SQLITE3_TEXT);
        $result = $stmt->execute();
        $file = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($file) {
            $file_path = __DIR__ . '/uploads/apk/' . $file['stored_name'];
            if (file_exists($file_path)) {
                unlink($file_path);
            }
            
            $stmt = $db->prepare('DELETE FROM files WHERE id = :id');
            $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'APK deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['apk_file']) && $_FILES['apk_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['apk_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($file_ext !== 'apk') {
            $message = 'Invalid file type. Only APK files are allowed.';
            $message_type = 'error';
        } elseif ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/apk';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.apk';
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=apk';
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'apk', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                klog('upload', (getCurrentUsername() ?? '?') . ' → ' . $stored_name);
                $stmt->execute();
                
                $message = 'APK uploaded successfully! <button onclick="copyLink(\'' . htmlspecialchars($download_link) . '\')" style="background: #667eea; color: white; border: none; padding: 4px 12px; border-radius: 4px; cursor: pointer; font-size: 12px;">📋 Copy Link</button>';
                $message_type = 'success';
            } else {
                $message = 'Failed to upload APK';
                $message_type = 'error';
            }
        }
    }
}

// Get all user APKs
$stmt = $db->prepare('SELECT * FROM files WHERE user_id = :user_id AND file_type = :file_type ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$stmt->bindValue(':file_type', 'apk', SQLITE3_TEXT);
$result = $stmt->execute();
$all_apks = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $all_apks[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>APK Sharing - FileShare Pro</title>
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
            background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
            color: white;
            padding: 12px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 20px;
        }
        
        .navbar a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 6px 15px;
            border-radius: 5px;
            text-decoration: none;
            font-size: 12px;
            transition: background 0.3s;
        }
        
        .navbar a:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1000px;
            margin: 15px auto;
            padding: 0 15px;
        }
        
        .upload-section {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            margin-bottom: 20px;
        }
        
        .section-title {
            font-size: 18px;
            margin-bottom: 15px;
            color: #333;
        }
        
        .form-group {
            margin-bottom: 12px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
            font-weight: 500;
            font-size: 13px;
        }
        
        .form-group input[type="file"] {
            width: 100%;
            padding: 8px;
            border: 2px dashed #e0e0e0;
            border-radius: 6px;
            font-size: 12px;
        }
        
        .btn {
            padding: 8px 20px;
            background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(250, 112, 154, 0.3);
        }
        
        .alert {
            padding: 10px 12px;
            border-radius: 6px;
            margin-bottom: 15px;
            font-size: 12px;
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
        
        .apks-list {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }
        
        .apk-item {
            padding: 15px;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            margin-bottom: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .apk-info h3 {
            color: #333;
            margin-bottom: 5px;
            font-size: 14px;
        }
        
        .apk-info p {
            color: #666;
            font-size: 12px;
            margin-bottom: 3px;
        }
        
        .apk-info .link-box {
            background: #f8f9fa;
            padding: 8px;
            border-radius: 4px;
            margin-top: 8px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .apk-info .link-box input {
            flex: 1;
            border: none;
            background: transparent;
            font-size: 11px;
            color: #667eea;
        }
        
        .apk-info .link-box button {
            padding: 4px 10px;
            background: #667eea;
            color: white;
            border: none;
            border-radius: 3px;
            cursor: pointer;
            font-size: 11px;
        }
        
        .apk-actions {
            display: flex;
            gap: 8px;
        }
        
        .btn-small {
            padding: 6px 12px;
            font-size: 12px;
        }
        
        .btn-danger {
            background: #dc3545;
        }
        
        .btn-danger:hover {
            background: #c82333;
        }
        
        .empty-state {
            text-align: center;
            padding: 30px;
            color: #999;
            font-size: 13px;
        }
        
        .badge {
            display: inline-block;
            padding: 3px 6px;
            border-radius: 3px;
            font-size: 11px;
            font-weight: 600;
            background: #fa709a;
            color: white;
            margin-right: 6px;
        }
        
        @media (max-width: 768px) {
            .navbar {
                flex-direction: column;
                gap: 8px;
                text-align: center;
            }
            
            .apk-item {
                flex-direction: column;
                align-items: flex-start;
            }
            
            .apk-actions {
                width: 100%;
                margin-top: 10px;
            }
        }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>📱 APK Sharing</h1>
        <a href="dashboard.php">← Back</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= $message ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload APK</h2>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label>Select APK File</label>
                    <input type="file" name="apk_file" id="apkInput" accept=".apk" required>
                    <small style="color: #666; font-size: 11px;">Max: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div id="apkProgressContainer" style="display: none; margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 10px;">
                        <span id="apkFileName"></span>
                        <span id="apkUploadStatus"></span>
                    </div>
                    <div style="background: #e0e0e0; border-radius: 5px; height: 20px; overflow: hidden;">
                        <div id="apkProgressBar" style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%); height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 10px; font-weight: 600;">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="apkSubmitBtn">Upload APK</button>
                    <button type="button" class="btn" id="apkCancelBtn" style="display: none; background: #999;" onclick="cancelApkUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="apks-list">
            <h2 class="section-title">Your APKs (<?= count($all_apks) ?>)</h2>
            
            <?php if (empty($all_apks)): ?>
                <div class="empty-state">
                    📱 No APKs uploaded yet.
                </div>
            <?php else: ?>
                <?php foreach ($all_apks as $apk): ?>
                    <div class="apk-item">
                        <div class="apk-info">
                            <h3>
                                <span class="badge">APK</span>
                                <?= htmlspecialchars($apk['original_name']) ?>
                                <button type="button" onclick="toggleRename(<?= $apk['id'] ?>)" style="background: none; border: none; color: #667eea; cursor: pointer; font-size: 12px; margin-left: 8px;">✏️</button>
                            </h3>
                            <div id="rename-form-<?= $apk['id'] ?>" style="display: none; margin-bottom: 8px;">
                                <form method="POST" style="display: flex; gap: 4px;">
                                    <input type="hidden" name="action" value="rename">
                                    <input type="hidden" name="file_id" value="<?= $apk['id'] ?>">
                                    <input type="text" name="new_name" value="<?= htmlspecialchars($apk['original_name']) ?>" required style="flex: 1; padding: 4px; border: 1px solid #ddd; border-radius: 3px; font-size: 11px;">
                                    <button type="submit" style="padding: 4px 8px; background: #28a745; color: white; border: none; border-radius: 3px; cursor: pointer; font-size: 11px;">Save</button>
                                </form>
                            </div>
                            <p>Size: <?= formatFileSize($apk['file_size']) ?> | Downloads: <?= $apk['downloads'] ?> | <?= date('M d, Y', strtotime($apk['created_at'])) ?></p>
                            <p style="font-size: 11px; color: #999;">Real: <?= htmlspecialchars($apk['stored_name']) ?></p>
                            <div class="link-box">
                                <input type="text" value="<?= htmlspecialchars($apk['download_link']) ?>" readonly id="link-<?= $apk['id'] ?>">
                                <button onclick="copyLink(<?= $apk['id'] ?>)">Copy</button>
                            </div>
                        </div>
                        <div class="apk-actions">
                            <a href="<?= htmlspecialchars($apk['download_link']) ?>" class="btn btn-small" download>Download</a>
                            <form method="POST" style="display: inline;">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="file_id" value="<?= $apk['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger" onclick="return confirm('Delete?')">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        const apkForm = document.querySelector('form');
        const apkInput = document.getElementById('apkInput');
        const apkProgressContainer = document.getElementById('apkProgressContainer');
        const apkProgressBar = document.getElementById('apkProgressBar');
        const apkFileName = document.getElementById('apkFileName');
        const apkUploadStatus = document.getElementById('apkUploadStatus');
        const apkSubmitBtn = document.getElementById('apkSubmitBtn');
        const apkCancelBtn = document.getElementById('apkCancelBtn');
        let apkXhr = null;
        
        apkInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                apkFileName.textContent = 'File: ' + file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        apkForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!apkInput.files.length) {
                alert('Please select an APK file');
                return;
            }
            
            const file = apkInput.files[0];
            const formData = new FormData();
            formData.append('apk_file', file);
            
            apkProgressContainer.style.display = 'block';
            apkSubmitBtn.disabled = true;
            apkCancelBtn.style.display = 'inline-block';
            
            apkXhr = new XMLHttpRequest();
            
            apkXhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    apkProgressBar.style.width = percentComplete + '%';
                    apkProgressBar.textContent = Math.round(percentComplete) + '%';
                    apkUploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            apkXhr.addEventListener('load', function() {
                if (apkXhr.status === 200) {
                    apkProgressBar.style.width = '100%';
                    apkProgressBar.textContent = '100%';
                    apkUploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            apkXhr.addEventListener('error', function() {
                alert('Upload failed');
                resetApkUpload();
            });
            
            apkXhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetApkUpload();
            });
            
            function resetApkUpload() {
                apkSubmitBtn.disabled = false;
                apkCancelBtn.style.display = 'none';
                apkProgressContainer.style.display = 'none';
                apkProgressBar.style.width = '0%';
                apkProgressBar.textContent = '0%';
                apkUploadStatus.textContent = '';
            }
            
            function cancelApkUpload() {
                if (apkXhr) {
                    apkXhr.abort();
                }
            }
            
            apkXhr.open('POST', window.location.href);
            apkXhr.send(formData);
        });
        
        function formatFileSize(bytes) {
            if (bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round((bytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i];
        }
        
        function copyLink(id) {
            const input = document.getElementById('link-' + id);
            input.select();
            document.execCommand('copy');
            alert('Link copied!');
        }
        
        function toggleRename(id) {
            const form = document.getElementById('rename-form-' + id);
            form.style.display = form.style.display === 'none' ? 'block' : 'none';
        }
    </script>
</body>
</html>
