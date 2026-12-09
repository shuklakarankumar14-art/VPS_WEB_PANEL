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
            $message = 'File renamed successfully!';
            $message_type = 'success';
        } else {
            $message = 'Failed to rename file';
            $message_type = 'error';
        }
    } elseif (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $file_id = $_POST['file_id'] ?? 0;
        $stmt = $db->prepare('SELECT stored_name, file_type FROM files WHERE id = :id AND user_id = :user_id');
        $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $file = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($file) {
            $file_path = __DIR__ . '/uploads/' . $file['file_type'] . '/' . $file['stored_name'];
            if (file_exists($file_path)) {
                unlink($file_path);
            }
            
            $stmt = $db->prepare('DELETE FROM files WHERE id = :id');
            $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'File deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['any_file']) && $_FILES['any_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['any_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/files';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.' . $file_ext;
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=files';
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'files', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                klog('upload', (getCurrentUsername() ?? '?') . ' → ' . $stored_name);
                $stmt->execute();
                
                $message = 'File uploaded successfully! <a href="javascript:copyToClipboard(\'" . htmlspecialchars($download_link) . "\')" style="color: #667eea; text-decoration: underline; cursor: pointer;">Copy Link</a>';
                $message_type = 'success';
                $_SESSION['last_download_link'] = $download_link;
            } else {
                $message = 'Failed to upload file';
                $message_type = 'error';
            }
        }
    }
}

// Get all user files
$stmt = $db->prepare('SELECT * FROM files WHERE user_id = :user_id ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$all_files = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $all_files[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>File Manager - FileShare Pro</title>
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
            background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
            color: white;
            padding: 8px 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 6px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 16px;
        }
        
        .navbar a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 5px 12px;
            border-radius: 4px;
            text-decoration: none;
            transition: background 0.3s;
            font-size: 11px;
        }
        
        .navbar a:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1000px;
            margin: 10px auto;
            padding: 0 10px;
        }
        
        .upload-section {
            background: white;
            padding: 12px;
            border-radius: 8px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
            margin-bottom: 12px;
        }
        
        .section-title {
            font-size: 14px;
            margin-bottom: 10px;
            color: #333;
        }
        
        .form-group {
            margin-bottom: 8px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 4px;
            color: #333;
            font-weight: 500;
            font-size: 11px;
        }
        
        .form-group input[type="file"] {
            width: 100%;
            padding: 6px;
            border: 2px dashed #e0e0e0;
            border-radius: 5px;
            font-size: 11px;
        }
        
        .btn {
            padding: 6px 16px;
            background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(67, 233, 123, 0.4);
        }
        
        .alert {
            padding: 8px 10px;
            border-radius: 5px;
            margin-bottom: 10px;
            font-size: 11px;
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
        
        .files-list {
            background: white;
            padding: 12px;
            border-radius: 8px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
        }
        
        .filter-tabs {
            display: flex;
            gap: 6px;
            margin-bottom: 10px;
            flex-wrap: wrap;
        }
        
        .filter-tab {
            padding: 5px 10px;
            background: #f0f0f0;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 10px;
            transition: all 0.3s;
        }
        
        .filter-tab.active {
            background: #43e97b;
            color: white;
        }
        
        .file-item {
            padding: 10px;
            border: 1px solid #e0e0e0;
            border-radius: 6px;
            margin-bottom: 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .file-info h3 {
            color: #333;
            margin-bottom: 4px;
            font-size: 12px;
        }
        
        .file-info p {
            color: #666;
            font-size: 10px;
            margin-bottom: 3px;
        }
        
        .file-info .link-box {
            background: #f8f9fa;
            padding: 6px;
            border-radius: 4px;
            margin-top: 6px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        
        .file-info .link-box input {
            flex: 1;
            border: none;
            background: transparent;
            font-size: 9px;
            color: #667eea;
        }
        
        .file-info .link-box button {
            padding: 4px 8px;
            background: #667eea;
            font-size: 9px;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 12px;
        }
        
        .file-actions {
            display: flex;
            gap: 6px;
        }
        
        .btn-small {
            padding: 4px 10px;
            font-size: 10px;
        }
        
        .btn-danger {
            background: #dc3545;
        }
        
        .btn-danger:hover {
            background: #c82333;
        }
        
        .empty-state {
            text-align: center;
            padding: 20px;
            color: #999;
            font-size: 11px;
        }
        
        .badge {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 9px;
            font-weight: 600;
            margin-right: 4px;
        }
        
        .badge-audio {
            background: #f093fb;
            color: white;
        }
        
        .badge-video {
            background: #4facfe;
            color: white;
        }
        
        .badge-files {
            background: #43e97b;
            color: white;
        }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>📄 File Manager</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Any File</h2>
            <form method="POST" enctype="multipart/form-data" id="uploadForm">
                <div class="form-group">
                    <label>Select File (PDF, DOC, ZIP, Images, etc.)</label>
                    <input type="file" name="any_file" id="fileInput" required>
                    <small style="color: #666;">Maximum file size: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div id="progressContainer" style="display: none; margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 10px;">
                        <span id="fileName"></span>
                        <span id="uploadStatus"></span>
                    </div>
                    <div style="background: #e0e0e0; border-radius: 5px; height: 20px; overflow: hidden;">
                        <div id="progressBar" style="background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%); height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 10px; font-weight: 600;">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="submitBtn">Upload File</button>
                    <button type="button" class="btn" id="cancelBtn" style="display: none; background: #999;" onclick="cancelUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="files-list">
            <h2 class="section-title">All Your Files (<?= count($all_files) ?>)</h2>
            
            <div class="filter-tabs">
                <button class="filter-tab active" onclick="filterFiles('all')">All Files</button>
                <button class="filter-tab" onclick="filterFiles('audio')">🎵 Audio</button>
                <button class="filter-tab" onclick="filterFiles('video')">🎬 Video</button>
                <button class="filter-tab" onclick="filterFiles('files')">📄 Documents</button>
            </div>
            
            <?php if (empty($all_files)): ?>
                <div class="empty-state">
                    <p>No files uploaded yet. Upload your first file above!</p>
                </div>
            <?php else: ?>
                <?php foreach ($all_files as $file): ?>
                    <div class="file-item" data-type="<?= $file['file_type'] ?>">
                        <div class="file-info">
                            <h3>
                                <span class="badge badge-<?= $file['file_type'] ?>"><?= strtoupper($file['file_type']) ?></span>
                                <span id="name-<?= $file['id'] ?>"><?= htmlspecialchars($file['original_name']) ?></span>
                                <button type="button" class="btn-rename" onclick="toggleRename(<?= $file['id'] ?>)" style="padding: 2px 8px; font-size: 12px; margin-left: 10px;">✏️ Rename</button>
                            </h3>
                            <div id="rename-form-<?= $file['id'] ?>" style="display: none; margin-bottom: 10px;">
                                <form method="POST" style="display: flex; gap: 5px;">
                                    <input type="hidden" name="action" value="rename">
                                    <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                    <input type="text" name="new_name" value="<?= htmlspecialchars($file['original_name']) ?>" required style="flex: 1; padding: 6px; border: 1px solid #ddd; border-radius: 4px;">
                                    <button type="submit" style="padding: 6px 12px; background: #28a745; color: white; border: none; border-radius: 4px; cursor: pointer;">Save</button>
                                    <button type="button" onclick="toggleRename(<?= $file['id'] ?>)" style="padding: 6px 12px; background: #999; color: white; border: none; border-radius: 4px; cursor: pointer;">Cancel</button>
                                </form>
                            </div>
                            <p>Size: <?= formatFileSize($file['file_size']) ?> | Downloads: <?= $file['downloads'] ?> | Uploaded: <?= date('M d, Y', strtotime($file['created_at'])) ?></p>
                            <p style="font-size: 12px; color: #999;">Real filename: <?= htmlspecialchars($file['stored_name']) ?></p>
                            <div class="link-box">
                                <input type="text" value="<?= htmlspecialchars($file['download_link']) ?>" readonly id="link-<?= $file['id'] ?>">
                                <button onclick="copyLink(<?= $file['id'] ?>)">Copy</button>
                            </div>
                        </div>
                        <div class="file-actions">
                            <a href="<?= htmlspecialchars($file['download_link']) ?>" class="btn btn-small">Download</a>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this file?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        const uploadForm = document.getElementById('uploadForm');
        const fileInput = document.getElementById('fileInput');
        const progressContainer = document.getElementById('progressContainer');
        const progressBar = document.getElementById('progressBar');
        const fileName = document.getElementById('fileName');
        const uploadStatus = document.getElementById('uploadStatus');
        const submitBtn = document.getElementById('submitBtn');
        const cancelBtn = document.getElementById('cancelBtn');
        let xhr = null;
        
        fileInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                fileName.textContent = 'File: ' + file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        uploadForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!fileInput.files.length) {
                alert('Please select a file');
                return;
            }
            
            const file = fileInput.files[0];
            const formData = new FormData();
            formData.append('any_file', file);
            
            progressContainer.style.display = 'block';
            submitBtn.disabled = true;
            cancelBtn.style.display = 'inline-block';
            
            xhr = new XMLHttpRequest();
            
            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    progressBar.style.width = percentComplete + '%';
                    progressBar.textContent = Math.round(percentComplete) + '%';
                    uploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            xhr.addEventListener('load', function() {
                if (xhr.status === 200) {
                    progressBar.style.width = '100%';
                    progressBar.textContent = '100%';
                    uploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            xhr.addEventListener('error', function() {
                alert('Upload failed');
                resetUpload();
            });
            
            xhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetUpload();
            });
            
            function resetUpload() {
                submitBtn.disabled = false;
                cancelBtn.style.display = 'none';
                progressContainer.style.display = 'none';
                progressBar.style.width = '0%';
                progressBar.textContent = '0%';
                uploadStatus.textContent = '';
            }
            
            function cancelUpload() {
                if (xhr) {
                    xhr.abort();
                }
            }
            
            xhr.open('POST', window.location.href);
            xhr.send(formData);
        });
        
        function formatFileSize(bytes) {
            if (bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round((bytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i];
        }
        
        function copyToClipboard(text) {
            const textarea = document.createElement('textarea');
            textarea.value = text;
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            document.body.removeChild(textarea);
            alert('Download link copied to clipboard!');
        }
        
        function toggleRename(id) {
            const form = document.getElementById('rename-form-' + id);
            if (form.style.display === 'none') {
                form.style.display = 'block';
                form.querySelector('input[name="new_name"]').focus();
            } else {
                form.style.display = 'none';
            }
        }
        
        function copyLink(id) {
            const input = document.getElementById('link-' + id);
            input.select();
            document.execCommand('copy');
            alert('Link copied to clipboard!');
        }
        
        function filterFiles(type) {
            const items = document.querySelectorAll('.file-item');
            const tabs = document.querySelectorAll('.filter-tab');
            
            tabs.forEach(tab => tab.classList.remove('active'));
            event.target.classList.add('active');
            
            items.forEach(item => {
                if (type === 'all' || item.dataset.type === type) {
                    item.style.display = 'flex';
                } else {
                    item.style.display = 'none';
                }
            });
        }
    </script>
</body>
</html>
