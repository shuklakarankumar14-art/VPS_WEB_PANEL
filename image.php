<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$username = getCurrentUsername();
$message = '';
$message_type = '';

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $file_id = $_POST['file_id'] ?? 0;
        $stmt = $db->prepare('SELECT stored_name FROM files WHERE id = :id AND user_id = :user_id AND file_type = :file_type');
        $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $stmt->bindValue(':file_type', 'images', SQLITE3_TEXT);
        $result = $stmt->execute();
        $file = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($file) {
            $file_path = __DIR__ . '/uploads/images/' . $file['stored_name'];
            if (file_exists($file_path)) {
                unlink($file_path);
            }
            
            $stmt = $db->prepare('DELETE FROM files WHERE id = :id');
            $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $stmt = $db->prepare('DELETE FROM image_shares WHERE file_id = :file_id');
            $stmt->bindValue(':file_id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'Image deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_POST['action']) && $_POST['action'] === 'share') {
        $file_id = $_POST['file_id'] ?? 0;
        $share_username = trim($_POST['share_username'] ?? '');
        
        if (empty($share_username)) {
            $message = 'Please enter a username to share with';
            $message_type = 'error';
        } else {
            $stmt = $db->prepare('SELECT id FROM users WHERE username = :username');
            $stmt->bindValue(':username', $share_username, SQLITE3_TEXT);
            $result = $stmt->execute();
            $share_user = $result->fetchArray(SQLITE3_ASSOC);
            
            if (!$share_user) {
                $message = 'User not found';
                $message_type = 'error';
            } elseif ($share_user['id'] == $user_id) {
                $message = 'Cannot share with yourself';
                $message_type = 'error';
            } else {
                $stmt = $db->prepare('INSERT OR IGNORE INTO image_shares (file_id, shared_with_user_id) VALUES (:file_id, :user_id)');
                $stmt->bindValue(':file_id', $file_id, SQLITE3_INTEGER);
                $stmt->bindValue(':user_id', $share_user['id'], SQLITE3_INTEGER);
                $stmt->execute();
                
                $message = 'Image shared successfully with ' . htmlspecialchars($share_username) . '!';
                $message_type = 'success';
            }
        }
    } elseif (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['image_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        $allowed_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
        if (!in_array($file_ext, $allowed_ext)) {
            $message = 'Invalid file type. Allowed: JPG, PNG, GIF, WebP, BMP';
            $message_type = 'error';
        } elseif ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/images';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.' . $file_ext;
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=images';
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'images', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                klog('upload', (getCurrentUsername() ?? '?') . ' → ' . $stored_name);
                $stmt->execute();
                
                $message = 'Image uploaded successfully!';
                $message_type = 'success';
            } else {
                $message = 'Failed to upload image';
                $message_type = 'error';
            }
        }
    }
}

// Get all user images with share info
$stmt = $db->prepare('
    SELECT f.*, 
           COUNT(DISTINCT s.shared_with_user_id) as share_count,
           GROUP_CONCAT(u.username, ", ") as shared_with_users
    FROM files f
    LEFT JOIN image_shares s ON f.id = s.file_id
    LEFT JOIN users u ON s.shared_with_user_id = u.id
    WHERE f.user_id = :user_id AND f.file_type = :file_type
    GROUP BY f.id
    ORDER BY f.created_at DESC
');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$stmt->bindValue(':file_type', 'images', SQLITE3_TEXT);
$result = $stmt->execute();
$all_images = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $all_images[] = $row;
}

// Get all users for sharing dropdown
$stmt = $db->prepare('SELECT id, username FROM users WHERE id != :user_id ORDER BY username');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$all_users = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $all_users[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Image Sharing - FileShare Pro</title>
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
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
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
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 500;
        }
        
        .form-group input[type="file"] {
            width: 100%;
            padding: 12px;
            border: 2px dashed #e0e0e0;
            border-radius: 8px;
            font-size: 14px;
        }
        
        .btn {
            padding: 12px 30px;
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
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
            box-shadow: 0 5px 15px rgba(245, 87, 108, 0.4);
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
        
        .images-grid {
            background: white;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        
        .gallery {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 20px;
        }
        
        .image-card {
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            overflow: hidden;
            transition: transform 0.3s;
        }
        
        .image-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .image-preview {
            width: 100%;
            height: 200px;
            object-fit: cover;
            background: #f0f0f0;
        }
        
        .image-info {
            padding: 15px;
        }
        
        .image-name {
            font-weight: 600;
            color: #333;
            margin-bottom: 8px;
            word-break: break-word;
            font-size: 14px;
        }
        
        .image-meta {
            font-size: 12px;
            color: #666;
            margin-bottom: 8px;
        }
        
        .share-info {
            background: #f8f9fa;
            padding: 8px;
            border-radius: 4px;
            margin-bottom: 10px;
            font-size: 12px;
        }
        
        .share-info strong {
            color: #f5576c;
        }
        
        .image-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        
        .share-form {
            display: flex;
            gap: 5px;
            margin-bottom: 10px;
        }
        
        .share-form select {
            flex: 1;
            padding: 6px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 12px;
        }
        
        .share-form button {
            padding: 6px 12px;
            background: #28a745;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 12px;
        }
        
        .share-form button:hover {
            background: #218838;
        }
        
        .empty-state {
            text-align: center;
            padding: 40px;
            color: #999;
        }
        
        @media (max-width: 768px) {
            .navbar {
                flex-direction: column;
                gap: 10px;
                text-align: center;
            }
            
            .gallery {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>🖼️ Image Sharing</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Image</h2>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label>Select Image (JPG, PNG, GIF, WebP)</label>
                    <input type="file" name="image_file" id="imageInput" accept="image/*" required>
                    <small style="color: #666;">Maximum file size: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div id="imageProgressContainer" style="display: none; margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 10px;">
                        <span id="imageFileName"></span>
                        <span id="imageUploadStatus"></span>
                    </div>
                    <div style="background: #e0e0e0; border-radius: 5px; height: 20px; overflow: hidden;">
                        <div id="imageProgressBar" style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%); height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 10px; font-weight: 600;">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="imageSubmitBtn">Upload Image</button>
                    <button type="button" class="btn" id="imageCancelBtn" style="display: none; background: #999;" onclick="cancelImageUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="images-grid">
            <h2 class="section-title">Your Images (<?= count($all_images) ?>)</h2>
            
            <?php if (empty($all_images)): ?>
                <div class="empty-state">
                    <p>📷 No images uploaded yet. Upload your first image to get started!</p>
                </div>
            <?php else: ?>
                <div class="gallery">
                    <?php foreach ($all_images as $image): ?>
                        <div class="image-card">
                            <img src="<?= htmlspecialchars($image['download_link']) ?>" alt="<?= htmlspecialchars($image['original_name']) ?>" class="image-preview">
                            <div class="image-info">
                                <div class="image-name"><?= htmlspecialchars($image['original_name']) ?></div>
                                <div class="image-meta">
                                    Size: <?= formatFileSize($image['file_size']) ?><br>
                                    Uploaded: <?= date('M d, Y', strtotime($image['created_at'])) ?>
                                </div>
                                
                                <?php if ($image['share_count'] > 0): ?>
                                    <div class="share-info">
                                        <strong>Shared with:</strong><br>
                                        <?= htmlspecialchars($image['shared_with_users']) ?>
                                    </div>
                                <?php endif; ?>
                                
                                <div class="share-form">
                                    <form method="POST" style="display: flex; gap: 5px; width: 100%;">
                                        <input type="hidden" name="action" value="share">
                                        <input type="hidden" name="file_id" value="<?= $image['id'] ?>">
                                        <input type="text" name="share_username" placeholder="Share with user..." required style="flex: 1; padding: 6px; border: 1px solid #ddd; border-radius: 4px; font-size: 12px;">
                                        <button type="submit" style="padding: 6px 12px; background: #28a745; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 12px;">Share</button>
                                    </form>
                                </div>
                                
                                <div class="image-actions">
                                    <button type="button" class="btn btn-small" onclick="copyImageLink(<?= $image['id'] ?>, '<?= htmlspecialchars($image['download_link']) ?>')">📋 Copy Link</button>
                                    <a href="<?= htmlspecialchars($image['download_link']) ?>" class="btn btn-small" download>Download</a>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="file_id" value="<?= $image['id'] ?>">
                                        <button type="submit" class="btn btn-small btn-danger" onclick="return confirm('Delete this image?')">Delete</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <script>
        const imageForm = document.querySelector('form');
        const imageInput = document.getElementById('imageInput');
        const imageProgressContainer = document.getElementById('imageProgressContainer');
        const imageProgressBar = document.getElementById('imageProgressBar');
        const imageFileName = document.getElementById('imageFileName');
        const imageUploadStatus = document.getElementById('imageUploadStatus');
        const imageSubmitBtn = document.getElementById('imageSubmitBtn');
        const imageCancelBtn = document.getElementById('imageCancelBtn');
        let imageXhr = null;
        
        imageInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                imageFileName.textContent = 'File: ' + file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        imageForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!imageInput.files.length) {
                alert('Please select an image');
                return;
            }
            
            const file = imageInput.files[0];
            const formData = new FormData();
            formData.append('image_file', file);
            
            imageProgressContainer.style.display = 'block';
            imageSubmitBtn.disabled = true;
            imageCancelBtn.style.display = 'inline-block';
            
            imageXhr = new XMLHttpRequest();
            
            imageXhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    imageProgressBar.style.width = percentComplete + '%';
                    imageProgressBar.textContent = Math.round(percentComplete) + '%';
                    imageUploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            imageXhr.addEventListener('load', function() {
                if (imageXhr.status === 200) {
                    imageProgressBar.style.width = '100%';
                    imageProgressBar.textContent = '100%';
                    imageUploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            imageXhr.addEventListener('error', function() {
                alert('Upload failed');
                resetImageUpload();
            });
            
            imageXhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetImageUpload();
            });
            
            function resetImageUpload() {
                imageSubmitBtn.disabled = false;
                imageCancelBtn.style.display = 'none';
                imageProgressContainer.style.display = 'none';
                imageProgressBar.style.width = '0%';
                imageProgressBar.textContent = '0%';
                imageUploadStatus.textContent = '';
            }
            
            function cancelImageUpload() {
                if (imageXhr) {
                    imageXhr.abort();
                }
            }
            
            imageXhr.open('POST', window.location.href);
            imageXhr.send(formData);
        });
        
        function formatFileSize(bytes) {
            if (bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round((bytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i];
        }
        
        function copyImageLink(id, link) {
            const textarea = document.createElement('textarea');
            textarea.value = link;
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            document.body.removeChild(textarea);
            alert('Link copied to clipboard!');
        }
    </script>
</body>
</html>
