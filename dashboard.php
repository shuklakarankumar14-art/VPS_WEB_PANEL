<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$username = getCurrentUsername();

// Get user statistics
$stmt = $db->prepare('SELECT COUNT(*) as count FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_files = $result->fetchArray(SQLITE3_ASSOC)['count'];

$stmt = $db->prepare('SELECT COUNT(*) as count FROM websites WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_websites = $result->fetchArray(SQLITE3_ASSOC)['count'];

$stmt = $db->prepare('SELECT SUM(file_size) as total FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_storage = $result->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

$stmt = $db->prepare('SELECT SUM(downloads) as total FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_downloads = $result->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

// Get total users count
$stmt = $db->prepare('SELECT COUNT(*) as count FROM users');
$result = $stmt->execute();
$total_users = $result->fetchArray(SQLITE3_ASSOC)['count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - FileShare Pro</title>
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
            padding: 10px 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 18px;
        }
        
        .navbar .user-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .navbar .username {
            font-weight: 500;
            font-size: 12px;
        }
        
        .navbar .logout-btn {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 5px 12px;
            border-radius: 4px;
            text-decoration: none;
            transition: background 0.3s;
            font-size: 11px;
        }
        
        .navbar .logout-btn:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1100px;
            margin: 12px auto;
            padding: 0 12px;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 10px;
            margin-bottom: 15px;
        }
        
        .stat-card {
            background: white;
            padding: 8px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            transition: transform 0.3s;
        }
        
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.12);
        }
        
        .stat-card .icon {
            font-size: 20px;
            margin-bottom: 4px;
        }
        
        .stat-card .value {
            font-size: 18px;
            font-weight: bold;
            color: #667eea;
            margin-bottom: 4px;
        }
        
        .stat-card .label {
            color: #666;
            font-size: 10px;
        }
        
        .stat-card.highlight {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .stat-card.highlight .value {
            color: white;
        }
        
        .stat-card.highlight .label {
            color: rgba(255,255,255,0.9);
        }
        
        .tools-section {
            margin-bottom: 12px;
        }
        
        .section-title {
            font-size: 14px;
            margin-bottom: 10px;
            color: #333;
        }
        
        .tools-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
        }
        
        .tool-card {
            background: white;
            border-radius: 8px;
            padding: 10px;
            text-align: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            transition: all 0.3s;
            cursor: pointer;
            text-decoration: none;
            color: inherit;
            display: block;
        }
        
        .tool-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.15);
        }
        
        .tool-card .tool-icon {
            font-size: 28px;
            margin-bottom: 6px;
        }
        
        .tool-card h3 {
            font-size: 12px;
            margin-bottom: 4px;
            color: #333;
        }
        
        .tool-card p {
            color: #666;
            font-size: 10px;
            line-height: 1.5;
        }
        
        .tool-card.website {
            border-top: 3px solid #667eea;
        }
        
        .tool-card.image {
            border-top: 3px solid #f5576c;
        }
        
        .tool-card.audio {
            border-top: 3px solid #f093fb;
        }
        
        .tool-card.video {
            border-top: 3px solid #4facfe;
        }
        
        .tool-card.files {
            border-top: 3px solid #43e97b;
        }
        
        .tool-card.share {
            border-top: 3px solid #4facfe;
        }
        
        .tool-card.apk {
            border-top: 3px solid #fa709a;
        }
        
        @media (max-width: 768px) {
            .navbar {
                flex-direction: column;
                gap: 10px;
                text-align: center;
            }
            
            .tools-grid {
                grid-template-columns: 1fr;
            }
            
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
    </style>
</head>
<body>
    <div class="navbar">
        <h1>🚀 FileShare Pro</h1>
        <div class="user-info">
            <span class="username">👤 <?= htmlspecialchars($username) ?></span>
            <?php if (isAdmin()): ?><a href="admin.php" class="logout-btn">Admin Panel</a><?php endif; ?>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>
    
    <div class="container">
        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card highlight">
                <div class="icon">👥</div>
                <div class="value"><?= $total_users ?></div>
                <div class="label">Total Users</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">📁</div>
                <div class="value"><?= $total_files ?></div>
                <div class="label">Your Files</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">🌐</div>
                <div class="value"><?= $total_websites ?></div>
                <div class="label">Your Websites</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">💾</div>
                <div class="value"><?= formatFileSize($total_storage) ?></div>
                <div class="label">Storage Used</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">⬇️</div>
                <div class="value"><?= $total_downloads ?></div>
                <div class="label">Downloads</div>
            </div>
        </div>
        
        <!-- Tools Section -->
        <div class="tools-section">
            <h2 class="section-title">📦 Your Tools</h2>
            <div class="tools-grid">
                <a href="website.php" class="tool-card website">
                    <div class="tool-icon">🌐</div>
                    <h3>Website Hosting</h3>
                    <p>Upload HTML, CSS, JS, PHP files or ZIP packages</p>
                </a>
                
                <a href="botdeck.php" class="tool-card website" style="border-top-color:#2aabee">
                    <div class="tool-icon">🤖</div>
                    <h3>Telegram Bot Hosting</h3>
                    <p>Deploy your Telegram bot — live logs, start/stop/restart, token &amp; admin ID</p>
                </a>
                
                <a href="image.php" class="tool-card image">
                    <div class="tool-icon">🖼️</div>
                    <h3>Image Sharing</h3>
                    <p>Upload images and share with other users</p>
                </a>
                
                <a href="audio.php" class="tool-card audio">
                    <div class="tool-icon">🎵</div>
                    <h3>Audio Sharing</h3>
                    <p>Upload audio files and get shareable links</p>
                </a>
                
                <a href="video.php" class="tool-card video">
                    <div class="tool-icon">🎬</div>
                    <h3>Video Sharing</h3>
                    <p>Upload videos with direct download links</p>
                </a>
                
                <a href="files.php" class="tool-card files">
                    <div class="tool-icon">📄</div>
                    <h3>File Manager</h3>
                    <p>Upload any file type and manage content</p>
                </a>
                
                <a href="share.php" class="tool-card share">
                    <div class="tool-icon">📤</div>
                    <h3>File Sharing</h3>
                    <p>Share files with other users</p>
                </a>
                
                <a href="apk.php" class="tool-card apk">
                    <div class="tool-icon">📱</div>
                    <h3>APK Sharing</h3>
                    <p>Upload and share APK files</p>
                </a>
            </div>
        </div>
    </div>
</body>
</html>
