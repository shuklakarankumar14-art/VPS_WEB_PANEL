<?php
/**
 * KeyGate — एक ही PHP फाइल में:
 *  1) Key-Gate वेबसाइट (Key डालो → साइट खुले)
 *  2) Telegram Bot (Admin बॉट से Key बनाए, रिपोर्ट देखे, Admin जोड़े/हटाए)
 *  3) Web Admin Panel (?panel) + Reports
 *
 * Railway Variables:  ADMIN_PASSWORD (panel लॉगिन) · BOT_TOKEN · TG_ADMIN_ID (मालिक की Telegram ID)
 * (BOT_TOKEN / TG_ADMIN_ID चाहें तो Panel → Settings से भी डाल सकते हैं)
 *
 * दूसरे पेज को Key से लॉक करना हो तो उस पेज की पहली लाइन में:
 *      require __DIR__.'/keygate.php'; keygate_guard();
 */
date_default_timezone_set(getenv('TZ_NAME') ?: 'Asia/Kolkata');

/* ====== HARDCODED SETTINGS — यहीं भर दो (Railway Variable हो तो वह भी चलेगा) ====== */
const KG_BOT_TOKEN  = '';              // @BotFather वाला Bot Token  (या Railway Variable: BOT_TOKEN)
const KG_OWNER_ID   = '';              // Owner की Telegram ID       (या Railway Variable: TG_ADMIN_ID)
const KG_ADMIN_PASS = 'ROHIT-X-2010';  // Admin Password = Master Admin Key (★ double-tap + Key box, दोनों में चलेगा)
const KG_ADMIN_USER = 'admin';         // FileShare admin का username (या Railway Variable: ADMIN_USERNAME)
const KG_APP_URL    = '';              // Public URL (खाली रखो तो Railway Domain अपने आप मिल जाता है)
define('KG_DB', getenv('KEYGATE_DB') ?: ((getenv('DB_FILE') ? dirname(getenv('DB_FILE')) : __DIR__) . '/keygate.db'));
define('KG_LOGDIR', dirname(KG_DB) . '/logs');
define('KG_MAIN', realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__);
const EM = ['unused' => '🆕', 'active' => '✅', 'expired' => '⌛', 'revoked' => '🚫'];

/* ---------- global error logging (हर PHP error / fatal log में आएगा) ---------- */
function kg_install_handlers() {
    static $done = false;
    if ($done) return;
    $done = true;
    set_error_handler(function ($no, $msg, $file, $line) {
        if (!(error_reporting() & $no)) return false;
        if (in_array($no, [E_WARNING, E_USER_WARNING, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) klog('php', basename($file) . ':' . $line . ' ' . $msg, 'WARN');
        return false;
    });
    set_exception_handler(function ($e) {
        klog('php', 'EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), 'ERROR');
        if (!headers_sent()) http_response_code(500);
        echo PHP_SAPI === 'cli' ? "Error\n" : '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="font-family:sans-serif;text-align:center;padding:40px"><h2>⚠️ कुछ गड़बड़ हो गई</h2><p>Error log में सेव हो गया है। थोड़ी देर बाद फिर try करें।</p></body></html>';
    });
    register_shutdown_function(function () {
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) klog('php', 'FATAL ' . $e['message'] . ' @ ' . basename($e['file']) . ':' . $e['line'], 'ERROR');
    });
}
kg_install_handlers();

/* ---------- helpers ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function db() {
    static $p;
    if ($p) return $p;
    if (!is_dir(dirname(KG_DB))) @mkdir(dirname(KG_DB), 0775, true);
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
    CREATE TABLE IF NOT EXISTS logs(id INTEGER PRIMARY KEY AUTOINCREMENT,t INTEGER,who TEXT,act TEXT,lvl TEXT DEFAULT 'INFO');
    CREATE TABLE IF NOT EXISTS admin_sess(token TEXT PRIMARY KEY,ip TEXT,ua TEXT,t INTEGER);
    CREATE TABLE IF NOT EXISTS seen(id INTEGER PRIMARY KEY,t INTEGER);");
    $has = false;
    foreach ($p->query('PRAGMA table_info(logs)')->fetchAll() as $c) if ($c['name'] === 'lvl') $has = true;
    if (!$has) { try { $p->exec("ALTER TABLE logs ADD COLUMN lvl TEXT DEFAULT 'INFO'"); } catch (Throwable $e) {} }
    try { $p->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {}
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
function kg_boot() {
    db();
    if (!cfg('hook_secret')) setcfg('hook_secret', bin2hex(random_bytes(16)));
    if (!empty($_SERVER['HTTP_HOST']) && PHP_SAPI !== 'cli') { $u = public_url(); if ($u && cfg('site_url') !== $u) setcfg('site_url', $u); }
    try { kg_autohook(); } catch (Throwable $e) { klog('boot', 'autohook: ' . $e->getMessage(), 'ERROR'); }
}
function ip() {
    $r = trim($_SERVER['HTTP_X_REAL_IP'] ?? '');
    if ($r === '') { $x = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')); $r = (string)end($x); }
    return $r !== '' ? $r : ($_SERVER['REMOTE_ADDR'] ?? 'cli');
}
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

function klog($who, $act, $lvl = 'INFO') {
    error_log('[KeyGate] ' . $lvl . ' | ' . $who . ' | ' . $act);
    try {
        if (!is_dir(KG_LOGDIR)) @mkdir(KG_LOGDIR, 0775, true);
        $f = KG_LOGDIR . '/app.log';
        if (is_file($f) && filesize($f) > 2097152) @rename($f, KG_LOGDIR . '/app.old.log');
        @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $lvl . ' | ' . $who . ' | ' . str_replace(["\r", "\n"], ' ', $act) . ' | ' . ip() . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {}
    try { q('INSERT INTO logs(t,who,act,lvl) VALUES(?,?,?,?)', [time(), $who, mb_substr($act, 0, 300), $lvl]); } catch (Throwable $e) {}
}
function pw_ok($env, $in) {
    $in = (string)$in;
    foreach (admin_passes() as $p) if (hash_equals($p, $in)) return true;
    $hh = cfg('pw_hash');
    return $hh ? password_verify($in, $hh) : false;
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
    if (random_int(1, 20) === 1) q('DELETE FROM attempts WHERE t<?', [$now - 86400]);
    if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$ip, $now - 600]) >= 8) return [0, 'बहुत ज़्यादा गलत कोशिशें। 10 मिनट बाद try करें।'];
    if (is_master($code)) { admin_grant(); return [2, '']; }
    $k = one('SELECT * FROM keys WHERE code=?', [norm($code)]);
    if (!$k) { q('INSERT INTO attempts VALUES(?,?)', [$ip, $now]); klog('user', 'गलत Key कोशिश · ' . $ip); return [0, '❌ गलत Key']; }
    $s = kstat($k);
    if ($s === 'revoked') return [0, '🚫 यह Key बंद कर दी गई है'];
    if ($s === 'expired') return [0, '⌛ यह Key expire हो चुकी है'];
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200);
    $ck = $_COOKIE['kg_t'] ?? '';
    $old = $ck !== '' ? one('SELECT id FROM sessions WHERE key_id=? AND token=?', [$k['id'], $ck]) : null;
    if (!$old) $old = one('SELECT id FROM sessions WHERE key_id=? AND ip=? AND ua=?', [$k['id'], $ip, $ua]);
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
        if (($to = $k['created_by'] > 0 ? $k['created_by'] : owner_id())) say($to, "🔔 <b>Key इस्तेमाल हुई</b>\n<code>{$k['code']}</code>\n📱 Device " . ($n + 1) . "/{$k['max_dev']}\n⏳ बचा समय: " . left($k['expires_at']));
    }
    klog('user', 'Key इस्तेमाल: ' . $k['code'] . ' · ' . $ip);
    setcookie('kg_t', $tok, ['expires' => $k['expires_at'] ?: $now + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => https()]);
    return [1, ''];
}
function session_ok() {
    if (admin_ok()) return ['id' => 0, 'sid' => 0, 'code' => 'ADMIN', 'duration' => 0, 'expires_at' => null, 'activated_at' => time(), 'revoked' => 0, 'max_dev' => 9999, 'created_by' => 0, 'last_at' => time(), 'is_admin' => 1];
    $t = $_COOKIE['kg_t'] ?? '';
    if (!$t) return null;
    $r = one('SELECT s.id sid,s.last_at,k.* FROM sessions s JOIN keys k ON k.id=s.key_id WHERE s.token=?', [$t]);
    if (!$r || kstat($r) !== 'active') return null;
    if ($r['last_at'] < time() - 60) q('UPDATE sessions SET last_at=? WHERE id=?', [time(), $r['sid']]);
    return $r;
}
function keygate_guard() {
    $s = session_ok();
    if (!$s) {
        header('Location: ' . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/keygate.php?next=' . urlencode($_SERVER['REQUEST_URI']));
        exit;
    }
    if (!empty($s['is_admin']) && function_exists('isLoggedIn') && !isLoggedIn()) kg_fs_login();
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
function is_owner($id) { $o = owner_id(); return $o !== '' && (string)$id === (string)$o; }
function is_admin($id) { return is_owner($id) || (bool)one('SELECT 1 FROM admins WHERE tg_id=?', [$id]); }
function scope($id) { return is_owner($id) ? null : $id; }
function admin_name($id) {
    if (!$id) return 'Panel';
    $r = one('SELECT name FROM admins WHERE tg_id=?', [$id]) ?: one('SELECT name FROM tg_users WHERE tg_id=?', [$id]);
    return ($r && $r['name'] ? $r['name'] : '') . " ($id)";
}
function adm_text() {
    $o = "🛡️ <b>Admins</b>\n";
    $ow = owner_id();
    if ($ow) $o .= "\n👑 मालिक: <code>$ow</code>";
    foreach (all('SELECT * FROM admins') as $r) $o .= "\n🛡️ " . h($r['name']) . " <code>{$r['tg_id']}</code>";
    return $o . "\n\n➕ जोड़ें: <code>/addadmin ID नाम</code>\n➖ हटाएँ: <code>/rmadmin ID</code>\n(नया Admin पहले बॉट में /start भेजे, तब उसकी ID दिखेगी)";
}

/* ---------- Telegram ---------- */
function tg($m, $p = []) {
    $t = bot_token();
    if (!$t) return null;
    $ch = curl_init("https://api.telegram.org/bot$t/$m");
    curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($p ?: new stdClass()), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8]);
    $r = curl_exec($ch); $er = curl_error($ch); curl_close($ch);
    $j = json_decode((string)$r, true);
    if (!is_array($j) || empty($j['ok'])) klog('tg', $m . ' FAIL: ' . ($er ?: ($j['description'] ?? 'no response')), 'WARN');
    return $j;
}
function say($chat, $text, $kb = null) {
    $p = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($kb) $p['reply_markup'] = ['inline_keyboard' => $kb];
    return tg('sendMessage', $p);
}
function b($t, $d) { return ['text' => $t, 'callback_data' => $d]; }
function main_kb() { return [[b('🔑 Key Generate', 'gen'), b('⚡ 1-Click Key', 'quick')], [b('📊 Report', 'rep'), b('🗝️ Keys', 'keys')], [b('👥 Users', 'usr'), b('🛡️ Admins', 'adm')], [b('🌐 Website Link', 'web'), b('📁 Files', 'files')], [b('📜 Logs', 'logs')]]; }
function back() { return [[b('⬅️ Menu', 'menu')]]; }
function dur_kb() { return [[b('1 घंटा', 'd:1h'), b('1 दिन', 'd:1d')], [b('7 दिन', 'd:7d'), b('30 दिन', 'd:30d')], [b('♾️ Lifetime', 'd:life'), b('✏️ Custom', 'dc')]]; }
function count_kb() { return [[b('1', 'c:1'), b('5', 'c:5'), b('10', 'c:10')], [b('25', 'c:25'), b('50', 'c:50'), b('100', 'c:100')]]; }
function setst($c, $s, $d = []) { q('INSERT INTO state(chat,step,data) VALUES(?,?,?) ON CONFLICT(chat) DO UPDATE SET step=excluded.step,data=excluded.data', [$c, $s, json_encode($d)]); }
function clrst($c) { q('DELETE FROM state WHERE chat=?', [$c]); }
function getst($c) { $r = one('SELECT * FROM state WHERE chat=?', [$c]); return $r ? ['step' => $r['step'], 'data' => json_decode($r['data'], true) ?: []] : null; }

function gen_send($c, $id, $d, $price, $n, $dev, $note) {
    $n = max(1, min(500, $n)); $dev = max(1, $dev);
    $codes = make_keys($id, $d, $price, $n, $dev, $note);
    $head = "✅ <b>$n Key बन गई</b>\n⏱ " . fmt_dur($d) . ' · 💰 ' . cur() . money($price) . " · 📱 $dev डिवाइस\n🌐 " . public_url() . "/\n\n(कॉपी के लिए Key पर टैप करें)\n\n";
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
function on_cb($qy) {
    $c = $qy['message']['chat']['id'] ?? 0; $id = $qy['from']['id']; $d = $qy['data'] ?? '';
    tg('answerCallbackQuery', ['callback_query_id' => $qy['id']]);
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
    elseif ($d === 'quick') gen_send($c, $id, 86400, 0, 1, 1, 'quick');
    elseif ($d === 'web') say($c, "🌐 <b>Website</b>\n" . public_url() . "/\n\n🔑 Key बनाकर लोगों को दें।\n🛡️ Admin: साइट पर नीचे ★ पर 2 बार टैप करके Admin Password डालें।\n📁 फ़ाइल जोड़ने के लिए बॉट को सीधे फ़ाइल भेजें।", back());
    elseif ($d === 'files') say($c, files_text(), back());
    elseif ($d === 'logs') say($c, is_owner($id) ? logs_text() : '⛔ Logs सिर्फ़ मालिक देख सकता है', back());
}
function on_msg($m) {
    if (($m['chat']['type'] ?? '') !== 'private') return;
    $c = $m['chat']['id']; $f = $m['from']; $id = $f['id']; $tx = trim($m['text'] ?? '');
    $nm = trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? ''));
    q('INSERT INTO tg_users(tg_id,name,username,first_seen,last_seen) VALUES(?,?,?,?,?) ON CONFLICT(tg_id) DO UPDATE SET name=excluded.name,username=excluded.username,last_seen=excluded.last_seen', [$id, $nm, $f['username'] ?? '', time(), time()]);
    if (!is_admin($id)) {
        say($c, '👋 <b>' . h(cfg('site_title', '', 'KeyGate')) . "</b> में स्वागत है!\n\nKey लेने के लिए Admin से संपर्क करें, फिर वेबसाइट पर Key डालकर खोलें।\n\n🆔 आपकी Telegram ID: <code>$id</code>");
        return;
    }
    if (kg_has_file($m)) { on_file($c, $id, $m); return; }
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
        case '/web': say($c, '🌐 ' . public_url() . '/', back()); break;
        case '/files': say($c, files_text(), back()); break;
        case '/logs': say($c, is_owner($id) ? logs_text() : '⛔ Logs सिर्फ़ मालिक देख सकता है', back()); break;
        case '/ping': say($c, '🏓 Bot चालू है · ' . ts(time()) . "\n🌐 " . public_url() . '/', back()); break;
        case '/admins': say($c, adm_text(), back()); break;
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
    if (!is_array($u)) { echo 'ok'; return; }
    $uid = (int)($u['update_id'] ?? 0);
    if ($uid) {
        if (one('SELECT 1 FROM seen WHERE id=?', [$uid])) { echo 'ok'; return; }
        q('INSERT OR IGNORE INTO seen(id,t) VALUES(?,?)', [$uid, time()]);
        if (random_int(1, 50) === 1) q('DELETE FROM seen WHERE t<?', [time() - 86400]);
    }
    ignore_user_abort(true); @set_time_limit(300);
    if (!headers_sent()) { header('Content-Type: text/plain'); header('Connection: close'); header('Content-Length: 2'); }
    echo 'ok';
    while (ob_get_level()) @ob_end_flush();
    flush();
    try {
        if (isset($u['callback_query'])) on_cb($u['callback_query']);
        elseif (isset($u['message'])) on_msg($u['message']);
    } catch (Throwable $e) { klog('bot', 'update fail: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), 'ERROR'); }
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
            $ow = owner_id();
            if ($ow) { try { say($ow, "🛒 <b>नया Order</b> <code>$c</code>\n👤 " . h($nm) . "\n💎 " . h($pl['name']) . ' · ' . $cu . money($pl['price']) . "\n🧾 " . h($rf) . "\n\nPanel → Orders से approve करें"); } catch (Throwable $e) {} }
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
function css() { $f = __DIR__ . '/keygate.css'; return is_file($f) ? file_get_contents($f) : 'body{font-family:sans-serif;background:#222;color:#fff}'; }
function layout($title, $body, $extra = '', $star = true) {
    echo '<!DOCTYPE html><html lang="hi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title><style>' . css() . '</style></head><body><div class="blob b1"></div><div class="blob b2"></div><div class="wrap">' . $body . '</div>' . $extra . ($star ? kg_star_html() : '') . '</body></html>';
}

function gate() {
    kg_boot();
    $err = ''; $next = safe_next($_GET['next'] ?? $_POST['next'] ?? '');
    $dest = $next ?: cfg('target_url', '', is_file(__DIR__ . '/index.php') ? 'index.php' : '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['star'])) {
        $ak = 'a:' . ip();
        if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$ak, time() - 600]) >= 6) $err = 'बहुत ज़्यादा गलत कोशिशें। 10 मिनट बाद try करें।';
        elseif (is_master($_POST['pw'] ?? '')) { admin_grant(); header('Location: admin.php'); exit; }
        else {
            q('INSERT INTO attempts VALUES(?,?)', [$ak, time()]);
            klog('admin', 'गलत Admin Password · ' . ip(), 'WARN');
            if ((int)val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$ak, time() - 600]) >= 3) kg_notify("⚠️ <b>Admin password की गलत कोशिशें</b>\n🌐 IP: <code>" . h(ip()) . '</code>');
            $err = '❌ गलत Admin Password';
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        [$ok, $err] = redeem($_POST['key'] ?? '');
        if ($ok === 2) { header('Location: admin.php'); exit; }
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
    $bot = cfg('bot_user');
    layout(cfg('site_title', '', 'KeyGate'), '<div class="card gate"><div class="ic">🔐</div><h1>' . h(cfg('site_title', '', 'KeyGate')) . '</h1><p>वेबसाइट खोलने के लिए अपनी Key डालें</p>'
        . ($err ? '<div class="al no">' . h($err) . '</div>' : '')
        . '<form method="post"><input type="hidden" name="next" value="' . h($next) . '"><input class="key" name="key" placeholder="XXXX-XXXX-XXXX" maxlength="20" autocomplete="off" autofocus required><button class="btn" style="width:100%">🚀 Unlock करें</button></form>'
        . '<p style="margin-top:14px"><a class="btn g s" href="?buy">💎 Premium Key खरीदें</a></p>'
        . ($bot ? '<p style="margin-top:16px;font-size:.85rem">Key चाहिए? <a style="color:#fff" href="https://t.me/' . h($bot) . '">@' . h($bot) . '</a> पर संपर्क करें</p>' : '') . '</div>');
}

function panel() {
    kg_boot(); kg_sess_path(); session_name('kg_sess'); session_start();
    $pw = getenv('KEYGATE_PASSWORD') ?: getenv('ADMIN_PASSWORD'); $msg = $err = ''; $codes = [];
    if (empty($_SESSION['c'])) $_SESSION['c'] = bin2hex(random_bytes(16));
    if (!admin_passes() && !cfg('pw_hash')) { layout('Setup', '<div class="card gate"><div class="ic">⚠️</div><h1>पासवर्ड सेट नहीं है</h1><p>Railway → Variables में <code>ADMIN_PASSWORD</code> डालकर फिर खोलें।</p></div>'); return; }
    $A = !empty($_SESSION['a']) || admin_ok();
    if ($A) $_SESSION['a'] = 1;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['c'], $_POST['c'] ?? '')) { http_response_code(403); exit('Bad request'); }
        $a = $_POST['a'] ?? ''; $id = (int)($_POST['id'] ?? 0);
        if ($a === 'login') {
            $k = 'p:' . ip();
            if (val('SELECT COUNT(*) FROM attempts WHERE ip=? AND t>?', [$k, time() - 600]) >= 6) $err = 'बहुत ज़्यादा कोशिशें, 10 मिनट बाद आएँ';
            elseif (pw_ok($pw, $_POST['pw'] ?? '')) { session_regenerate_id(true); $_SESSION['a'] = 1; $A = true; admin_grant(false); }
            else { q('INSERT INTO attempts VALUES(?,?)', [$k, time()]); klog('panel', 'गलत पासवर्ड · ' . ip(), 'WARN'); $err = 'पासवर्ड गलत ❌'; }
        } elseif ($A) {
            klog('panel', $a . ($id ? ' #' . $id : ''));
            switch ($a) {
                case 'logout': kg_admin_revoke(); session_destroy(); header('Location: ?panel'); exit;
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
                    foreach (['owner_id', 'target_url', 'site_title', 'currency', 'upi'] as $k) setcfg($k, trim($_POST[$k] ?? ''));
                    if (trim($_POST['bot_token'] ?? '') !== '') setcfg('bot_token', trim($_POST['bot_token']));
                    $msg = '✅ Settings सेव हुईं'; break;
                case 'clrlog': q('DELETE FROM logs'); $msg = '🧹 Logs साफ़ हो गए'; break;
                case 'hook':
                    $r = tg('setWebhook', ['url' => public_url() . '/keygate.php?hook=1', 'secret_token' => cfg('hook_secret'), 'allowed_updates' => ['message', 'callback_query']]);
                    if (!empty($r['ok'])) setcfg('hook_done', md5(bot_token() . '|' . public_url() . '|' . cfg('hook_secret')));
                    $me = tg('getMe'); if (!empty($me['result']['username'])) setcfg('bot_user', $me['result']['username']);
                    if (!empty($r['ok'])) $msg = '✅ Webhook चालू! बॉट: @' . ($me['result']['username'] ?? ''); else $err = 'Webhook नहीं लगा: ' . ($r['description'] ?? 'BOT_TOKEN जाँचें');
                    break;
            }
        }
    }
    if (!$A) {
        layout('Panel Login', '<div class="card gate"><div class="ic">🛡️</div><h1>Admin Panel</h1>' . ($err ? '<div class="al no">' . h($err) . '</div>' : '')
            . '<form method="post"><input type="hidden" name="a" value="login"><input type="hidden" name="c" value="' . h($_SESSION['c']) . '"><input type="password" name="pw" placeholder="पासवर्ड" autofocus required><button class="btn" style="width:100%">🚀 लॉगिन</button></form></div>', '', false);
        return;
    }
    if (isset($_GET['logfile'])) {
        header('Content-Type: text/plain; charset=utf-8'); header('Content-Disposition: attachment; filename=app.log');
        $lf = KG_LOGDIR . '/app.log'; if (is_file($lf)) readfile($lf); else echo 'no log yet';
        exit;
    }
    if (isset($_GET['csv'])) {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=keys.csv');
        $o = fopen('php://output', 'w'); fputcsv($o, ['code', 'duration_sec', 'price', 'max_devices', 'status', 'created', 'activated', 'expires', 'note']);
        foreach (all('SELECT * FROM keys ORDER BY id DESC') as $r) fputcsv($o, [$r['code'], $r['duration'], $r['price'], $r['max_dev'], kstat($r), ts($r['created_at']), ts($r['activated_at']), ts($r['expires_at']), $r['note']]);
        exit;
    }
    $t = $_GET['t'] ?? 'home'; $C = h($_SESSION['c']);
    $form = fn($a, $id, $label, $cls = '') => '<form method="post" style="display:inline"><input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="c" value="' . $C . '"><input type="hidden" name="id" value="' . $id . '"><button class="btn s ' . $cls . '">' . $label . '</button></form>';
    $tabs = ['home' => '📊 रिपोर्ट', 'keys' => '🔑 Keys', 'adm' => '🛡️ Admins', 'usr' => '👥 Users', 'ord' => '🛒 Orders', 'pln' => '💎 Plans', 'log' => '📜 Logs', 'set' => '⚙️ Settings'];
    $o = '<h1>🔑 ' . h(cfg('site_title', '', 'KeyGate')) . '</h1><div class="nav">';
    foreach ($tabs as $k => $v) $o .= '<a class="' . ($t === $k ? 'on' : '') . '" href="?panel&t=' . $k . '">' . $v . '</a>';
    $o .= '<a href="admin.php">🌐 Site Admin</a>';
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
        $ow = owner_id();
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
    } elseif ($t === 'log') {
        $lv = $_GET['lv'] ?? ''; $qs = trim($_GET['q'] ?? ''); $w = []; $wa = [];
        if (in_array($lv, ['INFO', 'WARN', 'ERROR'], true)) { $w[] = 'lvl=?'; $wa[] = $lv; }
        if ($qs !== '') { $w[] = '(act LIKE ? OR who LIKE ?)'; $wa[] = "%$qs%"; $wa[] = "%$qs%"; }
        $o .= '<div class="card"><h2>📜 Activity Logs (आख़िरी 300)</h2><form method="get"><input type="hidden" name="panel" value="1"><input type="hidden" name="t" value="log"><div class="two"><div><label>Level (INFO / WARN / ERROR)</label><input name="lv" value="' . h($lv) . '" placeholder="खाली = सब"></div><div><label>खोजें</label><input name="q" value="' . h($qs) . '" placeholder="🔍 login, key, file, error..."></div></div><button class="btn s">🔍 Filter</button></form> <a class="btn s g" href="?panel&logfile=1">⬇️ app.log</a> ' . $form('clrlog', 0, '🧹 Logs साफ़ करें', 'r') . '<div class="tw" style="margin-top:12px"><table><tr><th>समय</th><th>Level</th><th>कौन</th><th>क्या हुआ</th></tr>';
        foreach (all('SELECT * FROM logs' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT 300', $wa) as $r) $o .= '<tr><td>' . ts($r['t']) . '</td><td><span class="bd ' . (($r['lvl'] ?? '') === 'ERROR' ? 'revoked' : (($r['lvl'] ?? '') === 'WARN' ? 'unused' : 'active')) . '">' . h($r['lvl'] ?? 'INFO') . '</span></td><td>' . h($r['who']) . '</td><td>' . h($r['act']) . '</td></tr>';
        $o .= '</table></div></div>';
    } else {
        $tk = bot_token();
        $o .= '<div class="card"><h2>⚙️ Settings</h2><form method="post"><input type="hidden" name="a" value="save"><input type="hidden" name="c" value="' . $C . '">'
            . '<label>Bot Token ' . ($tk ? '(सेट है: ••••' . h(substr($tk, -5)) . ' — खाली छोड़ें तो वही रहेगा)' : '(@BotFather से लें)') . '</label><input name="bot_token" type="password" autocomplete="off">'
            . '<label>मालिक (Owner) की Telegram ID</label><input name="owner_id" value="' . h(owner_id()) . '">'
            . '<label>Key सही होने पर कौन-सा पेज खुले (URL या पाथ, जैसे index.php)</label><input name="target_url" value="' . h(cfg('target_url')) . '" placeholder="index.php">'
            . '<label>साइट का नाम</label><input name="site_title" value="' . h(cfg('site_title', '', 'KeyGate')) . '"><label>करेंसी चिन्ह</label><input name="currency" value="' . h(cur()) . '"><label>UPI ID (पेमेंट के लिए)</label><input name="upi" value="' . h(cfg('upi')) . '" placeholder="name@upi"><button class="btn">💾 सेव करें</button></form></div><div class="card"><h2>🔐 Panel पासवर्ड बदलें</h2><form method="post"><input type="hidden" name="a" value="chpw"><input type="hidden" name="c" value="' . $C . '"><input name="npw" type="password" minlength="8" placeholder="नया पासवर्ड (8+ अक्षर)" required><button class="btn">🔑 बदलें</button></form></div>'
            . '<div class="card"><h2>🤖 Bot कनेक्ट करें</h2><p>Token और Owner ID सेव करने के बाद यह बटन दबाएँ।</p><p>Webhook: <code>' . h(public_url()) . '/keygate.php?hook=1</code></p><p>Status: ' . (cfg('hook_done') ? '✅ जुड़ा हुआ' : '⏳ अभी नहीं जुड़ा') . '</p>' . $form('hook', 0, '🔗 Webhook सेट करें', 'g') . '</div>';
    }
    layout('KeyGate Panel', $o, '', false);
}

/* ---------- v2: Admin Master Key · ★ Star · Logging · Auto-setup · Bot से File Upload ---------- */
function owner_id() { return cfg('owner_id', 'TG_ADMIN_ID', KG_OWNER_ID); }
function bot_token() { return cfg('bot_token', 'BOT_TOKEN', KG_BOT_TOKEN); }

function public_url() {
    $u = getenv('APP_URL') ?: KG_APP_URL;
    $local = empty($_SERVER['HTTP_HOST']) || stripos($_SERVER['HTTP_HOST'], 'localhost') !== false || strpos($_SERVER['HTTP_HOST'], '127.0.0.1') !== false;
    if (!$u && !$local) {
        $onRailway = getenv('RAILWAY_PROJECT_ID') || getenv('RAILWAY_ENVIRONMENT') || getenv('RAILWAY_PUBLIC_DOMAIN');
        $u = (https() || $onRailway ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
    }
    if (!$u && getenv('RAILWAY_PUBLIC_DOMAIN')) $u = 'https://' . getenv('RAILWAY_PUBLIC_DOMAIN');
    if (!$u) { try { $u = cfg('site_url'); } catch (Throwable $e) { $u = ''; } }
    if ($u && !preg_match('~^https?://~i', $u)) $u = 'https://' . $u;
    return rtrim((string)$u, '/');
}

function kg_sess_path() {
    $d = dirname(KG_DB) . '/sessions';
    if (!is_dir($d)) @mkdir($d, 0770, true);
    if (is_dir($d) && is_writable($d) && session_status() === PHP_SESSION_NONE) ini_set('session.save_path', $d);
}

function kg_notify($text, $kb = null) {
    $o = owner_id();
    if (!$o) return;
    try { say($o, $text, $kb); } catch (Throwable $e) { klog('tg', 'notify fail: ' . $e->getMessage(), 'WARN'); }
}

/* ----- Admin master key / password ----- */
function admin_passes() {
    $o = [];
    foreach ([KG_ADMIN_PASS, (string)getenv('ADMIN_PASSWORD'), (string)getenv('KEYGATE_PASSWORD')] as $x) if ($x !== '') $o[] = $x;
    return array_values(array_unique($o));
}
function is_master($in) {
    $n = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$in));
    if ($n === '') return false;
    foreach (admin_passes() as $p) if (hash_equals(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $p)), $n)) return true;
    return false;
}
function admin_ok() {
    $t = $_COOKIE['kg_a'] ?? '';
    return $t !== '' && (bool)one('SELECT 1 FROM admin_sess WHERE token=? AND t>?', [$t, time() - 2592000]);
}
function admin_grant($fs = true) {
    $tok = bin2hex(random_bytes(24)); $now = time();
    q('DELETE FROM admin_sess WHERE t<?', [$now - 2592000]);
    q('INSERT INTO admin_sess(token,ip,ua,t) VALUES(?,?,?,?)', [$tok, ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), $now]);
    setcookie('kg_a', $tok, ['expires' => $now + 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => https()]);
    $_COOKIE['kg_a'] = $tok;
    if ($fs) kg_fs_login();
    klog('admin', 'Admin access मिला · ' . ip(), 'WARN');
    kg_notify("🔔 <b>Admin login हुआ</b>\n🌐 IP: <code>" . h(ip()) . "</code>\n🕒 " . ts(time()));
}
function kg_admin_revoke() {
    $t = $_COOKIE['kg_a'] ?? '';
    if ($t === '') return;
    try { q('DELETE FROM admin_sess WHERE token=?', [$t]); } catch (Throwable $e) {}
    setcookie('kg_a', '', ['expires' => time() - 3600, 'path' => '/']);
    unset($_COOKIE['kg_a']);
}
/* FileShare site में Admin user को सीधे login करा देता है */
function kg_fs_login() {
    try {
        require_once __DIR__ . '/config.php';
        startSecureSession();
        $u = ensureAdminUser();
        if ($u) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$u['id'];
            $_SESSION['username'] = $u['username'];
        } else {
            klog('admin', 'FileShare admin user नहीं मिला (email/username conflict?)', 'ERROR');
        }
    } catch (Throwable $e) { klog('admin', 'FileShare admin login fail: ' . $e->getMessage(), 'ERROR'); }
}

/* ----- ★ Star (नीचे 2 बार टैप → Admin Password) ----- */
function kg_star_html() {
    return '<div style="position:fixed;left:0;right:0;bottom:4px;text-align:center;z-index:99998;pointer-events:none"><span id="kgst" style="pointer-events:auto;display:inline-block;padding:10px 26px;font-size:20px;line-height:1;color:#fff;opacity:.3;cursor:default;user-select:none;-webkit-user-select:none;-webkit-tap-highlight-color:transparent;touch-action:manipulation">&#9733;</span></div>'
        . '<div id="kgm" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.75);z-index:99999;align-items:center;justify-content:center;padding:18px"><form method="post" action="keygate.php" autocomplete="off" style="background:#1c1c2b;color:#fff;border-radius:16px;padding:22px;width:100%;max-width:340px;text-align:center;font-family:sans-serif;box-shadow:0 10px 40px rgba(0,0,0,.5)"><div style="font-size:30px">&#128737;&#65039;</div><h3 style="margin:6px 0 14px;font-size:18px">Admin Access</h3><input type="hidden" name="star" value="1"><input type="password" name="pw" placeholder="Admin Password" required style="width:100%;padding:12px;border-radius:10px;border:1px solid #555;background:#0e0e18;color:#fff;font-size:16px;box-sizing:border-box"><button type="submit" style="width:100%;margin-top:12px;padding:12px;border:0;border-radius:10px;background:#6c5ce7;color:#fff;font-size:16px;font-weight:700;cursor:pointer">&#128275; Open</button><div id="kgx" style="margin-top:12px;font-size:13px;opacity:.65;cursor:pointer">&#10006; Close</div></form></div>'
        . '<script>(function(){var s=document.getElementById("kgst"),m=document.getElementById("kgm"),x=document.getElementById("kgx"),l=0;if(!s||!m)return;s.addEventListener("click",function(){var n=Date.now();if(n-l<500){l=0;m.style.display="flex";var i=m.querySelector("input[name=pw]");setTimeout(function(){if(i)i.focus()},60)}else{l=n}});x.addEventListener("click",function(){m.style.display="none"});})();</script>';
}

/* ----- Webhook auto-setup + boot ----- */
function kg_autohook($force = false) {
    $t = bot_token(); $u = public_url();
    if (!$t || !$u) return null;
    $want = md5($t . '|' . $u . '|' . cfg('hook_secret'));
    if (!$force) {
        if (cfg('hook_done') === $want) return true;
        if (time() - (int)cfg('hook_try', '', 0) < 60) return false;
    }
    setcfg('hook_try', (string)time());
    $r = tg('setWebhook', ['url' => $u . '/keygate.php?hook=1', 'secret_token' => cfg('hook_secret'), 'allowed_updates' => ['message', 'callback_query']]);
    $me = !empty($r['ok']) ? tg('getMe') : null;
    if (!empty($me['result']['username'])) setcfg('bot_user', $me['result']['username']);
    if (!empty($r['ok'])) { setcfg('hook_done', $want); klog('boot', 'Webhook set ✅ → ' . $u . ' · @' . ($me['result']['username'] ?? '?')); return true; }
    klog('boot', 'Webhook FAIL: ' . ($r['description'] ?? 'BOT_TOKEN जाँचें'), 'ERROR');
    return false;
}
function boot_cli() {
    try { require_once __DIR__ . '/config.php'; ensureAdminUser(); } catch (Throwable $e) { klog('boot', 'FileShare DB init fail: ' . $e->getMessage(), 'ERROR'); }
    db();
    if (!cfg('hook_secret')) setcfg('hook_secret', bin2hex(random_bytes(16)));
    $u = public_url(); $tk = bot_token();
    klog('boot', 'Server start · url=' . ($u ?: '(अभी पता नहीं)') . ' · bot=' . ($tk ? 'token set' : 'TOKEN NAHI') . ' · owner=' . (owner_id() ?: 'SET NAHI'));
    if (!$tk) { klog('boot', 'BOT_TOKEN नहीं मिला: keygate.php में KG_BOT_TOKEN या Railway Variable BOT_TOKEN डालें', 'WARN'); return; }
    $ok = $u ? kg_autohook(true) : false;
    if (!owner_id()) { klog('boot', 'Owner ID सेट नहीं (KG_OWNER_ID / TG_ADMIN_ID) — notification नहीं गया', 'WARN'); return; }
    kg_notify("🚀 <b>Website start हो गई</b>\n🌐 " . ($u ?: 'URL अभी पता नहीं (Railway में Domain generate करें)') . "\n🤖 Bot: " . ($ok ? '✅ connected' : '⏳ जुड़ रहा है — Logs देखें') . "\n\n/start भेजें → Admin Menu।\n(Key बनाने के लिए: 🔑 Key Generate)");
}

/* ----- FileShare DB (SQLite3) + admin user ----- */
function kg_fs() {
    require_once __DIR__ . '/config.php';
    return [getDB(), ensureAdminUser()];
}
function kg_safe_name($n) {
    $n = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$n));
    $n = trim($n, '._');
    return $n !== '' ? mb_substr($n, 0, 100) : 'file';
}
function kg_purge_dangerous($dir) {
    if (!is_dir($dir)) return 0;
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f->isFile() && preg_match('/\.(php[0-9]*|phtml|phar|pht|phps|cgi|pl|py|sh|htaccess)$/i', $f->getFilename())) { @unlink($f->getPathname()); $n++; }
    }
    return $n;
}

/* ----- Bot से File भेजो → Website पर जुड़ जाए ----- */
function kg_has_file($m) {
    foreach (['document', 'photo', 'video', 'audio', 'voice', 'video_note', 'animation'] as $k) if (!empty($m[$k])) return true;
    return false;
}
function on_file($c, $id, $m) {
    ignore_user_abort(true); @set_time_limit(300);
    $f = null; $name = ''; $kind = '';
    if (!empty($m['document'])) { $f = $m['document']; $name = $f['file_name'] ?? ''; }
    elseif (!empty($m['photo'])) { $ph = $m['photo']; $f = end($ph); $name = 'photo_' . time() . '.jpg'; $kind = 'images'; }
    elseif (!empty($m['video'])) { $f = $m['video']; $name = $f['file_name'] ?? ('video_' . time() . '.mp4'); $kind = 'video'; }
    elseif (!empty($m['animation'])) { $f = $m['animation']; $name = $f['file_name'] ?? ('anim_' . time() . '.mp4'); $kind = 'video'; }
    elseif (!empty($m['video_note'])) { $f = $m['video_note']; $name = 'note_' . time() . '.mp4'; $kind = 'video'; }
    elseif (!empty($m['audio'])) { $f = $m['audio']; $name = $f['file_name'] ?? (($f['title'] ?? 'audio') . '.mp3'); $kind = 'audio'; }
    elseif (!empty($m['voice'])) { $f = $m['voice']; $name = 'voice_' . time() . '.ogg'; $kind = 'audio'; }
    if (!$f || empty($f['file_id'])) return;
    if (!empty($f['file_size']) && $f['file_size'] > 20 * 1048576) {
        say($c, '❌ Telegram bot सिर्फ़ 20MB तक की फ़ाइल ले सकता है। बड़ी फ़ाइल वेबसाइट के Upload पेज से डालें।');
        klog('bot', 'file too big: ' . $f['file_size'], 'WARN');
        return;
    }
    $name = kg_safe_name($name);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($ext, ['php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php7', 'php8', 'htaccess', 'cgi', 'pl', 'py', 'sh'], true)) { $name .= '.txt'; $ext = 'txt'; }
    $cap = trim($m['caption'] ?? '');
    $site = null;
    if (preg_match('/^site\s+([A-Za-z0-9-]{2,40})/i', $cap, $mm) && in_array($ext, ['zip', 'html', 'htm'], true)) $site = strtolower($mm[1]);
    if ($kind === '') {
        if ($ext === 'apk') $kind = 'apk';
        elseif (in_array($ext, ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'aac', 'opus'], true)) $kind = 'audio';
        elseif (in_array($ext, ['mp4', 'mkv', 'webm', 'mov', 'avi', '3gp'], true)) $kind = 'video';
        elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) $kind = 'images';
        else $kind = 'files';
    }
    say($c, '⏳ फ़ाइल वेबसाइट पर डाल रहा हूँ...');
    $r = tg('getFile', ['file_id' => $f['file_id']]);
    if (empty($r['result']['file_path'])) { say($c, '❌ फ़ाइल नहीं मिली: ' . h($r['description'] ?? 'Telegram error')); klog('bot', 'getFile fail ' . $name, 'ERROR'); return; }
    $dir = __DIR__ . '/uploads/' . ($site ? 'tmp' : $kind);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $stored = bin2hex(random_bytes(8)) . '.' . ($ext !== '' ? $ext : 'bin');
    $target = $dir . '/' . $stored;
    $fp = @fopen($target, 'wb');
    if (!$fp) { say($c, '❌ सर्वर पर फ़ाइल लिख नहीं पाया (permission/volume जाँचें)'); klog('bot', 'cannot write ' . $target, 'ERROR'); return; }
    $ch = curl_init('https://api.telegram.org/file/bot' . bot_token() . '/' . $r['result']['file_path']);
    curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 240, CURLOPT_FOLLOWLOCATION => 1]);
    $ok = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fp);
    if (!$ok || $http !== 200 || !filesize($target)) { @unlink($target); say($c, '❌ डाउनलोड फेल (HTTP ' . $http . ')'); klog('bot', 'download fail http=' . $http, 'ERROR'); return; }
    $size = (int)filesize($target);
    try { [$db, $adm] = kg_fs(); } catch (Throwable $e) { @unlink($target); say($c, '❌ Database error'); klog('bot', 'fs db: ' . $e->getMessage(), 'ERROR'); return; }
    if (!$adm) { @unlink($target); say($c, '❌ Website का admin user नहीं मिला'); klog('bot', 'admin user missing', 'ERROR'); return; }
    $uid = (int)$adm['id'];

    if ($site) {
        $st = $db->prepare('SELECT id FROM websites WHERE site_name = :s');
        $st->bindValue(':s', $site, SQLITE3_TEXT);
        if ($st->execute()->fetchArray()) { @unlink($target); say($c, '❌ यह site नाम पहले से है: <code>' . h($site) . '</code>'); return; }
        $sd = __DIR__ . '/uploads/websites/' . $uid . '/' . $site;
        if (!is_dir($sd)) @mkdir($sd, 0775, true);
        if ($ext === 'zip') {
            $z = class_exists('ZipArchive') ? new ZipArchive() : null;
            if (!$z || $z->open($target) !== true) { @unlink($target); say($c, '❌ ZIP खुल नहीं पाई (zip extension / फ़ाइल जाँचें)'); klog('bot', 'zip open fail', 'ERROR'); return; }
            $z->extractTo($sd); $z->close(); kg_purge_dangerous($sd); @unlink($target);
        } else {
            @rename($target, $sd . '/index.html');
        }
        $url = public_url() . '/view_site.php/' . $uid . '/' . $site . '/';
        $st = $db->prepare('INSERT INTO websites (user_id, site_name, site_url) VALUES (:u, :n, :l)');
        $st->bindValue(':u', $uid, SQLITE3_INTEGER); $st->bindValue(':n', $site, SQLITE3_TEXT); $st->bindValue(':l', $url, SQLITE3_TEXT);
        $st->execute();
        klog('bot', 'Website add: ' . $site . ' by ' . $id);
        $kb = [[b('📁 Files', 'files'), b('⬅️ Menu', 'menu')]];
        if (strpos($url, 'http') === 0) array_unshift($kb, [['text' => '🌐 Site खोलें', 'url' => $url]]);
        say($c, "✅ <b>Website बन गई</b>\n🔗 <code>" . h($url) . '</code>', $kb);
        return;
    }

    $link = public_url() . '/download.php?file=' . $stored . '&type=' . $kind . '&name=' . rawurlencode($name);
    $st = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:u, :t, :o, :s, :z, :l)');
    $st->bindValue(':u', $uid, SQLITE3_INTEGER); $st->bindValue(':t', $kind, SQLITE3_TEXT); $st->bindValue(':o', $name, SQLITE3_TEXT);
    $st->bindValue(':s', $stored, SQLITE3_TEXT); $st->bindValue(':z', $size, SQLITE3_INTEGER); $st->bindValue(':l', $link, SQLITE3_TEXT);
    $st->execute();
    klog('bot', 'File add: ' . $name . ' (' . formatFileSize($size) . ') → ' . $kind . ' · by ' . $id);
    $kb = [[b('📁 Files', 'files'), b('⬅️ Menu', 'menu')]];
    if (strpos($link, 'http') === 0) array_unshift($kb, [['text' => '⬇️ Open / Download', 'url' => $link]]);
    say($c, "✅ <b>फ़ाइल वेबसाइट पर जुड़ गई</b>\n📄 " . h($name) . "\n📦 " . formatFileSize($size) . ' · ' . h($kind) . "\n\n🔗 <code>" . h($link) . '</code>', $kb);
}
function files_text() {
    try { [$db] = kg_fs(); } catch (Throwable $e) { return '❌ Database error'; }
    $r = $db->query('SELECT original_name,file_type,file_size,downloads,download_link FROM files ORDER BY id DESC LIMIT 10');
    $o = "📁 <b>आख़िरी Files</b>\n"; $n = 0;
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) {
        $n++;
        $o .= "\n" . $n . '. ' . h($x['original_name']) . ' · ' . h($x['file_type']) . ' · ' . formatFileSize((int)$x['file_size']) . ' · ⬇️ ' . (int)$x['downloads'] . "\n<code>" . h($x['download_link']) . '</code>';
    }
    return $n ? $o . "\n\n➕ नई फ़ाइल जोड़ने के लिए बॉट को सीधे फ़ाइल भेजें।" : "📁 अभी कोई फ़ाइल नहीं है।\n\nबॉट को कोई भी फ़ाइल / APK / Video / Audio / Photo भेजें — वह वेबसाइट पर जुड़ जाएगी।\n(Website बनाने के लिए ZIP/HTML भेजें और caption में लिखें: <code>site नाम</code>)";
}
function logs_text() {
    $f = KG_LOGDIR . '/app.log';
    if (!is_file($f)) return '📜 अभी कोई log नहीं है।';
    $l = array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -20);
    $t = implode("\n", array_map(fn($x) => mb_substr($x, 0, 160), $l));
    return "📜 <b>आख़िरी Logs</b>\n<pre>" . h($t) . '</pre>';
}

/* ---------- run ---------- */
if (KG_MAIN) {
    if (PHP_SAPI === 'cli') boot_cli();
    elseif (isset($_GET['hook'])) hook();
    elseif (isset($_GET['buy'])) shop();
    elseif (isset($_GET['panel'])) panel();
    else gate();
}
