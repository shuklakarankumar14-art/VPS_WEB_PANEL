<?php
require_once 'config.php';
startSecureSession();

klog('login', (getCurrentUsername() ?: 'user') . ' logout');

// Admin star-session bhi hata do
kg_admin_revoke();

// Clear session
session_unset();
session_destroy();

// Clear remember me cookie
if (isset($_COOKIE['remember_token'])) {
    setcookie('remember_token', '', time() - 3600, '/');
}

header('Location: login.php');
exit;
?>
