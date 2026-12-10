<?php
/**
 * KeyGate — एक ही PHP फाइल में:
 *  1) Key-Gate वेबसाइट (Key डालो → साइट खुले)
 *  2) Telegram Bot (Admin बॉट से Key बनाए, रिपोर्ट देखे, Admin जोड़े/हटाए)
 *  3) Web Admin Panel (?panel) + Reports
 *
 * Admin: Key पेज पर साइड के ★★★ को 2 बार टैप → Admin पासवर्ड | /keygate.php?panel
 * Railway Variables:  ADMIN_PASSWORD (panel लॉगिन) · BOT_TOKEN · TG_ADMIN_ID (मालिक की Telegram ID)
 * (BOT_TOKEN / TG_ADMIN_ID चाहें तो Panel → Settings से भी डाल सकते हैं)
 *
 * दूसरे पेज को Key से लॉक करना हो तो उस पेज की पहली लाइन में:
 *      require __DIR__.'/keygate.php'; keygate_guard();
 */
date_default_timezone_set(getenv('TZ_NAME') ?: 'Asia/Kolkata');
define('KG_DB', getenv('KEYGATE_DB') ?: ((getenv('DB_FILE') ? dirname(getenv('DB_FILE')) : __DIR__) . '/keygate.db'));
define('KG_MAIN', realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__);
const EM = ['unused' => '🆕', 'active' => '✅', 'expired' => '⌛', 'revoked' => '🚫'];

/* ---------- helpers ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function db() {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite:' . KG_DB);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $p->exec('PRAGMA busy_timeout=5000');
    $p->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY,v TEXT);
    CREATE TABLE IF NOT EXISTS admins(tg_id INTEGER PRIMARY KEY,name TEXT,added_by INTEGER,created_at INTEGER);
    CREATE TABLE IF NOT EXISTS tg_users(tg_id INTEGER PRIMARY KEY,name TEXT,username TEXT,first_seen INTEGER,last_seen INTEGER);
    CREATE TABLE IF NOT EXISTS keys(id INTEGER PRIMARY KEY AUTOINCREMENT,code TEXT UNIQUE,duration INTEGER,price REAL DEFAULT 0,max_dev INTEGER DEFAULT 1,note TEXT,created_by INTEGER DEFAULT 0,created_at INTEGER,activated_at INTEGER,expires_at INTEGER,revoked INTEGER DEFAULT 0);
    CREATE TABLE IF NOT EXISTS sessions(id INTEGER PRIMARY KEY AUTOINCREMENT,key_id INTEGER,token TEXT UNIQUE,ip TEXT,ua TEXT,first_at INTEGER,last_at INTEGER);
    CREATE TABLE IF NOT EXISTS state(chat INTEGER PRIMARY KEY,step TEXT,data TEXT);
    CREATE TABLE IF NOT EXISTS attempts(ip TEXT,t INTEGER);
    CREATE TABLE IF NOT EXISTS plans(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,dur INTEGER,price REAL DEFAULT 0,dev INTEGER DEFAULT 1);
    CREATE TABLE IF NOT EXISTS orders(id INTEGER PRIMARY KEY AUTOINCREMENT,code TEXT UNIQUE,plan_id INTEGER,name TEXT,contact TEXT,tg_id INTEGER DEFAULT 0,ref TEXT,status TEXT DEFAULT 'pending',key_code TEXT,created_at INTEGER);
    CREATE TABLE IF NOT EXISTS logs(id INTEGER PRIMARY KEY AUTOINCREMENT,t INTEGER,who TEXT,act TEXT);");
    return $p;
}
function q($sql, $a = []) { $s = db()->prepare($sql); $s->execute($a); return $s; }
function one($sql, $a = []) { return q($sql, $a)->fetch() ?: null; }
function all($sql, $a = []) { return q($sql, $a)->fetchAll(); }
function val($sql, $a = []) { $r = q($sql, $a)->fetchColumn(); return $r === false || $r === null ? 0 : $r; }
function cfg($k, $env = '', $def = '') {
    $r = one('SELECT v FROM settings WHERE k=?', [$k]);
    if ($r && $r['v'] !== '') return $r['v'];
    $e = $env ? getenv($env) : false;
    return ($e !== false && $e !== '') ? $e : $def;
}
function setcfg($k, $v) { q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]); }
function kg_boot() { db(); if (!cfg('hook_secret')) setcfg('hook_secret', bin2hex(random_bytes(16))); }
function ip() { return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '')[0]); }
function https() { return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'); }
function base() { return (https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $_SERVER['SCRIPT_NAME']; }
function ts($t) { return $t ? date('d M Y, h:i A', $t) : '—'; }
function money($x) { return rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.') ?: '0'; }
function cur() { return cfg('currency', '', '₹'); }
function parse_dur($s) {
    $s = strtolower(trim($s));
    if (in_array($s, ['life', 'lifetime', 'forever', '0'], true)) return 0;
    if (!preg_match('/^(\d+)\s*(min|m|hr|h|d|w|mo|y)$/', $s, $m)) return null;
    $u = ['m' => 60, 'min' => 60, 'h' => 3600, 'hr' => 3600, 'd' => 86400, 'w' => 604800, 'mo' => 2592000, 'y' => 31536000];
    $v = (int)$m[1] * $u[$m[2]];
    return $v > 0 ? $v : null;
}
function fmt_dur($s) {
    if (!$s) return 'Lifetime ♾️';
    $d = intdiv($s, 86400); $hh = intdiv($s % 86400, 3600); $mm = intdiv($s % 3600, 60);
    return trim(($d ? "$d दिन " : '') . ($hh ? "$hh घंटे " : '') . ($mm ? "$mm मिनट" : '')) ?: '1 मिनट से कम';
}
function left($e) { if (!$e) return '♾️'; $r = $e - time(); return $r <= 0 ? 'ख़त्म' : fmt_dur($r); }

function klog($who, $act) { error_log('[KeyGate] ' . $who . ' | ' . $act); try { q('INSERT INTO logs(t,who,act) VALUES(?,?,?)', [time(), $who, mb_substr($act, 0, 200)]); } catch (Throwable $e) {} }
function pw_ok($env, $in) { $hh = cfg('pw_hash'); return $hh ? password_verify((string)$in, $hh) : ($env && hash_equals($env, (string)$in)); }

/* ---------- admin access / bot setup / site activity ---------- */
function env_pw() { return getenv('KEYGATE_PASSWORD') ?: getenv('ADMIN_PASSWORD'); }
function admin_tok() { return hash_hmac('sha256', 'site-admin', cfg('hook_secret') . (cfg('pw_hash') ?: env_pw())); }
function set_admin_cookie() { setcookie('kg_a', admin_tok(), ['expires' => time() + 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => https()]); }
function is_site_admin() { return !empty($_COOKIE['kg_a']) && hash_equals(admin_tok(), (string)$_COOKIE['kg_a']); }
function tg_link($x) {
    $x = trim($x);
    if (preg_match('~^https?://~i', $x)) return $x;
    if (preg_match('/^-?\d+$/', $x)) return 'tg://user?id=' . $x;
    return 'https://t.me/' . ltrim($x, '@');
}
function owner_say($t, $kb = null) {
    $ow = cfg('owner_id', 'TG_ADMIN_ID');
    if ($ow && cfg('bot_token', 'BOT_TOKEN')) { try { say($ow, $t, $kb); } catch (Throwable $e) {} }
}
function set_webhook() {
    $r = tg('setWebhook', ['url' => base() . '?hook=1', 'secret_token' => cfg('hook_secret'), 'allowed_updates' => ['message', 'callback_query']]);
    $me = tg('getMe');
    if (!empty($me['result']['username'])) setcfg('bot_user', $me['result']['username']);
    if (!empty($r['ok'])) setcfg('hook_for', sha1(cfg('bot_token', 'BOT_TOKEN') . '|' . base()));
    return [$r, $me];
}
function auto_webhook() {
    $t = cfg('bot_token', 'BOT_TOKEN');
    if (!$t || cfg('hook_for') === sha1($t . '|' . base())) return;
    if (time() - (int)cfg('hook_try') < 60) return;
    setcfg('hook_try', (string)time());
    set_webhook();
}
function fs_db() {
    $f = getenv('DB_FILE') ?: __DIR__ . '/database.db';
    if (!is_file($f)) return null;
    try {
        $p = new PDO('sqlite:' . $f);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $p->exec('PRAGMA busy_timeout=3000');
        return $p;
    } catch (Throwable $e) { return null; }
}
function fs_tick() {
    try {
        if (!cfg('bot_token', 'BOT_TOKEN') || !cfg('owner_id', 'TG_ADMIN_ID')) return;
        if (time() - (int)cfg('tick_at') < 8) return;
        setcfg('tick_at', (string)time());
        $f = fs_db(); if (!$f) return;
        $sz = fn($n) => $n >= 1048576 ? round($n / 1048576, 1) . ' MB' : round($n / 1024) . ' KB';
        // नए यूज़र
        $mx = (int)$f->query('SELECT COALESCE(MAX(id),0) FROM users')->fetchColumn(); $last = cfg('seen_u');
        if ($last === '') setcfg('seen_u', (string)$mx);
        else {
            $st = $f->prepare('SELECT id,username,email FROM users WHERE id>? ORDER BY id LIMIT 10'); $st->execute([(int)$last]);
            foreach ($st->fetchAll() as $r) { owner_say("👤 <b>नया यूज़र रजिस्टर हुआ</b>\n" . h($r['username']) . "\n📧 " . h($r['email'])); setcfg('seen_u', (string)$r['id']); klog('site', 'नया यूज़र ' . $r['username']); }
        }
        // नई फाइलें
        $mx = (int)$f->query('SELECT COALESCE(MAX(id),0) FROM files')->fetchColumn(); $last = cfg('seen_f');
        if ($last === '') setcfg('seen_f', (string)$mx);
        else {
            $st = $f->prepare('SELECT f.id,f.file_type,f.original_name,f.file_size,u.username FROM files f LEFT JOIN users u ON u.id=f.user_id WHERE f.id>? ORDER BY f.id LIMIT 10'); $st->execute([(int)$last]);
            foreach ($st->fetchAll() as $r) { owner_say("📁 <b>नई फाइल अपलोड</b> (" . h($r['file_type']) . ")\n" . h($r['original_name']) . ' · ' . $sz((int)$r['file_size']) . "\n👤 " . h($r['username'])); setcfg('seen_f', (string)$r['id']); klog('site', 'फाइल ' . $r['original_name'] . ' · ' . $r['username']); }
        }
        // नई वेबसाइट होस्टिंग
        $mx = (int)$f->query('SELECT COALESCE(MAX(id),0) FROM websites')->fetchColumn(); $last = cfg('seen_s');
        if ($last === '') setcfg('seen_s', (string)$mx);
        else {
            $st = $f->prepare('SELECT w.id,w.site_name,u.username FROM websites w LEFT JOIN users u ON u.id=w.user_id WHERE w.id>? ORDER BY w.id LIMIT 10'); $st->execute([(int)$last]);
            foreach ($st->fetchAll() as $r) { owner_say("🌐 <b>नई वेबसाइट होस्ट हुई</b>\n" . h($r['site_name']) . "\n👤 " . h($r['username'])); setcfg('seen_s', (string)$r['id']); klog('site', 'वेबसाइट ' . $r['site_name'] . ' · ' . $r['username']); }
        }
        // यूज़र लॉगिन
        $ml = (string)$f->query("SELECT COALESCE(MAX(last_login),'') FROM users")->fetchColumn(); $last = cfg('seen_l');
        if ($last === '') setcfg('seen_l', $ml !== '' ? $ml : '0');
        else {
            $st = $f->prepare('SELECT username,last_login FROM users WHERE last_login>? ORDER BY last_login LIMIT 10'); $st->execute([$last]);
            foreach ($st->fetchAll() as $r) { owner_say("🔓 <b>यूज़र लॉगिन</b>\n" . h($r['username'])); setcfg('seen_l', $r['last_login']); }
        }
    } catch (Throwable $e) { error_log('[KeyGate] tick: ' . $e->getMessage()); }
}
function fs_tick_later() {
    static $reg = false; if ($reg) return; $reg = true;
    register_shutdown_function(function () {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        else { while (ob_get_level()) @ob_end_flush(); @flush(); }
        fs_tick();
    });
}
function admin_star() {
    return '<div id="st" style="position:fixed;right:8px;top:50%;transform:translateY(-50%);writing-mode:vertical-rl;font-size:20px;letter-spacing:8px;opacity:.4;cursor:pointer;user-select:none;-webkit-user-select:none;touch-action:manipulation;z-index:5">★★★</div>'
        . '<div id="ao" style="display:none;position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.75);z-index:9;align-items:center;justify-content:center"><form method="post" action="?adm=1" class="card gate" style="width:min(92vw,360px)"><div class="ic">🛡️</div><h2>Admin Login</h2><input type="password" name="pw" placeholder="Admin पासवर्ड" autocomplete="current-password" required><button class="btn" style="width:100%">🔓 खोलें</button><p class="hint"><a href="#" id="ac" style="color:#fff">✕ बंद करें</a></p></form></div>'
        . '<script>(function(){var s=document.getElementById("st"),o=document.getElementById("ao"),t=0;function op(){o.style.display="flex";var i=o.querySelector("input");setTimeout(function(){i.focus()},60)}s.addEventListener("dblclick",op);s.addEventListener("touchend",function(e){var n=Date.now();if(n-t<450){e.preventDefault();op();t=0}else{t=n}});document.getElementById("ac").addEventListener("click",function(e){e.preventDefault();o.style.display="none"})})();</script>';
}
function adm_login() {
    kg_boot();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ' . $_SERVER['SCRIPT_NAME']); exit; }
    $k = 'p:' . ip();
    if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$k, time() - 600]) >= 6) { header('Location: ?adm_err=2'); exit; }
    if (!pw_ok(env_pw(), $_POST['pw'] ?? '')) {
        q('INSERT INTO attempts VALUES(?,?)', [$k, time()]); klog('panel', 'गलत Admin पासवर्ड · ' . ip());
        header('Location: ?adm_err=1'); exit;
    }
    session_name('kg_sess'); session_start();
    session_regenerate_id(true); $_SESSION['a'] = 1; if (empty($_SESSION['c'])) $_SESSION['c'] = bin2hex(random_bytes(16));
    set_admin_cookie(); klog('panel', 'Admin login (गेट से) · ' . ip());
    header('Location: ?panel'); exit;
}
function order_notify($code) {
    $o = one('SELECT o.*,p.name pn,p.price pp FROM orders o LEFT JOIN plans p ON p.id=o.plan_id WHERE o.code=?', [$code]);
    if (!$o) return;
    owner_say("🛒 <b>नया Order</b> <code>{$o['code']}</code>\n👤 " . h($o['name']) . ($o['contact'] ? ' · ' . h($o['contact']) : '') . "\n💎 " . h($o['pn']) . ' · ' . cur() . money($o['pp']) . "\n🧾 " . h($o['ref']), [[b('✅ Approve', 'ok:' . $o['id']), b('❌ Reject', 'no:' . $o['id'])]]);
}

/* ---------- keys ---------- */
function kstat($k) {
    if ($k['revoked']) return 'revoked';
    if (!$k['activated_at']) return 'unused';
    if ($k['expires_at'] && $k['expires_at'] <= time()) return 'expired';
    return 'active';
}
function new_code() {
    $a = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $c = '';
        for ($i = 0; $i < 12; $i++) { $c .= $a[random_int(0, 31)]; if ($i % 4 == 3 && $i < 11) $c .= '-'; }
    } while (one('SELECT 1 FROM keys WHERE code=?', [$c]));
    return $c;
}
function make_keys($by, $dur, $price, $n, $dev, $note) {
    $out = [];
    db()->beginTransaction();
    for ($i = 0; $i < $n; $i++) {
        $c = new_code();
        q('INSERT INTO keys(code,duration,price,max_dev,note,created_by,created_at) VALUES(?,?,?,?,?,?,?)', [$c, $dur, $price, $dev, mb_substr($note, 0, 80), $by, time()]);
        $out[] = $c;
    }
    db()->commit();
    return $out;
}
function norm($c) {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c));
    return strlen($c) === 12 ? implode('-', str_split($c, 4)) : $c;
}
function redeem($code) {
    $ip = ip(); $now = time();
    if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$ip, $now - 600]) >= 8) return [0, 'बहुत ज़्यादा गलत कोशिशें। 10 मिनट बाद try करें।'];
    $k = one('SELECT * FROM keys WHERE code=?', [norm($code)]);
    if (!$k) { q('INSERT INTO attempts VALUES(?,?)', [$ip, $now]); klog('user', 'गलत Key कोशिश · ' . $ip); return [0, '❌ गलत Key']; }
    $s = kstat($k);
    if ($s === 'revoked') return [0, '🚫 यह Key बंद कर दी गई है'];
    if ($s === 'expired') return [0, '⌛ यह Key expire हो चुकी है'];
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200);
    $old = one('SELECT id FROM sessions WHERE key_id=? AND ip=? AND ua=?', [$k['id'], $ip, $ua]);
    $n = (int)val('SELECT COUNT(*) FROM sessions WHERE key_id=?', [$k['id']]);
    if (!$old && $n >= $k['max_dev']) return [0, '📵 इस Key की डिवाइस लिमिट (' . $k['max_dev'] . ') पूरी हो चुकी है'];
    if (!$k['activated_at']) {
        $k['expires_at'] = $k['duration'] ? $now + $k['duration'] : null;
        q('UPDATE keys SET activated_at=?,expires_at=? WHERE id=?', [$now, $k['expires_at'], $k['id']]);
    }
    $tok = bin2hex(random_bytes(24));
    if ($old) q('UPDATE sessions SET token=?,last_at=? WHERE id=?', [$tok, $now, $old['id']]);
    else {
        q('INSERT INTO sessions(key_id,token,ip,ua,first_at,last_at) VALUES(?,?,?,?,?,?)', [$k['id'], $tok, $ip, $ua, $now, $now]);
        owner_say("🔔 <b>Key इस्तेमाल हुई</b> <code>{$k['code']}</code>\n📱 Device " . ($n + 1) . "/{$k['max_dev']}\n🌍 " . ip());
        if ($k['created_by'] > 0 && !is_owner($k['created_by'])) say($k['created_by'], "🔔 <b>Key इस्तेमाल हुई</b>\n<code>{$k['code']}</code>\n📱 Device " . ($n + 1) . "/{$k['max_dev']}\n⏳ बचा समय: " . left($k['expires_at']));
    }
    klog('user', 'Key इस्तेमाल: ' . $k['code'] . ' · ' . $ip);
    setcookie('kg_t', $tok, ['expires' => $k['expires_at'] ?: $now + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => https()]);
    return [1, ''];
}
function session_ok() {
    $t = $_COOKIE['kg_t'] ?? '';
    if (!$t) return null;
    $r = one('SELECT s.id sid,s.last_at,k.* FROM sessions s JOIN keys k ON k.id=s.key_id WHERE s.token=?', [$t]);
    if (!$r || kstat($r) !== 'active') return null;
    if ($r['last_at'] < time() - 60) q('UPDATE sessions SET last_at=? WHERE id=?', [time(), $r['sid']]);
    return $r;
}
function keygate_guard() {
    kg_boot(); fs_tick_later();
    if (!is_site_admin() && !session_ok()) {
        header('Location: ' . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/keygate.php?next=' . urlencode($_SERVER['REQUEST_URI']));
        exit;
    }
}
function safe_next($n) { return ($n !== '' && preg_match('~^/(?!/)[^\\\\]*$~', $n)) ? $n : ''; }

/* ---------- reports ---------- */
function stats($sc = null) {
    $w = $sc ? 'created_by=' . (int)$sc : '1'; $n = time();
    return [
        'total' => val("SELECT COUNT(*) FROM keys WHERE $w"),
        'unused' => val("SELECT COUNT(*) FROM keys WHERE $w AND revoked=0 AND activated_at IS NULL"),
        'active' => val("SELECT COUNT(*) FROM keys WHERE $w AND revoked=0 AND activated_at IS NOT NULL AND (expires_at IS NULL OR expires_at>$n)"),
        'expired' => val("SELECT COUNT(*) FROM keys WHERE $w AND revoked=0 AND expires_at IS NOT NULL AND expires_at<=$n"),
        'revoked' => val("SELECT COUNT(*) FROM keys WHERE $w AND revoked=1"),
        'rev' => val("SELECT COALESCE(SUM(price),0) FROM keys WHERE $w AND activated_at IS NOT NULL"),
        'dev' => val("SELECT COUNT(*) FROM sessions WHERE key_id IN (SELECT id FROM keys WHERE $w)"),
        'users' => val('SELECT COUNT(*) FROM tg_users'),
        'tk' => val("SELECT COUNT(*) FROM keys WHERE $w AND created_at>=?", [strtotime('today')]),
        'ta' => val("SELECT COUNT(*) FROM keys WHERE $w AND activated_at>=?", [strtotime('today')]),
    ];
}
function series($sc = null, $days = 14) {
    $w = $sc ? 'created_by=' . (int)$sc : '1'; $o = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $a = strtotime("today -$i day"); $b = strtotime("today -$i day +1 day");
        $o[] = [date('d', $a), (int)val("SELECT COUNT(*) FROM keys WHERE $w AND created_at>=? AND created_at<?", [$a, $b]), (int)val("SELECT COUNT(*) FROM keys WHERE $w AND activated_at>=? AND activated_at<?", [$a, $b])];
    }
    return $o;
}
function report($sc) {
    $s = stats($sc);
    return "📊 <b>Report</b>" . ($sc ? '' : ' (सभी Admins)') . "\n\n🔑 कुल Keys: {$s['total']}\n🆕 Unused: {$s['unused']}\n✅ Active: {$s['active']}\n⌛ Expired: {$s['expired']}\n🚫 Revoked: {$s['revoked']}\n📱 Connected Devices: {$s['dev']}\n💰 कमाई: " . cur() . money($s['rev']) . "\n\n📅 आज: {$s['tk']} Keys बनीं · {$s['ta']} Activate हुईं" . ($sc ? '' : "\n🤖 Bot Users: {$s['users']}");
}
function keys_text($sc) {
    $w = $sc ? 'WHERE created_by=' . (int)$sc : '';
    $rows = all("SELECT k.*,(SELECT COUNT(*) FROM sessions s WHERE s.key_id=k.id) dev FROM keys k $w ORDER BY id DESC LIMIT 15");
    if (!$rows) return '🗝️ अभी कोई Key नहीं है।';
    $o = "🗝️ <b>आख़िरी Keys</b>\n";
    foreach ($rows as $r) $o .= "\n" . EM[kstat($r)] . " <code>{$r['code']}</code>\n   ⏱ " . fmt_dur($r['duration']) . ' · 💰 ' . money($r['price']) . " · 📱 {$r['dev']}/{$r['max_dev']} · " . ($r['activated_at'] ? '⏳ ' . left($r['expires_at']) : 'अनयूज़्ड');
    return $o . "\n\n🚫 बंद करने के लिए: <code>/revoke KEY</code>";
}
function users_text($sc) {
    $w = $sc ? 'AND k.created_by=' . (int)$sc : '';
    $o = "👥 <b>Users / Devices</b>\n\n📱 कुल जुड़े Devices: " . val("SELECT COUNT(*) FROM sessions s JOIN keys k ON k.id=s.key_id WHERE 1 $w");
    if (!$sc) $o .= "\n🤖 Bot Users: " . val('SELECT COUNT(*) FROM tg_users');
    foreach (all("SELECT k.code,COUNT(s.id) n,MAX(s.last_at) l FROM keys k JOIN sessions s ON s.key_id=k.id WHERE 1 $w GROUP BY k.id ORDER BY l DESC LIMIT 12") as $r)
        $o .= "\n• <code>{$r['code']}</code> — {$r['n']} device · " . ts($r['l']);
    return $o;
}

/* ---------- admins ---------- */
function is_owner($id) { $o = cfg('owner_id', 'TG_ADMIN_ID'); return $o !== '' && (string)$id === (string)$o; }
function is_admin($id) { return is_owner($id) || (bool)one('SELECT 1 FROM admins WHERE tg_id=?', [$id]); }
function scope($id) { return is_owner($id) ? null : $id; }
function admin_name($id) {
    if (!$id) return 'Panel';
    $r = one('SELECT name FROM admins WHERE tg_id=?', [$id]) ?: one('SELECT name FROM tg_users WHERE tg_id=?', [$id]);
    return ($r && $r['name'] ? $r['name'] : '') . " ($id)";
}
function adm_text() {
    $o = "🛡️ <b>Admins</b>\n";
    $ow = cfg('owner_id', 'TG_ADMIN_ID');
    if ($ow) $o .= "\n👑 मालिक: <code>$ow</code>";
    foreach (all('SELECT * FROM admins') as $r) $o .= "\n🛡️ " . h($r['name']) . " <code>{$r['tg_id']}</code>";
    return $o . "\n\n➕ जोड़ें: <code>/addadmin ID नाम</code>\n➖ हटाएँ: <code>/rmadmin ID</code>\n(नया Admin पहले बॉट में /start भेजे, तब उसकी ID दिखेगी)";
}

/* ---------- Telegram ---------- */
function tg($m, $p = []) {
    $t = cfg('bot_token', 'BOT_TOKEN');
    if (!$t) return null;
    $ch = curl_init("https://api.telegram.org/bot$t/$m");
    curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($p), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8]);
    $r = curl_exec($ch); curl_close($ch);
    return json_decode((string)$r, true);
}
function say($chat, $text, $kb = null) {
    $p = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($kb) $p['reply_markup'] = ['inline_keyboard' => $kb];
    return tg('sendMessage', $p);
}
function b($t, $d) { return ['text' => $t, 'callback_data' => $d]; }
function main_kb() { return [[b('🔑 Key Generate', 'gen')], [b('📊 Report', 'rep'), b('🗝️ Keys', 'keys')], [b('👥 Users', 'usr'), b('🛡️ Admins', 'adm')], [b('🛒 Orders', 'ord'), b('💎 Plans', 'pln')], [b('📜 Logs', 'log')]]; }
function back() { return [[b('⬅️ Menu', 'menu')]]; }
function dur_kb() { return [[b('1 घंटा', 'd:1h'), b('1 दिन', 'd:1d')], [b('7 दिन', 'd:7d'), b('30 दिन', 'd:30d')], [b('♾️ Lifetime', 'd:life'), b('✏️ Custom', 'dc')]]; }
function count_kb() { return [[b('1', 'c:1'), b('5', 'c:5'), b('10', 'c:10')], [b('25', 'c:25'), b('50', 'c:50'), b('100', 'c:100')]]; }
function setst($c, $s, $d = []) { q('INSERT INTO state(chat,step,data) VALUES(?,?,?) ON CONFLICT(chat) DO UPDATE SET step=excluded.step,data=excluded.data', [$c, $s, json_encode($d)]); }
function clrst($c) { q('DELETE FROM state WHERE chat=?', [$c]); }
function getst($c) { $r = one('SELECT * FROM state WHERE chat=?', [$c]); return $r ? ['step' => $r['step'], 'data' => json_decode($r['data'], true) ?: []] : null; }

function gen_send($c, $id, $d, $price, $n, $dev, $note) {
    $n = max(1, min(500, $n)); $dev = max(1, $dev);
    $codes = make_keys($id, $d, $price, $n, $dev, $note);
    $head = "✅ <b>$n Key बन गई</b>\n⏱ " . fmt_dur($d) . ' · 💰 ' . cur() . money($price) . " · 📱 $dev डिवाइस\n🌐 " . base() . "\n\n(कॉपी के लिए Key पर टैप करें)\n\n";
    foreach (array_chunk($codes, 40) as $i => $ch) say($c, ($i ? '' : $head) . implode("\n", array_map(fn($x) => "<code>$x</code>", $ch)), $i === 0 ? back() : null);
}
function step($c, $id, $st, $tx) {
    $d = $st['data'];
    if ($st['step'] === 'dur') {
        $x = parse_dur($tx);
        if ($x === null) { say($c, '❌ समझ नहीं आया। उदा: <code>7d</code>, <code>12h</code>, <code>life</code>'); return; }
        setst($c, 'price', ['d' => $x]); say($c, '💰 अब <b>प्राइस</b> भेजें (मुफ़्त = 0):');
    } elseif ($st['step'] === 'price') {
        $p = str_replace(',', '.', $tx);
        if (!is_numeric($p) || $p < 0) { say($c, '❌ सिर्फ़ संख्या भेजें, जैसे 99'); return; }
        $d['p'] = (float)$p; setst($c, 'count', $d);
        say($c, "कितनी Keys बनानी हैं?\n(बटन दबाएँ या 1-500 की संख्या लिखें)", count_kb());
    } elseif ($st['step'] === 'count') {
        $n = (int)$tx;
        if ($n < 1 || $n > 500) { say($c, '❌ 1 से 500 के बीच संख्या भेजें'); return; }
        clrst($c); gen_send($c, $id, $d['d'], $d['p'], $n, 1, '');
    }
}
function user_kb() { return [[b('💎 Key खरीदें', 'buy')], [b('🔎 मेरी Key जाँचें', 'kchk')]]; }
function user_home($c, $id) {
    say($c, '👋 <b>' . h(cfg('site_title', '', 'KeyGate')) . "</b> में स्वागत है!\n\nKey खरीदें और वेबसाइट Unlock करें।\n🌐 " . base() . "\n\n🆔 आपकी Telegram ID: <code>$id</code>", user_kb());
}
function user_cb($c, $id, $d, $qy) {
    if ($d === 'buy') {
        $pl = all('SELECT * FROM plans ORDER BY price');
        if (!$pl) { say($c, 'अभी कोई प्लान उपलब्ध नहीं है।', [[b('⬅️ Menu', 'umenu')]]); return true; }
        $kb = [];
        foreach ($pl as $p) $kb[] = [b($p['name'] . ' · ' . cur() . money($p['price']) . ' · ' . fmt_dur($p['dur']), 'plan:' . $p['id'])];
        say($c, '💎 <b>प्लान चुनें</b>', $kb); return true;
    }
    if (strpos($d, 'plan:') === 0) {
        $p = one('SELECT * FROM plans WHERE id=?', [(int)substr($d, 5)]);
        if (!$p) return true;
        setst($c, 'utr', ['p' => $p['id']]);
        say($c, '💎 <b>' . h($p['name']) . '</b> · ' . cur() . money($p['price']) . "\n⏱ " . fmt_dur($p['dur']) . "\n\n" . (cfg('upi') ? '💳 UPI: <code>' . h(cfg('upi')) . "</code>\n" : '') . 'पेमेंट करके अपना <b>UTR / Payment Ref</b> नंबर यहाँ भेजें।');
        return true;
    }
    if ($d === 'kchk') { setst($c, 'kchk'); say($c, '🔎 अपनी Key भेजें (जैसे <code>ABCD-EFGH-JKLM</code>)'); return true; }
    if ($d === 'umenu') { clrst($c); user_home($c, $id); return true; }
    return false;
}
function user_msg($c, $id, $nm, $f, $tx) {
    $st = getst($c);
    if ($tx !== '' && $tx[0] !== '/' && $st) {
        if ($st['step'] === 'utr') {
            clrst($c); $p = one('SELECT * FROM plans WHERE id=?', [(int)($st['data']['p'] ?? 0)]);
            if (!$p) { say($c, 'प्लान नहीं मिला, दोबारा /start करें'); return; }
            $code = strtoupper(bin2hex(random_bytes(4)));
            q('INSERT INTO orders(code,plan_id,name,contact,tg_id,ref,created_at) VALUES(?,?,?,?,?,?,?)', [$code, $p['id'], mb_substr($nm, 0, 40), isset($f['username']) ? '@' . $f['username'] : '', $id, mb_substr($tx, 0, 40), time()]);
            klog('user', "बॉट order $code · {$p['name']} · $nm");
            say($c, "✅ <b>Order मिल गया</b> <code>$code</code>\nPayment जाँचकर Admin approve करेंगे, Key यहीं बॉट में आ जाएगी।", [[b('⬅️ Menu', 'umenu')]]);
            order_notify($code); return;
        }
        if ($st['step'] === 'kchk') {
            clrst($c); $k = one('SELECT * FROM keys WHERE code=?', [norm($tx)]);
            if (!$k) { say($c, '❌ यह Key नहीं मिली', [[b('⬅️ Menu', 'umenu')]]); return; }
            $s = kstat($k);
            say($c, "🔑 <code>{$k['code']}</code>\nस्थिति: " . EM[$s] . " $s\n⏳ " . ($k['activated_at'] ? 'बचा समय: ' . left($k['expires_at']) : 'अभी चालू नहीं (' . fmt_dur($k['duration']) . ')'), [[b('⬅️ Menu', 'umenu')]]);
            return;
        }
    }
    clrst($c);
    if (stripos($tx, '/start buy') === 0) { user_cb($c, $id, 'buy', []); return; }
    user_home($c, $id);
}
function orders_send($c) {
    $rows = all("SELECT o.*,p.name pn,p.price pp FROM orders o LEFT JOIN plans p ON p.id=o.plan_id WHERE o.status='pending' ORDER BY o.id LIMIT 15");
    if (!$rows) { say($c, '🛒 कोई pending order नहीं है।', back()); return; }
    foreach ($rows as $o) say($c, "🛒 <code>{$o['code']}</code>\n👤 " . h($o['name']) . ($o['contact'] ? ' · ' . h($o['contact']) : '') . "\n💎 " . h($o['pn']) . ' · ' . cur() . money($o['pp']) . "\n🧾 " . h($o['ref']), [[b('✅ Approve', 'ok:' . $o['id']), b('❌ Reject', 'no:' . $o['id'])]]);
    say($c, '⬆️ ऊपर के orders approve / reject करें', back());
}
function order_decide($c, $id, $ok) {
    if ($ok) { $k = approve_order($id); say($c, $k ? "✅ Approved · <code>$k</code>" : '❌ Order नहीं मिला या पहले हो चुका'); return; }
    $o = one("SELECT * FROM orders WHERE id=? AND status='pending'", [$id]);
    if (!$o) { say($c, '❌ Order नहीं मिला या पहले हो चुका'); return; }
    q("UPDATE orders SET status='rejected' WHERE id=?", [$id]); klog('panel', "Order {$o['code']} rejected");
    if ((int)$o['tg_id'] > 0) say((int)$o['tg_id'], '❌ आपका order <code>' . h($o['code']) . '</code> reject हुआ। Payment जाँचकर दोबारा कोशिश करें।');
    say($c, '❌ Rejected');
}
function plans_text() {
    $o = "💎 <b>Plans</b>\n";
    foreach (all('SELECT * FROM plans ORDER BY price') as $r) $o .= "\n#{$r['id']} " . h($r['name']) . ' · ' . fmt_dur($r['dur']) . ' · ' . cur() . money($r['price']) . ' · 📱' . $r['dev'];
    return $o . "\n\n➕ <code>/addplan समय कीमत डिवाइस नाम</code>\nउदा: <code>/addplan 30d 99 1 1 Month</code>\n🗑️ <code>/delplan ID</code>\n💳 <code>/setupi name@upi</code>\n📞 <code>/setcontact @username</code>";
}
function logs_text() {
    $o = "📜 <b>आख़िरी Logs</b>\n";
    foreach (all('SELECT * FROM logs ORDER BY id DESC LIMIT 15') as $r) $o .= "\n" . date('d/m H:i', $r['t']) . ' ' . h($r['who']) . ': ' . h($r['act']);
    return $o;
}
function on_cb($qy) {
    $c = $qy['message']['chat']['id'] ?? 0; $id = $qy['from']['id']; $d = $qy['data'] ?? '';
    tg('answerCallbackQuery', ['callback_query_id' => $qy['id']]);
    if (user_cb($c, $id, $d, $qy)) return;
    if (!is_admin($id)) return;
    $sc = scope($id);
    if ($d === 'menu') { clrst($c); say($c, '🛡️ <b>Admin Menu</b>', main_kb()); }
    elseif ($d === 'gen') { setst($c, 'dur'); say($c, "🔑 <b>Key Generate</b>\n\nकितने समय के लिए Key चाहिए?\n(समय पहली बार Key इस्तेमाल होने पर शुरू होगा)", dur_kb()); }
    elseif ($d === 'dc') { setst($c, 'dur'); say($c, "✏️ समय लिखें: <code>45m</code> · <code>12h</code> · <code>10d</code> · <code>2mo</code> · <code>life</code>"); }
    elseif (strpos($d, 'd:') === 0) { $x = parse_dur(substr($d, 2)); setst($c, 'price', ['d' => $x]); say($c, '⏱ ' . fmt_dur($x) . "\n\n💰 अब <b>प्राइस</b> भेजें (मुफ़्त = 0):"); }
    elseif (strpos($d, 'c:') === 0) { $st = getst($c); if ($st && $st['step'] === 'count') { clrst($c); gen_send($c, $id, $st['data']['d'], $st['data']['p'], (int)substr($d, 2), 1, ''); } }
    elseif ($d === 'rep') say($c, report($sc), back());
    elseif ($d === 'keys') say($c, keys_text($sc), back());
    elseif ($d === 'usr') say($c, users_text($sc), back());
    elseif ($d === 'adm') say($c, adm_text(), back());
    elseif ($d === 'ord' && is_owner($id)) orders_send($c);
    elseif ($d === 'pln') say($c, plans_text(), back());
    elseif ($d === 'log') say($c, logs_text(), back());
    elseif ((strpos($d, 'ok:') === 0 || strpos($d, 'no:') === 0) && is_owner($id)) order_decide($c, (int)substr($d, 3), strpos($d, 'ok:') === 0);
}
function on_msg($m) {
    if (($m['chat']['type'] ?? '') !== 'private') return;
    $c = $m['chat']['id']; $f = $m['from']; $id = $f['id']; $tx = trim($m['text'] ?? '');
    $nm = trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? ''));
    q('INSERT INTO tg_users(tg_id,name,username,first_seen,last_seen) VALUES(?,?,?,?,?) ON CONFLICT(tg_id) DO UPDATE SET name=excluded.name,username=excluded.username,last_seen=excluded.last_seen', [$id, $nm, $f['username'] ?? '', time(), time()]);
    if (!is_admin($id)) { user_msg($c, $id, $nm, $f, $tx); return; }
    if ($tx === '') return;
    $st = getst($c);
    if ($tx[0] !== '/' && $st) { step($c, $id, $st, $tx); return; }
    $p = preg_split('/\s+/', $tx); $cmd = strtolower(explode('@', $p[0])[0]); $sc = scope($id);
    clrst($c);
    switch ($cmd) {
        case '/genkey':
            $d = parse_dur($p[1] ?? '');
            if ($d === null || !isset($p[2]) || !is_numeric($p[2])) { say($c, "उपयोग: <code>/genkey समय कीमत [संख्या] [डिवाइस] [नोट]</code>\nउदा: <code>/genkey 7d 99 10 1</code>\nसमय: 30m · 2h · 7d · 1mo · life"); break; }
            gen_send($c, $id, $d, (float)$p[2], (int)($p[3] ?? 1), (int)($p[4] ?? 1), implode(' ', array_slice($p, 5)));
            break;
        case '/revoke':
            $k = one('SELECT * FROM keys WHERE code=?', [norm($p[1] ?? '')]);
            if (!$k || ($sc && $k['created_by'] != $id)) say($c, '❌ Key नहीं मिली');
            else { q('UPDATE keys SET revoked=1 WHERE id=?', [$k['id']]); say($c, "🚫 <code>{$k['code']}</code> बंद कर दी गई"); }
            break;
        case '/addadmin':
            $n = (int)($p[1] ?? 0);
            if ($n <= 0) { say($c, 'उपयोग: <code>/addadmin ID नाम</code>'); break; }
            q('INSERT OR IGNORE INTO admins(tg_id,name,added_by,created_at) VALUES(?,?,?,?)', [$n, mb_substr(implode(' ', array_slice($p, 2)), 0, 40), $id, time()]);
            say($n, '🛡️ आपको Admin बनाया गया है। /start भेजें।');
            say($c, "✅ Admin जुड़ गया: <code>$n</code>");
            break;
        case '/rmadmin':
            $n = (int)($p[1] ?? 0); $r = one('SELECT * FROM admins WHERE tg_id=?', [$n]);
            if (!$r) say($c, '❌ यह Admin नहीं मिला (मालिक हटाया नहीं जा सकता)');
            elseif (!is_owner($id) && $r['added_by'] != $id) say($c, '⛔ सिर्फ़ मालिक या जोड़ने वाला Admin हटा सकता है');
            else { q('DELETE FROM admins WHERE tg_id=?', [$n]); say($c, "✅ Admin हटा दिया: <code>$n</code>"); }
            break;
        case '/admins': say($c, adm_text(), back()); break;
        case '/orders': if (is_owner($id)) orders_send($c); else say($c, '⛔ सिर्फ़ मालिक'); break;
        case '/plans': say($c, plans_text(), back()); break;
        case '/logs': say($c, logs_text(), back()); break;
        case '/addplan':
            if (!is_owner($id)) { say($c, '⛔ सिर्फ़ मालिक'); break; }
            $d = parse_dur($p[1] ?? ''); $pn = trim(implode(' ', array_slice($p, 4)));
            if ($d === null || !isset($p[2]) || !is_numeric($p[2]) || $pn === '') { say($c, "उपयोग: <code>/addplan समय कीमत डिवाइस नाम</code>\nउदा: <code>/addplan 30d 99 1 1 Month</code>"); break; }
            q('INSERT INTO plans(name,dur,price,dev) VALUES(?,?,?,?)', [mb_substr($pn, 0, 40), $d, (float)$p[2], max(1, (int)($p[3] ?? 1))]); say($c, '✅ प्लान जुड़ गया', back()); break;
        case '/delplan': if (is_owner($id)) { q('DELETE FROM plans WHERE id=?', [(int)($p[1] ?? 0)]); say($c, '🗑️ प्लान हटा', back()); } break;
        case '/setupi': if (is_owner($id) && !empty($p[1])) { setcfg('upi', $p[1]); say($c, '✅ UPI सेव'); } break;
        case '/setcontact': if (is_owner($id) && !empty($p[1])) { setcfg('tg_contact', $p[1]); say($c, '✅ Get Key का contact सेव'); } break;
        case '/stats': case '/report': say($c, report($sc), back()); break;
        case '/keys': say($c, keys_text($sc), back()); break;
        case '/users': say($c, users_text($sc), back()); break;
        default: say($c, "🛡️ <b>Admin Menu</b>\n🆔 आपकी ID: <code>$id</code>", main_kb());
    }
}
function hook() {
    kg_boot();
    if (!hash_equals((string)cfg('hook_secret'), (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) { http_response_code(403); exit('forbidden'); }
    $u = json_decode(file_get_contents('php://input'), true);
    if (isset($u['callback_query'])) on_cb($u['callback_query']);
    elseif (isset($u['message'])) on_msg($u['message']);
    echo 'ok';
}

/* ---------- shop (Premium Key खरीदना) ---------- */
function approve_order($id) {
    $o = one('SELECT * FROM orders WHERE id=?', [$id]);
    if (!$o || $o['status'] !== 'pending') return '';
    $p = one('SELECT * FROM plans WHERE id=?', [$o['plan_id']]);
    if (!$p) return '';
    $c = make_keys(0, (int)$p['dur'], (float)$p['price'], 1, (int)$p['dev'], 'Order ' . $o['code'])[0];
    q('UPDATE orders SET status=?,key_code=? WHERE id=?', ['approved', $c, $id]);
    klog('panel', "Order {$o['code']} approved → $c");
    if ((int)$o['tg_id'] > 0) { try { say((int)$o['tg_id'], "✅ <b>Order approve हो गया!</b>\n🔑 <code>$c</code>"); } catch (Throwable $e) {} }
    return $c;
}
function shop() {
    kg_boot(); $err = ''; $cu = cur();
    $code = strtoupper(trim($_GET['o'] ?? ''));
    if ($code !== '') {
        $o = one('SELECT o.*,p.name pn FROM orders o LEFT JOIN plans p ON p.id=o.plan_id WHERE o.code=?', [$code]);
        if (!$o) { layout('Order', '<div class="card gate"><div class="ic">❓</div><h1>Order नहीं मिला</h1><a class="btn" href="?buy">वापस</a></div>'); return; }
        $b = '<div class="card gate"><h1>🧾 Order <code>' . h($o['code']) . '</code></h1><p>' . h($o['pn']) . '</p>';
        $ex = '';
        if ($o['status'] === 'approved') $b .= '<div class="ic">🎉</div><div class="al ok">Approve हो गया! आपकी Key:</div><div class="big">' . h($o['key_code']) . '</div><a class="btn g" href="?new=1">🔓 अभी Unlock करें</a>';
        elseif ($o['status'] === 'rejected') $b .= '<div class="ic">❌</div><div class="al no">Order reject हुआ। Payment जाँचकर दोबारा order करें।</div><a class="btn" href="?buy">🛒 फिर से</a>';
        else { $b .= '<div class="ic pulse">⏳</div><p>Payment की जाँच चल रही है। Admin approve करते ही Key यहीं दिखेगी (पेज अपने आप refresh होता है)।</p><p>इस पेज का लिंक सेव रखें।</p>'; $ex = '<script>setTimeout(function(){location.reload()},15000)</script>'; }
        layout('Order ' . $o['code'], $b . '</div>', $ex); return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $k = 'o:' . ip();
        $pl = one('SELECT * FROM plans WHERE id=?', [(int)($_POST['plan'] ?? 0)]);
        $nm = mb_substr(trim($_POST['name'] ?? ''), 0, 40); $ct = mb_substr(trim($_POST['contact'] ?? ''), 0, 60);
        $rf = mb_substr(trim($_POST['ref'] ?? ''), 0, 40); $tg = (int)preg_replace('/\D/', '', $_POST['tg'] ?? '');
        if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$k, time() - 3600]) >= 5) $err = 'बहुत ज़्यादा orders, 1 घंटे बाद आएँ';
        elseif (!$pl || $nm === '' || $rf === '') $err = 'प्लान, नाम और Payment Ref/UTR ज़रूर भरें';
        else {
            $c = strtoupper(bin2hex(random_bytes(4)));
            q('INSERT INTO orders(code,plan_id,name,contact,tg_id,ref,created_at) VALUES(?,?,?,?,?,?,?)', [$c, $pl['id'], $nm, $ct, $tg, $rf, time()]);
            q('INSERT INTO attempts VALUES(?,?)', [$k, time()]);
            klog('user', "नया order $c · {$pl['name']} · $nm");
            order_notify($c);
            header('Location: ?buy&o=' . $c); exit;
        }
    }
    $b = '<div class="card gate" style="max-width:640px"><div class="ic">💎</div><h1>Premium Key खरीदें</h1><p>प्लान चुनें → पेमेंट करें → Payment Ref (UTR) डालें</p>' . ($err ? '<div class="al no">' . h($err) . '</div>' : '');
    $pls = all('SELECT * FROM plans ORDER BY price');
    if (!$pls) { layout('Shop', $b . '<p>अभी कोई प्लान उपलब्ध नहीं है।</p><a class="btn" href="' . h($_SERVER['SCRIPT_NAME']) . '">वापस</a></div>'); return; }
    $b .= '<form method="post"><div class="plans">'; $i = 0;
    foreach ($pls as $p) $b .= '<label class="plan" style="animation-delay:' . $i++ * .08 . 's"><input type="radio" name="plan" value="' . $p['id'] . '" required><span>' . h($p['name']) . '</span><b>' . $cu . money($p['price']) . '</b><small>⏱ ' . h(fmt_dur($p['dur'])) . '<br>📱 ' . $p['dev'] . ' device</small></label>';
    $b .= '</div>' . (cfg('upi') ? '<div class="al ok">💳 UPI: <code>' . h(cfg('upi')) . '</code></div>' : '')
        . '<input name="name" placeholder="आपका नाम" required><input name="contact" placeholder="फ़ोन / Telegram username"><input name="tg" placeholder="Telegram ID (ऑप्शनल — Key बॉट में भी मिलेगी)"><input name="ref" placeholder="Payment Ref / UTR नंबर" required><button class="btn" style="width:100%">🛒 Order भेजें</button></form></div>';
    layout('Premium Key', $b);
}

/* ---------- pages ---------- */
function css() {
    $f = __DIR__ . '/keygate.css';
    return (is_file($f) ? file_get_contents($f) : 'body{font-family:sans-serif;background:#222;color:#fff}')
        . '.row{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:14px}.row .btn{flex:1;min-width:130px;text-align:center}.hint{font-size:.78rem;opacity:.85;margin-top:10px}';
}
function layout($title, $body, $extra = '') {
    echo '<!DOCTYPE html><html lang="hi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title><style>' . css() . '</style></head><body><div class="blob b1"></div><div class="blob b2"></div><div class="wrap">' . $body . '</div>' . $extra . '</body></html>';
}

function gate() {
    kg_boot();
    $err = ''; $next = safe_next($_GET['next'] ?? $_POST['next'] ?? '');
    $dest = $next ?: cfg('target_url', '', is_file(__DIR__ . '/index.php') ? 'index.php' : '');
    fs_tick_later();
    if (isset($_GET['adm_err'])) $err = $_GET['adm_err'] === '2' ? 'बहुत ज़्यादा कोशिशें, 10 मिनट बाद आएँ' : 'Admin पासवर्ड गलत ❌';
    elseif ($_SERVER['REQUEST_METHOD'] !== 'POST' && is_site_admin() && !isset($_GET['new'])) { header('Location: ' . ($dest ?: '?panel')); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        [$ok, $err] = redeem($_POST['key'] ?? '');
        if ($ok) { if ($dest) { header('Location: ' . $dest); exit; } header('Location: ' . $_SERVER['SCRIPT_NAME']); exit; }
    }
    $s = $_SERVER['REQUEST_METHOD'] === 'POST' ? null : session_ok();
    if ($s && !isset($_GET['new'])) {
        if ($dest) { header('Location: ' . $dest); exit; }
        $exp = (int)$s['expires_at'];
        layout(cfg('site_title', '', 'KeyGate'), '<div class="card gate"><div class="ic">✅</div><h1>Unlock हो गया!</h1><p>Key: <code>' . h($s['code']) . '</code></p><p>⏳ बचा समय: <b id="t">' . ($exp ? '' : 'Lifetime ♾️') . '</b></p><a class="btn" href="?new=1">🔑 दूसरी Key डालें</a></div>',
            $exp ? "<script>var e=$exp;function f(){var r=e-Math.floor(Date.now()/1000);if(r<=0){location.reload();return}var d=Math.floor(r/86400),h=Math.floor(r%86400/3600),m=Math.floor(r%3600/60),s=r%60;document.getElementById('t').textContent=(d?d+'d ':'')+h+'h '+m+'m '+s+'s'}f();setInterval(f,1000)</script>" : '');
        return;
    }
    $bot = cfg('bot_user'); $ct = cfg('tg_contact');
    $getk = $ct ? tg_link($ct) : ($bot ? 'https://t.me/' . $bot : '');
    $buyk = $bot ? 'https://t.me/' . $bot . '?start=buy' : '?buy';
    $btns = '<div class="row">' . ($getk ? '<a class="btn s" href="' . h($getk) . '" target="_blank" rel="noopener">🔑 Get Key</a>' : '') . '<a class="btn g s" href="' . h($buyk) . '"' . ($bot ? ' target="_blank" rel="noopener"' : '') . '>💎 Buy Key</a></div>';
    layout(cfg('site_title', '', 'KeyGate'), '<div class="card gate"><div class="ic">🔐</div><h1>' . h(cfg('site_title', '', 'KeyGate')) . '</h1><p>वेबसाइट खोलने के लिए अपनी Key डालें</p>'
        . ($err ? '<div class="al no">' . h($err) . '</div><p class="hint">Admin हैं? साइड के ★★★ को 2 बार टैप करें</p>' : '')
        . '<form method="post"><input type="hidden" name="next" value="' . h($next) . '"><input class="key" name="key" placeholder="XXXX-XXXX-XXXX" maxlength="20" autocomplete="off" autofocus required><button class="btn" style="width:100%">🚀 Unlock करें</button></form>'
        . $btns . ($bot ? '<p class="hint"><a style="color:#fff" href="?buy">या वेबसाइट से खरीदें</a></p>' : '') . '</div>' . admin_star());
}

function panel() {
    kg_boot(); session_name('kg_sess'); session_start();
    $pw = getenv('KEYGATE_PASSWORD') ?: getenv('ADMIN_PASSWORD'); $msg = $err = ''; $codes = [];
    if (empty($_SESSION['c'])) $_SESSION['c'] = bin2hex(random_bytes(16));
    if (!$pw && !cfg('pw_hash')) { layout('Setup', '<div class="card gate"><div class="ic">⚠️</div><h1>पासवर्ड सेट नहीं है</h1><p>Railway → Variables में <code>ADMIN_PASSWORD</code> डालकर फिर खोलें।</p></div>'); return; }
    $A = !empty($_SESSION['a']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['c'], $_POST['c'] ?? '')) { http_response_code(403); exit('Bad request'); }
        $a = $_POST['a'] ?? ''; $id = (int)($_POST['id'] ?? 0);
        if ($a === 'login') {
            $k = 'p:' . ip();
            if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$k, time() - 600]) >= 6) $err = 'बहुत ज़्यादा कोशिशें, 10 मिनट बाद आएँ';
            elseif (pw_ok($pw, $_POST['pw'] ?? '')) { session_regenerate_id(true); $_SESSION['a'] = 1; $A = true; set_admin_cookie(); }
            else { q('INSERT INTO attempts VALUES(?,?)', [$k, time()]); $err = 'पासवर्ड गलत ❌'; }
        } elseif ($A) {
            klog('panel', $a . ($id ? ' #' . $id : ''));
            switch ($a) {
                case 'logout': setcookie('kg_a', '', time() - 3600, '/'); session_destroy(); header('Location: ?panel'); exit;
                case 'gen':
                    $d = parse_dur($_POST['dur'] ?? ''); $n = max(1, min(500, (int)($_POST['n'] ?? 1)));
                    if ($d === null) { $err = 'समय गलत है (उदा. 30m, 2h, 7d, 1mo, life)'; break; }
                    $codes = make_keys(0, $d, (float)str_replace(',', '.', $_POST['price'] ?? 0), $n, max(1, (int)($_POST['dev'] ?? 1)), trim($_POST['note'] ?? ''));
                    $msg = "✅ $n Key बन गई"; break;
                case 'rev': q('UPDATE keys SET revoked=1 WHERE id=?', [$id]); $msg = '🚫 Key बंद की गई'; break;
                case 'res': q('UPDATE keys SET revoked=0 WHERE id=?', [$id]); $msg = '♻️ Key फिर चालू'; break;
                case 'del': q('DELETE FROM sessions WHERE key_id=?', [$id]); q('DELETE FROM keys WHERE id=?', [$id]); $msg = '🗑️ Key हटाई गई'; break;
                case 'addadm':
                    if ($id > 0) { q('INSERT OR IGNORE INTO admins(tg_id,name,added_by,created_at) VALUES(?,?,?,?)', [$id, mb_substr(trim($_POST['name'] ?? ''), 0, 40), 0, time()]); say($id, '🛡️ आपको Admin बनाया गया है। /start भेजें।'); $msg = '✅ Admin जुड़ गया'; }
                    break;
                case 'addplan':
                    $d = parse_dur($_POST['dur'] ?? ''); $nm = trim($_POST['name'] ?? '');
                    if ($d === null || $nm === '') { $err = 'नाम या समय गलत है'; break; }
                    q('INSERT INTO plans(name,dur,price,dev) VALUES(?,?,?,?)', [mb_substr($nm, 0, 40), $d, (float)str_replace(',', '.', $_POST['price'] ?? 0), max(1, (int)($_POST['dev'] ?? 1))]); $msg = '✅ प्लान जुड़ गया'; break;
                case 'delplan': q('DELETE FROM plans WHERE id=?', [$id]); $msg = '🗑️ प्लान हटा'; break;
                case 'okord': $c = approve_order($id); if ($c) $msg = "✅ Approved · Key: $c"; else $err = 'Order नहीं मिला या पहले ही हो चुका'; break;
                case 'noord': q("UPDATE orders SET status='rejected' WHERE id=? AND status='pending'", [$id]); $msg = '❌ Order reject'; break;
                case 'chpw':
                    $np = (string)($_POST['npw'] ?? '');
                    if (strlen($np) < 8) { $err = 'पासवर्ड कम से कम 8 अक्षर का हो'; break; }
                    setcfg('pw_hash', password_hash($np, PASSWORD_DEFAULT)); $msg = '✅ पासवर्ड बदल गया'; break;
                case 'rmadm': q('DELETE FROM admins WHERE tg_id=?', [$id]); $msg = '✅ Admin हटाया गया'; break;
                case 'save':
                    foreach (['owner_id', 'target_url', 'site_title', 'currency', 'upi', 'tg_contact'] as $k) setcfg($k, trim($_POST[$k] ?? ''));
                    if (trim($_POST['bot_token'] ?? '') !== '') setcfg('bot_token', trim($_POST['bot_token']));
                    if (trim($_POST['bot_user'] ?? '') !== '') setcfg('bot_user', ltrim(trim($_POST['bot_user']), '@'));
                    $msg = '✅ Settings सेव हुईं';
                    if (cfg('bot_token', 'BOT_TOKEN')) { [$r] = set_webhook(); $msg .= !empty($r['ok']) ? ' · 🤖 बॉट चालू (Webhook सेट हो गया)' : ' · ⚠️ Webhook नहीं लगा: ' . ($r['description'] ?? 'Token जाँचें'); }
                    break;
                case 'hook':
                    [$r, $me] = set_webhook();
                    if (!empty($r['ok'])) $msg = '✅ Webhook चालू! बॉट: @' . ($me['result']['username'] ?? ''); else $err = 'Webhook नहीं लगा: ' . ($r['description'] ?? 'BOT_TOKEN जाँचें');
                    break;
            }
        }
    }
    if ($A) { fs_tick_later(); try { auto_webhook(); } catch (Throwable $e) {} }
    if (!$A) {
        layout('Panel Login', '<div class="card gate"><div class="ic">🛡️</div><h1>Admin Panel</h1>' . ($err ? '<div class="al no">' . h($err) . '</div>' : '')
            . '<form method="post"><input type="hidden" name="a" value="login"><input type="hidden" name="c" value="' . h($_SESSION['c']) . '"><input type="password" name="pw" placeholder="पासवर्ड" autofocus required><button class="btn" style="width:100%">🚀 लॉगिन</button></form></div>');
        return;
    }
    if (isset($_GET['csv'])) {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=keys.csv');
        $o = fopen('php://output', 'w'); fputcsv($o, ['code', 'duration_sec', 'price', 'max_devices', 'status', 'created', 'activated', 'expires', 'note']);
        foreach (all('SELECT * FROM keys ORDER BY id DESC') as $r) fputcsv($o, [$r['code'], $r['duration'], $r['price'], $r['max_dev'], kstat($r), ts($r['created_at']), ts($r['activated_at']), ts($r['expires_at']), $r['note']]);
        exit;
    }
    $t = $_GET['t'] ?? 'home'; $C = h($_SESSION['c']);
    $form = fn($a, $id, $label, $cls = '') => '<form method="post" style="display:inline"><input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="c" value="' . $C . '"><input type="hidden" name="id" value="' . $id . '"><button class="btn s ' . $cls . '">' . $label . '</button></form>';
    $tabs = ['home' => '📊 रिपोर्ट', 'keys' => '🔑 Keys', 'adm' => '🛡️ Admins', 'usr' => '👥 Users', 'ord' => '🛒 Orders', 'pln' => '💎 Plans', 'act' => '🌐 Site', 'log' => '📜 Logs', 'set' => '⚙️ Settings'];
    $o = '<h1>🔑 ' . h(cfg('site_title', '', 'KeyGate')) . '</h1><div class="nav">';
    foreach ($tabs as $k => $v) $o .= '<a class="' . ($t === $k ? 'on' : '') . '" href="?panel&t=' . $k . '">' . $v . '</a>';
    $o .= '<form method="post"><input type="hidden" name="a" value="logout"><input type="hidden" name="c" value="' . $C . '"><button class="btn r s" style="margin-top:3px">🚪 Logout</button></form></div>';
    if ($msg) $o .= '<div class="al ok">' . h($msg) . '</div>';
    if ($err) $o .= '<div class="al no">' . h($err) . '</div>';

    if ($t === 'home') {
        $s = stats(); $cu = cur();
        $o .= '<div class="grid">';
        foreach ([['🔑', 'कुल Keys', $s['total']], ['🆕', 'Unused', $s['unused']], ['✅', 'Active', $s['active']], ['⌛', 'Expired', $s['expired']], ['🚫', 'Revoked', $s['revoked']], ['📱', 'Devices', $s['dev']], ['🤖', 'Bot Users', $s['users']], ['💰', 'कमाई', $cu . money($s['rev'])]] as $i => $x)
            $o .= '<div class="stat" style="animation-delay:' . $i * .06 . 's"><span>' . $x[0] . ' ' . $x[1] . '</span><b>' . h($x[2]) . '</b></div>';
        $o .= '</div><div class="card" style="margin-top:18px"><h2>📅 पिछले 14 दिन (🔴 बनीं · 🟢 Activate)</h2><div class="bars">';
        $ser = series(); $mx = max(1, ...array_map(fn($r) => max($r[1], $r[2]), $ser));
        foreach ($ser as $r) $o .= '<div><span class="p"><i style="height:' . round($r[1] / $mx * 100) . '%"></i><i class="a" style="height:' . round($r[2] / $mx * 100) . '%"></i></span>' . $r[0] . '</div>';
        $o .= '</div></div><div class="card"><h2>🛡️ Admin के हिसाब से Report</h2><div class="tw"><table><tr><th>Admin</th><th>Keys</th><th>Activated</th><th>कमाई</th></tr>';
        foreach (all('SELECT created_by,COUNT(*) n,SUM(activated_at IS NOT NULL) a,SUM(CASE WHEN activated_at IS NOT NULL THEN price ELSE 0 END) r FROM keys GROUP BY created_by') as $r)
            $o .= '<tr><td>' . h(admin_name($r['created_by'])) . '</td><td>' . $r['n'] . '</td><td>' . $r['a'] . '</td><td>' . $cu . money($r['r']) . '</td></tr>';
        $o .= '</table></div></div>';
    } elseif ($t === 'keys') {
        $o .= '<div class="card"><h2>➕ नई Key बनाएँ</h2><form method="post"><input type="hidden" name="a" value="gen"><input type="hidden" name="c" value="' . $C . '"><div class="two"><div><label>समय (1h · 7d · 1mo · life)</label><input name="dur" list="dl" value="1d" required><datalist id="dl"><option value="1h"><option value="1d"><option value="7d"><option value="30d"><option value="life"></datalist></div><div><label>प्राइस</label><input name="price" value="0"></div><div><label>कितनी Keys (1-500)</label><input type="number" name="n" value="1" min="1" max="500"></div><div><label>Max Devices</label><input type="number" name="dev" value="1" min="1"></div></div><label>नोट (ऑप्शनल)</label><input name="note" maxlength="80"><button class="btn">🔑 Generate</button></form>';
        if ($codes) $o .= '<label style="display:block;margin-top:14px">नई Keys (कॉपी करें)</label><textarea rows="' . min(10, count($codes) + 1) . '" readonly onclick="this.select()">' . h(implode("\n", $codes)) . '</textarea>';
        $o .= '</div><div class="card"><h2>🗝️ Keys</h2><form method="get"><input type="hidden" name="panel" value="1"><input type="hidden" name="t" value="keys"><input name="q" placeholder="🔍 Key या नोट खोजें" value="' . h($_GET['q'] ?? '') . '"></form><a class="btn s g" href="?panel&csv=1">⬇️ CSV Export</a><div class="tw" style="margin-top:12px"><table><tr><th>Key</th><th>समय</th><th>प्राइस</th><th>Status</th><th>Devices</th><th>बचा</th><th>By</th><th></th></tr>';
        $qs = trim($_GET['q'] ?? '');
        $rows = $qs !== '' ? all('SELECT k.*,(SELECT COUNT(*) FROM sessions s WHERE s.key_id=k.id) dev FROM keys k WHERE code LIKE ? OR note LIKE ? ORDER BY id DESC LIMIT 100', ["%$qs%", "%$qs%"])
            : all('SELECT k.*,(SELECT COUNT(*) FROM sessions s WHERE s.key_id=k.id) dev FROM keys k ORDER BY id DESC LIMIT 100');
        foreach ($rows as $r) {
            $st = kstat($r);
            $o .= '<tr><td><code>' . h($r['code']) . '</code></td><td>' . h(fmt_dur($r['duration'])) . '</td><td>' . money($r['price']) . '</td><td><span class="bd ' . $st . '">' . $st . '</span></td><td>' . $r['dev'] . '/' . $r['max_dev'] . '</td><td>' . h($r['activated_at'] ? left($r['expires_at']) : '—') . '</td><td>' . h(admin_name($r['created_by'])) . '</td><td>'
                . ($r['revoked'] ? $form('res', $r['id'], '♻️', 'g') : $form('rev', $r['id'], '🚫', 'r')) . ' ' . $form('del', $r['id'], '🗑️', 'r') . '</td></tr>';
        }
        $o .= '</table></div></div>';
    } elseif ($t === 'adm') {
        $o .= '<div class="card"><h2>➕ Admin जोड़ें</h2><form method="post"><input type="hidden" name="a" value="addadm"><input type="hidden" name="c" value="' . $C . '"><label>Telegram ID (बॉट में /start भेजने पर दिखती है)</label><input name="id" type="number" required><label>नाम</label><input name="name"><button class="btn">➕ जोड़ें</button></form></div><div class="card"><h2>🛡️ Admins</h2><div class="tw"><table><tr><th>ID</th><th>नाम</th><th>Keys</th><th></th></tr>';
        $ow = cfg('owner_id', 'TG_ADMIN_ID');
        if ($ow) $o .= '<tr><td>' . h($ow) . '</td><td>👑 मालिक</td><td>' . val('SELECT COUNT(*) FROM keys WHERE created_by=?', [$ow]) . '</td><td></td></tr>';
        foreach (all('SELECT * FROM admins') as $r) $o .= '<tr><td>' . $r['tg_id'] . '</td><td>' . h($r['name']) . '</td><td>' . val('SELECT COUNT(*) FROM keys WHERE created_by=?', [$r['tg_id']]) . '</td><td>' . $form('rmadm', $r['tg_id'], '🗑️ हटाएँ', 'r') . '</td></tr>';
        $o .= '</table></div></div>';
    } elseif ($t === 'usr') {
        $o .= '<div class="card"><h2>📱 Connected Devices (आख़िरी 50)</h2><div class="tw"><table><tr><th>Key</th><th>IP</th><th>Browser</th><th>पहली बार</th><th>आख़िरी बार</th></tr>';
        foreach (all('SELECT s.*,k.code FROM sessions s JOIN keys k ON k.id=s.key_id ORDER BY s.last_at DESC LIMIT 50') as $r)
            $o .= '<tr><td><code>' . h($r['code']) . '</code></td><td>' . h($r['ip']) . '</td><td>' . h(mb_substr($r['ua'], 0, 40)) . '</td><td>' . ts($r['first_at']) . '</td><td>' . ts($r['last_at']) . '</td></tr>';
        $o .= '</table></div></div><div class="card"><h2>🤖 Bot Users (' . val('SELECT COUNT(*) FROM tg_users') . ')</h2><div class="tw"><table><tr><th>ID</th><th>नाम</th><th>Username</th><th>आख़िरी बार</th></tr>';
        foreach (all('SELECT * FROM tg_users ORDER BY last_seen DESC LIMIT 100') as $r)
            $o .= '<tr><td>' . $r['tg_id'] . '</td><td>' . h($r['name']) . '</td><td>' . ($r['username'] ? '@' . h($r['username']) : '—') . '</td><td>' . ts($r['last_seen']) . '</td></tr>';
        $o .= '</table></div></div>';
    } elseif ($t === 'ord') {
        $o .= '<div class="card"><h2>🛒 Orders</h2><div class="tw"><table><tr><th>Order</th><th>यूज़र</th><th>प्लान</th><th>Ref/UTR</th><th>Status</th><th>समय</th><th></th></tr>';
        foreach (all('SELECT o.*,p.name pn,p.price pp FROM orders o LEFT JOIN plans p ON p.id=o.plan_id ORDER BY o.id DESC LIMIT 100') as $r)
            $o .= '<tr><td><code>' . h($r['code']) . '</code></td><td>' . h($r['name']) . '<br><small>' . h($r['contact']) . '</small></td><td>' . h($r['pn']) . ' · ' . cur() . money($r['pp']) . '</td><td>' . h($r['ref']) . '</td><td><span class="bd ' . ($r['status'] === 'approved' ? 'active' : ($r['status'] === 'pending' ? 'unused' : 'revoked')) . '">' . h($r['status']) . '</span></td><td>' . ts($r['created_at']) . '</td><td>' . ($r['status'] === 'pending' ? $form('okord', $r['id'], '✅ Approve', 'g') . ' ' . $form('noord', $r['id'], '❌', 'r') : h($r['key_code'])) . '</td></tr>';
        $o .= '</table></div></div>';
    } elseif ($t === 'pln') {
        $o .= '<div class="card"><h2>💎 नया प्लान</h2><form method="post"><input type="hidden" name="a" value="addplan"><input type="hidden" name="c" value="' . $C . '"><div class="two"><div><label>नाम</label><input name="name" placeholder="1 महीना" required></div><div><label>समय (1d · 30d · 1y · life)</label><input name="dur" value="30d" required></div><div><label>प्राइस</label><input name="price" value="99"></div><div><label>Max Devices</label><input type="number" name="dev" value="1" min="1"></div></div><button class="btn">➕ जोड़ें</button></form></div><div class="card"><h2>प्लान्स</h2><div class="tw"><table><tr><th>नाम</th><th>समय</th><th>प्राइस</th><th>Devices</th><th></th></tr>';
        foreach (all('SELECT * FROM plans ORDER BY price') as $r) $o .= '<tr><td>' . h($r['name']) . '</td><td>' . h(fmt_dur($r['dur'])) . '</td><td>' . cur() . money($r['price']) . '</td><td>' . $r['dev'] . '</td><td>' . $form('delplan', $r['id'], '🗑️', 'r') . '</td></tr>';
        $o .= '</table></div></div>';
    } elseif ($t === 'act') {
        $f = fs_db();
        if (!$f) $o .= '<div class="card"><p>FileShare का डेटाबेस अभी नहीं मिला (पहला यूज़र बनते ही बन जाएगा)।</p></div>';
        else {
            try {
                $o .= '<div class="card"><h2>👤 यूज़र्स (आख़िरी 50)</h2><div class="tw"><table><tr><th>नाम</th><th>ईमेल</th><th>जुड़ा</th><th>आख़िरी लॉगिन</th></tr>';
                foreach ($f->query('SELECT username,email,created_at,last_login FROM users ORDER BY id DESC LIMIT 50')->fetchAll() as $r) $o .= '<tr><td>' . h($r['username']) . '</td><td>' . h($r['email']) . '</td><td>' . h($r['created_at']) . '</td><td>' . h($r['last_login']) . '</td></tr>';
                $o .= '</table></div></div><div class="card"><h2>📁 फाइलें (आख़िरी 50)</h2><div class="tw"><table><tr><th>टाइप</th><th>नाम</th><th>साइज़</th><th>यूज़र</th><th>समय</th></tr>';
                foreach ($f->query('SELECT f.file_type,f.original_name,f.file_size,f.created_at,u.username FROM files f LEFT JOIN users u ON u.id=f.user_id ORDER BY f.id DESC LIMIT 50')->fetchAll() as $r) $o .= '<tr><td>' . h($r['file_type']) . '</td><td>' . h($r['original_name']) . '</td><td>' . round($r['file_size'] / 1048576, 2) . ' MB</td><td>' . h($r['username']) . '</td><td>' . h($r['created_at']) . '</td></tr>';
                $o .= '</table></div></div><div class="card"><h2>🌐 होस्ट की गई वेबसाइट्स</h2><div class="tw"><table><tr><th>साइट</th><th>यूज़र</th><th>Views</th><th>समय</th></tr>';
                foreach ($f->query('SELECT w.site_name,w.views,w.created_at,u.username FROM websites w LEFT JOIN users u ON u.id=w.user_id ORDER BY w.id DESC LIMIT 50')->fetchAll() as $r) $o .= '<tr><td>' . h($r['site_name']) . '</td><td>' . h($r['username']) . '</td><td>' . (int)$r['views'] . '</td><td>' . h($r['created_at']) . '</td></tr>';
                $o .= '</table></div></div>';
            } catch (Throwable $e) { $o .= '<div class="al no">डेटा पढ़ नहीं पाए</div>'; }
        }
    } elseif ($t === 'log') {
        $o .= '<div class="card"><h2>📜 Activity Logs (आख़िरी 200)</h2><div class="tw"><table><tr><th>समय</th><th>कौन</th><th>क्या हुआ</th></tr>';
        foreach (all('SELECT * FROM logs ORDER BY id DESC LIMIT 200') as $r) $o .= '<tr><td>' . ts($r['t']) . '</td><td>' . h($r['who']) . '</td><td>' . h($r['act']) . '</td></tr>';
        $o .= '</table></div></div>';
    } else {
        $tk = cfg('bot_token', 'BOT_TOKEN');
        $o .= '<div class="card"><h2>⚙️ Settings</h2><form method="post"><input type="hidden" name="a" value="save"><input type="hidden" name="c" value="' . $C . '">'
            . '<label>Bot Token ' . ($tk ? '(सेट है: ••••' . h(substr($tk, -5)) . ' — खाली छोड़ें तो वही रहेगा)' : '(@BotFather से लें)') . '</label><input name="bot_token" type="password" autocomplete="off">'
            . '<label>मालिक (Owner) की Telegram ID</label><input name="owner_id" value="' . h(cfg('owner_id', 'TG_ADMIN_ID')) . '">'
            . '<label>🔑 Get Key बटन किसके पास ले जाए (आपका Telegram username जैसे @name, या ID)</label><input name="tg_contact" value="' . h(cfg('tg_contact')) . '" placeholder="@yourname"><label>🤖 Bot Username (खाली छोड़ें तो अपने आप पता चलेगा)</label><input name="bot_user" value="' . h(cfg('bot_user')) . '" placeholder="MyKeyBot">'
            . '<label>Key सही होने पर कौन-सा पेज खुले (URL या पाथ, जैसे index.php)</label><input name="target_url" value="' . h(cfg('target_url')) . '" placeholder="index.php">'
            . '<label>साइट का नाम</label><input name="site_title" value="' . h(cfg('site_title', '', 'KeyGate')) . '"><label>करेंसी चिन्ह</label><input name="currency" value="' . h(cur()) . '"><label>UPI ID (पेमेंट के लिए)</label><input name="upi" value="' . h(cfg('upi')) . '" placeholder="name@upi"><button class="btn">💾 सेव करें</button></form></div><div class="card"><h2>🔐 Panel पासवर्ड बदलें</h2><form method="post"><input type="hidden" name="a" value="chpw"><input type="hidden" name="c" value="' . $C . '"><input name="npw" type="password" minlength="8" placeholder="नया पासवर्ड (8+ अक्षर)" required><button class="btn">🔑 बदलें</button></form></div>'
            . '<div class="card"><h2>🤖 Bot कनेक्ट करें</h2><p>' . (cfg('hook_for') === sha1(cfg('bot_token', 'BOT_TOKEN') . '|' . base()) ? '✅ Webhook चालू है' : '⚠️ Webhook अभी सेट नहीं है — Token और Owner ID भरकर सेव करें (अपने आप लग जाएगा)') . '</p><p>Webhook: <code>' . h(base()) . '?hook=1</code></p>' . $form('hook', 0, '🔗 Webhook सेट करें', 'g') . '</div>';
    }
    layout('KeyGate Panel', $o);
}

/* ---------- run ---------- */
if (KG_MAIN) {
    if (isset($_GET['hook'])) hook();
    elseif (isset($_GET['buy'])) shop();
    elseif (isset($_GET['adm'])) adm_login();
    elseif (isset($_GET['panel'])) panel();
    else gate();
}
