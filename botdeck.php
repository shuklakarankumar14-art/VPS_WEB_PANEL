<?php
require_once 'config.php';
requireLogin();
$UID = getCurrentUserId(); $ADM = isAdmin(); $ME = getCurrentUsername();
$BD = rtrim(getenv('BOTDECK_DIR') ?: dirname(getenv('DB_FILE') ?: (__DIR__ . '/data/x')) . '/botdeck', '/');
foreach (['meta', 'queue', 'inbox', 'state', 'logs'] as $x) if (!is_dir("$BD/$x")) @mkdir("$BD/$x", 0770, true);
define('BD_MAX', (int)(getenv('BOTDECK_MAX') ?: 3));

function bh($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function bd_id_ok($i) { return is_string($i) && preg_match('/^b[0-9a-f]{8}$/', $i) === 1; }
function bd_get($i) {
    global $BD; if (!bd_id_ok($i)) return null;
    $f = "$BD/meta/$i.json"; if (!is_file($f)) return null;
    return json_decode((string)file_get_contents($f), true) ?: null;
}
function bd_put($m) { global $BD; file_put_contents("$BD/meta/{$m['id']}.json", json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX); }
function bd_can($m) { global $UID, $ADM; return $m && ($ADM || (int)$m['owner'] === (int)$UID); }
function bd_everyone() {
    global $BD; $o = [];
    foreach (glob("$BD/meta/b*.json") ?: [] as $f) { $m = json_decode((string)file_get_contents($f), true); if ($m) $o[] = $m; }
    usort($o, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
    return $o;
}
function bd_mine() { return array_values(array_filter(bd_everyone(), fn($m) => bd_can($m))); }
function bd_state($i) {
    global $BD; $f = "$BD/state/$i.json";
    $s = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    return $s + ['status' => 'stopped', 'pid' => 0, 'started' => 0, 'msg' => ''];
}
function bd_cmd($op, $i) {
    global $BD;
    file_put_contents("$BD/queue/" . sprintf('%.6f', microtime(true)) . "-$op-" . bin2hex(random_bytes(3)) . '.json', json_encode(['op' => $op, 'id' => $i]));
}
function bd_next_uid() {
    global $BD; $fp = fopen("$BD/counter", 'c+'); flock($fp, LOCK_EX);
    $n = (int)stream_get_contents($fp) + 1; ftruncate($fp, 0); rewind($fp); fwrite($fp, (string)$n); flock($fp, LOCK_UN); fclose($fp);
    return 20000 + $n;
}
function bd_tg($tok, $m) {
    $ch = curl_init("https://api.telegram.org/bot$tok/$m");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8]);
    $r = curl_exec($ch); curl_close($ch);
    return $r ? json_decode($r, true) : null;
}
function bd_check_token($tok) {
    if (!preg_match('/^\d{6,12}:[A-Za-z0-9_-]{30,}$/', $tok)) return [false, 'Token का फॉर्मेट गलत है (BotFather वाला पूरा Token डालें)'];
    $r = bd_tg($tok, 'getMe');
    if ($r === null) return [true, ''];
    if (empty($r['ok'])) return [false, 'Telegram कहता है यह Token गलत है'];
    return [true, $r['result']['username'] ?? ''];
}
function bd_token_used($tok, $except = '') {
    foreach (bd_everyone() as $m) if ($m['id'] !== $except && hash_equals((string)$m['token'], $tok)) return true;
    return false;
}
function bd_parse_env($t) {
    $o = [];
    foreach (preg_split('/\r?\n/', (string)$t) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#' || strpos($l, '=') === false) continue;
        [$k, $v] = explode('=', $l, 2); $k = trim($k);
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $k)) $o[$k] = mb_substr(trim($v), 0, 500);
    }
    return $o;
}
function bd_stage($i, $name, $content, $kind, $req) {
    global $BD; $dir = "$BD/inbox/$i";
    if (is_dir($dir)) { foreach (glob("$dir/*") ?: [] as $f) @unlink($f); } else mkdir($dir, 0770, true);
    file_put_contents("$dir/$name", $content);
    file_put_contents("$dir/deploy.json", json_encode(['kind' => $kind, 'name' => $name, 'req' => $req], JSON_UNESCAPED_UNICODE));
    bd_cmd('deploy', $i);
}
function bd_label($s) {
    $map = ['running' => ['🟢 Running', 'ok'], 'starting' => ['🟡 Starting', 'wait'], 'restarting' => ['🟡 Restarting', 'wait'], 'installing' => ['🟡 Installing', 'wait'], 'deploying' => ['🟡 Deploying', 'wait'], 'stopped' => ['⚪ Stopped', 'off'], 'crashed' => ['🔴 Crashed', 'bad'], 'failed' => ['🔴 Failed', 'bad']];
    return $map[$s] ?? ['⚪ ' . $s, 'off'];
}
function bd_uptime($st) {
    if ($st['status'] !== 'running' || !$st['started']) return '—';
    $s = max(0, time() - (int)$st['started']);
    return $s >= 86400 ? intdiv($s, 86400) . ' दिन ' . intdiv($s % 86400, 3600) . ' घंटे' : ($s >= 3600 ? intdiv($s, 3600) . ' घंटे ' . intdiv($s % 3600, 60) . ' मिनट' : ($s >= 60 ? intdiv($s, 60) . ' मिनट' : $s . ' सेकंड'));
}
function bd_tail($i, $max = 60000) {
    global $BD; $f = "$BD/logs/$i.log"; if (!is_file($f)) return '';
    $sz = filesize($f); $fp = fopen($f, 'rb'); if ($sz > $max) fseek($fp, -$max, SEEK_END);
    $t = stream_get_contents($fp); fclose($fp);
    return $sz > $max ? preg_replace('/^[^\n]*\n/', '', $t, 1) : $t;
}
function bd_template() {
    return <<<'PY'
import os, json, time, urllib.request

TOKEN = os.environ["BOT_TOKEN"]
ADMIN = os.environ.get("ADMIN_ID", "")
API = "https://api.telegram.org/bot" + TOKEN + "/"

def call(method, **p):
    req = urllib.request.Request(API + method, json.dumps(p).encode(), {"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.load(r)

def send(chat, text):
    call("sendMessage", chat_id=chat, text=text)

started = time.time()
offset = 0
print("Bot चालू: @" + call("getMe")["result"]["username"], flush=True)
while True:
    try:
        for u in call("getUpdates", offset=offset, timeout=30).get("result", []):
            offset = u["update_id"] + 1
            m = u.get("message") or {}
            text = (m.get("text") or "").strip()
            chat = m.get("chat", {}).get("id")
            if not text or not chat:
                continue
            print("msg from", chat, ":", text[:50], flush=True)
            if text.startswith("/start"):
                send(chat, "👋 नमस्ते! मैं आपका Bot हूँ।\n/id · /ping · /help")
            elif text == "/id":
                send(chat, "🆔 आपकी ID: %s" % chat)
            elif text == "/ping":
                send(chat, "🏓 pong")
            elif text == "/admin" and str(chat) == ADMIN:
                send(chat, "⏱ चल रहा: %d सेकंड" % (time.time() - started))
            else:
                send(chat, "आपने लिखा: " + text)
    except Exception as e:
        print("error:", e, flush=True)
        time.sleep(5)
PY;
}
function bd_go($u, $msg = '', $err = false) { $_SESSION['bd_f'] = [$msg, $err]; header('Location: ' . $u); exit; }

/* ---------- JSON API (live logs / status) ---------- */
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_GET['api'] === 'list') {
        $o = [];
        foreach (bd_mine() as $m) { $st = bd_state($m['id']); [$lb, $cl] = bd_label($st['status']); $o[$m['id']] = ['label' => $lb, 'cls' => $cl, 'up' => bd_uptime($st)]; }
        echo json_encode($o); exit;
    }
    $m = bd_get($_GET['id'] ?? '');
    if (!bd_can($m)) { http_response_code(404); echo '{}'; exit; }
    $st = bd_state($m['id']); [$lb, $cl] = bd_label($st['status']);
    echo json_encode(['log' => bd_tail($m['id']), 'label' => $lb, 'cls' => $cl, 'up' => bd_uptime($st), 'msg' => $st['msg']], JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) bd_go('botdeck.php', 'Session खत्म हो गया, दोबारा कोशिश करें', true);
    $a = $_POST['a'] ?? ''; $id = (string)($_POST['id'] ?? '');
    if ($a === 'create') {
        $name = mb_substr(trim($_POST['name'] ?? ''), 0, 30) ?: 'My Bot';
        $tok = trim($_POST['token'] ?? ''); $adm = preg_replace('/\D/', '', $_POST['admin_id'] ?? '');
        if (!$ADM && count(bd_mine()) >= BD_MAX) bd_go('botdeck.php', 'आप अधिकतम ' . BD_MAX . ' Bots बना सकते हैं', true);
        [$ok, $un] = bd_check_token($tok); if (!$ok) bd_go('botdeck.php', $un, true);
        if (bd_token_used($tok)) bd_go('botdeck.php', 'यह Token पहले से किसी Bot में लगा है', true);
        $i = 'b' . bin2hex(random_bytes(4));
        $m = ['id' => $i, 'owner' => $UID, 'owner_name' => $ME, 'name' => $name, 'token' => $tok, 'username' => $un, 'admin_id' => $adm, 'env' => [], 'entry' => 'bot.py', 'desired' => 'stopped', 'uid' => bd_next_uid(), 'created' => time()];
        bd_put($m);
        if (!empty($_POST['tpl'])) bd_stage($i, 'bot.py', bd_template(), 'py', '');
        if (function_exists('owner_say')) owner_say("🤖 <b>नया Bot host हुआ</b>\n" . bh($name) . ($un ? ' @' . bh($un) : '') . "\n👤 " . bh($ME));
        bd_go('botdeck.php?bot=' . $i, '✅ Bot बन गया' . (!empty($_POST['tpl']) ? ' — Template deploy हो रहा है, फिर ▶ Start दबाएँ' : ' — अब Deploy टैब से कोड डालें'));
    }
    $m = bd_get($id);
    if (!bd_can($m)) bd_go('botdeck.php', 'Bot नहीं मिला', true);
    $back = 'botdeck.php?bot=' . $id; $running = $m['desired'] === 'running';
    switch ($a) {
        case 'start': bd_tg($m['token'], 'deleteWebhook'); $m['desired'] = 'running'; bd_put($m); bd_cmd('start', $id); bd_go($back . '&tab=logs', '▶️ Start भेज दिया');
        case 'stop': $m['desired'] = 'stopped'; bd_put($m); bd_cmd('stop', $id); bd_go($back, '⏹ Stop भेज दिया');
        case 'restart': bd_tg($m['token'], 'deleteWebhook'); $m['desired'] = 'running'; bd_put($m); bd_cmd('restart', $id); bd_go($back . '&tab=logs', '🔄 Restart भेज दिया');
        case 'delete': bd_cmd('delete', $id); @unlink("$BD/meta/$id.json"); bd_go('botdeck.php', '🗑️ Bot हटा दिया');
        case 'clearlogs': @file_put_contents("$BD/logs/$id.log", ''); bd_go($back . '&tab=logs', '🧹 Logs साफ़');
        case 'save':
            $m['name'] = mb_substr(trim($_POST['name'] ?? ''), 0, 30) ?: $m['name'];
            $m['admin_id'] = preg_replace('/\D/', '', $_POST['admin_id'] ?? '');
            $en = trim($_POST['entry'] ?? 'bot.py');
            if (preg_match('/^[\w.\/-]+\.py$/', $en) && strpos($en, '..') === false) $m['entry'] = $en;
            $tok = trim($_POST['token'] ?? '');
            if ($tok !== '' && $tok !== $m['token']) {
                [$ok, $un] = bd_check_token($tok); if (!$ok) bd_go($back . '&tab=settings', $un, true);
                if (bd_token_used($tok, $id)) bd_go($back . '&tab=settings', 'यह Token पहले से किसी Bot में लगा है', true);
                $m['token'] = $tok; $m['username'] = $un;
            }
            bd_put($m); if ($running) bd_cmd('restart', $id);
            bd_go($back . '&tab=settings', '✅ सेव हुआ' . ($running ? ' — Bot restart हो रहा है' : ''));
        case 'vars':
            $m['env'] = bd_parse_env($_POST['vars'] ?? ''); bd_put($m); if ($running) bd_cmd('restart', $id);
            bd_go($back . '&tab=vars', '✅ Variables सेव हुए' . ($running ? ' — Bot restart हो रहा है' : ''));
        case 'deploy':
            $mode = $_POST['mode'] ?? ''; $req = trim($_POST['req'] ?? '');
            if ($mode === 'tpl') { bd_stage($id, 'bot.py', bd_template(), 'py', $req); $m['entry'] = 'bot.py'; bd_put($m); bd_go($back . '&tab=logs', '📦 Template deploy हो रहा है'); }
            if ($mode === 'code') {
                $code = (string)($_POST['code'] ?? '');
                if (trim($code) === '' || strlen($code) > 2000000) bd_go($back . '&tab=deploy', 'कोड खाली है या बहुत बड़ा है', true);
                bd_stage($id, 'bot.py', $code, 'py', $req); $m['entry'] = 'bot.py'; bd_put($m); bd_go($back . '&tab=logs', '📦 Deploy हो रहा है');
            }
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 20 * 1048576) bd_go($back . '&tab=deploy', 'फाइल अपलोड नहीं हुई (अधिकतम 20 MB)', true);
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); $data = file_get_contents($f['tmp_name']);
            if ($ext === 'zip') {
                if (substr($data, 0, 2) !== 'PK') bd_go($back . '&tab=deploy', 'यह सही ZIP नहीं है', true);
                bd_stage($id, 'upload.zip', $data, 'zip', $req);
            } elseif ($ext === 'py') {
                $nm = preg_replace('/[^A-Za-z0-9_.-]/', '_', basename($f['name']));
                bd_stage($id, $nm, $data, 'py', $req); $m['entry'] = $nm; bd_put($m);
            } else bd_go($back . '&tab=deploy', 'सिर्फ़ .py या .zip फाइल चलेगी', true);
            bd_go($back . '&tab=logs', '📦 Deploy हो रहा है');
        default: bd_go($back, '', false);
    }
}

$flash = $_SESSION['bd_f'] ?? null; unset($_SESSION['bd_f']);
$csrf = csrfToken(); $bid = $_GET['bot'] ?? ''; $B = $bid !== '' ? bd_get($bid) : null;
if ($bid !== '' && !bd_can($B)) { $B = null; }
$tab = in_array($_GET['tab'] ?? '', ['logs', 'deploy', 'vars', 'settings'], true) ? $_GET['tab'] : 'logs';
function bd_btn($a, $id, $label, $cls = '', $confirm = '') {
    global $csrf;
    return '<form method="post" style="display:inline"' . ($confirm ? ' onsubmit="return confirm(\'' . bh($confirm) . '\')"' : '') . '><input type="hidden" name="csrf_token" value="' . bh($csrf) . '"><input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="id" value="' . bh($id) . '"><button class="b ' . $cls . '">' . $label . '</button></form>';
}
?>
<!DOCTYPE html>
<html lang="hi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>🤖 Telegram Bot Hosting</title>
<style>
:root{color-scheme:dark;--bg:#0d0f14;--c:#161a23;--c2:#1d2230;--bd:#2a3042;--t:#e8ecf4;--m:#8d97ad;--ac:#7c5cff}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(1000px 500px at 80% -10%,#2b1f5c55,transparent),var(--bg);color:var(--t);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
.w{max-width:900px;margin:0 auto;padding:14px}a{color:#9ab4ff;text-decoration:none}
.top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:14px}.top h1{font-size:1.25rem;margin:0}
.card{background:var(--c);border:1px solid var(--bd);border-radius:16px;padding:16px;margin-bottom:14px;animation:up .4s both}@keyframes up{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
.bot{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}.bot h3{margin:0;font-size:1.05rem}.m{color:var(--m);font-size:.82rem}
.pill{display:inline-block;padding:3px 10px;border-radius:99px;font-size:.78rem;font-weight:600;background:#2a3042}.pill.ok{background:#12351f;color:#5af08a}.pill.wait{background:#3a3010;color:#ffd75a}.pill.bad{background:#3d1519;color:#ff7a85}.pill.off{background:#232838;color:#aab3c8}
.b{background:var(--ac);color:#fff;border:0;border-radius:10px;padding:8px 14px;font:inherit;font-weight:600;cursor:pointer}.b.g{background:#1f8f4e}.b.r{background:#c2394a}.b.n{background:#2a3042}.b:active{transform:scale(.97)}
input,textarea,select{width:100%;background:#0f121a;color:var(--t);border:1px solid var(--bd);border-radius:10px;padding:10px;font:inherit;margin:4px 0 10px}textarea{min-height:130px;font-family:ui-monospace,Menlo,monospace;font-size:.85rem}label{font-size:.82rem;color:var(--m)}
.tabs{display:flex;gap:6px;overflow-x:auto;margin:12px 0;padding-bottom:4px}.tabs a{white-space:nowrap;padding:8px 14px;border-radius:10px;background:var(--c2);color:var(--m);font-weight:600}.tabs a.on{background:var(--ac);color:#fff}
pre#lg{background:#07080c;border:1px solid var(--bd);border-radius:12px;padding:12px;height:52vh;overflow:auto;white-space:pre-wrap;word-break:break-word;font:12.5px/1.45 ui-monospace,Menlo,monospace;color:#c8f7d0;margin:0}
.f{padding:10px 14px;border-radius:12px;margin-bottom:12px;background:#12351f;color:#8dffb0}.f.e{background:#3d1519;color:#ffb0b8}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.two{display:grid;grid-template-columns:1fr 1fr;gap:10px}@media(max-width:560px){.two{grid-template-columns:1fr}}
</style></head><body><div class="w">
<div class="top"><h1>🤖 Telegram Bot Hosting</h1><div class="row"><?php if ($B): ?><a href="botdeck.php">⬅ सभी Bots</a><?php endif; ?><a href="dashboard.php">🏠 Dashboard</a></div></div>
<?php if ($flash && $flash[0] !== ''): ?><div class="f<?= $flash[1] ? ' e' : '' ?>"><?= bh($flash[0]) ?></div><?php endif; ?>

<?php if (!$B): ?>
  <?php $mine = bd_mine(); ?>
  <?php foreach ($mine as $m): $st = bd_state($m['id']); [$lb, $cl] = bd_label($st['status']); ?>
    <a class="card bot" href="botdeck.php?bot=<?= bh($m['id']) ?>" style="display:flex;color:inherit">
      <div><h3>🤖 <?= bh($m['name']) ?> <?= $m['username'] ? '<span class="m">@' . bh($m['username']) . '</span>' : '' ?></h3>
      <div class="m"><?= $ADM ? '👤 ' . bh($m['owner_name'] ?? '') . ' · ' : '' ?>चल रहा: <span data-up="<?= bh($m['id']) ?>"><?= bh(bd_uptime($st)) ?></span></div></div>
      <span class="pill <?= $cl ?>" data-id="<?= bh($m['id']) ?>"><?= $lb ?></span>
    </a>
  <?php endforeach; ?>
  <?php if (!$mine): ?><div class="card m">अभी कोई Bot नहीं है। नीचे से अपना पहला Bot बनाएँ 👇</div><?php endif; ?>
  <div class="card"><h3 style="margin-top:0">➕ नया Bot Deploy करें</h3>
    <form method="post"><input type="hidden" name="csrf_token" value="<?= bh($csrf) ?>"><input type="hidden" name="a" value="create">
      <label>Bot का नाम</label><input name="name" placeholder="My Bot" maxlength="30">
      <label>Bot Token (@BotFather से)</label><input name="token" placeholder="123456789:AA..." autocomplete="off" required>
      <label>आपकी (Admin) Telegram ID</label><input name="admin_id" inputmode="numeric" placeholder="123456789">
      <label style="display:flex;gap:8px;align-items:center;color:var(--t)"><input type="checkbox" name="tpl" value="1" checked style="width:auto;margin:0"> ✨ तैयार Starter Bot कोड डालो (बाद में बदल सकते हैं)</label>
      <div style="margin-top:12px"><button class="b" style="width:100%">🚀 Bot बनाएँ</button></div>
    </form><p class="m" style="margin-bottom:0">हर Bot अलग सुरक्षित जगह में चलता है। Server में Python 3 है; <code>BOT_TOKEN</code> और <code>ADMIN_ID</code> अपने आप मिल जाते हैं। अधिकतम <?= BD_MAX ?> Bots<?= $ADM ? ' (Admin के लिए असीमित)' : '' ?>।</p>
  </div>
  <script>setInterval(function(){fetch("botdeck.php?api=list",{credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){for(var id in j){var p=document.querySelector('.pill[data-id="'+id+'"]');if(p){p.textContent=j[id].label;p.className="pill "+j[id].cls}var u=document.querySelector('[data-up="'+id+'"]');if(u)u.textContent=j[id].up}}).catch(function(){})},4000)</script>

<?php else: $st = bd_state($B['id']); [$lb, $cl] = bd_label($st['status']); $id = $B['id']; ?>
  <div class="card">
    <div class="bot"><div><h3>🤖 <?= bh($B['name']) ?> <?= $B['username'] ? '<a class="m" href="https://t.me/' . bh($B['username']) . '" target="_blank" rel="noopener">@' . bh($B['username']) . '</a>' : '' ?></h3>
      <div class="m">चल रहा: <span id="up"><?= bh(bd_uptime($st)) ?></span><?= $ADM ? ' · 👤 ' . bh($B['owner_name'] ?? '') : '' ?> · entry: <code><?= bh($B['entry']) ?></code></div></div>
      <span class="pill <?= $cl ?>" id="st"><?= $lb ?></span></div>
    <div class="row" style="margin-top:12px"><?= bd_btn('start', $id, '▶ Start', 'g') ?><?= bd_btn('stop', $id, '■ Stop', 'r') ?><?= bd_btn('restart', $id, '↻ Restart', 'n') ?></div>
  </div>
  <div class="tabs"><?php foreach (['logs' => '📜 Logs', 'deploy' => '🚀 Deploy', 'vars' => '🔧 Variables', 'settings' => '⚙️ Settings'] as $k => $v): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="botdeck.php?bot=<?= bh($id) ?>&tab=<?= $k ?>"><?= $v ?></a><?php endforeach; ?></div>

  <?php if ($tab === 'logs'): ?>
    <div class="card"><pre id="lg"><?= bh(bd_tail($id)) ?></pre><div class="row" style="margin-top:10px"><?= bd_btn('clearlogs', $id, '🧹 Logs साफ़ करें', 'n') ?><span class="m">हर 2.5 सेकंड में अपने आप अपडेट</span></div></div>
    <script>(function(){var BOT="<?= bh($id) ?>",el=document.getElementById("lg");el.scrollTop=el.scrollHeight;function poll(){fetch("botdeck.php?api=logs&id="+BOT,{credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){var near=el.scrollHeight-el.scrollTop-el.clientHeight<70;el.textContent=j.log||"(अभी कोई log नहीं)";if(near)el.scrollTop=el.scrollHeight;var s=document.getElementById("st");s.textContent=j.label;s.className="pill "+j.cls;document.getElementById("up").textContent=j.up}).catch(function(){})}poll();setInterval(poll,2500)})()</script>
  <?php elseif ($tab === 'deploy'): ?>
    <div class="card"><h3 style="margin-top:0">📁 फाइल अपलोड (.py या .zip)</h3>
      <form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= bh($csrf) ?>"><input type="hidden" name="a" value="deploy"><input type="hidden" name="id" value="<?= bh($id) ?>"><input type="hidden" name="mode" value="file">
        <input type="file" name="file" accept=".py,.zip" required>
        <label>requirements.txt (ऑप्शनल — हर लाइन में एक package, जैसे pyTelegramBotAPI)</label><textarea name="req" style="min-height:70px" placeholder="python-telegram-bot==21.6"></textarea>
        <button class="b">🚀 Deploy</button></form></div>
    <div class="card"><h3 style="margin-top:0">✍️ कोड पेस्ट करें (bot.py)</h3>
      <form method="post"><input type="hidden" name="csrf_token" value="<?= bh($csrf) ?>"><input type="hidden" name="a" value="deploy"><input type="hidden" name="id" value="<?= bh($id) ?>"><input type="hidden" name="mode" value="code">
        <textarea name="code" style="min-height:220px" placeholder="import os&#10;TOKEN = os.environ['BOT_TOKEN']" required></textarea>
        <label>requirements.txt (ऑप्शनल)</label><textarea name="req" style="min-height:60px"></textarea>
        <button class="b">🚀 Deploy</button></form></div>
    <div class="card"><h3 style="margin-top:0">✨ Starter Bot</h3><p class="m">/start, /id, /ping, /admin वाला तैयार Bot।</p><?= bd_btn('deploy', $id, '✨ Starter कोड डालें', 'n') ?></div>
    <script>document.querySelectorAll('form').forEach(function(f){var a=f.querySelector('[name=a]');if(a&&a.value==='deploy'&&!f.querySelector('[name=mode]')){var i=document.createElement('input');i.type='hidden';i.name='mode';i.value='tpl';f.appendChild(i)}})</script>
  <?php elseif ($tab === 'vars'): ?>
    <div class="card"><h3 style="margin-top:0">🔧 Environment Variables</h3><p class="m"><code>BOT_TOKEN</code> और <code>ADMIN_ID</code> अपने आप मिलते हैं। बाकी यहाँ <code>KEY=VALUE</code> लिखें (हर लाइन में एक)। सेव करने पर चालू Bot restart होगा।</p>
      <form method="post"><input type="hidden" name="csrf_token" value="<?= bh($csrf) ?>"><input type="hidden" name="a" value="vars"><input type="hidden" name="id" value="<?= bh($id) ?>">
        <textarea name="vars" placeholder="API_KEY=abc123"><?php foreach (($B['env'] ?? []) as $k => $v) echo bh($k . '=' . $v) . "\n"; ?></textarea><button class="b">💾 सेव करें</button></form></div>
  <?php else: ?>
    <div class="card"><h3 style="margin-top:0">⚙️ Settings</h3>
      <form method="post"><input type="hidden" name="csrf_token" value="<?= bh($csrf) ?>"><input type="hidden" name="a" value="save"><input type="hidden" name="id" value="<?= bh($id) ?>">
        <label>Bot का नाम</label><input name="name" value="<?= bh($B['name']) ?>" maxlength="30">
        <label>Bot Token (सेट है: ••••<?= bh(substr($B['token'], -5)) ?> — बदलना हो तो नया डालें)</label><input name="token" placeholder="नया Token" autocomplete="off">
        <div class="two"><div><label>Admin Telegram ID</label><input name="admin_id" inputmode="numeric" value="<?= bh($B['admin_id']) ?>"></div><div><label>Entry फाइल</label><input name="entry" value="<?= bh($B['entry']) ?>"></div></div>
        <button class="b">💾 सेव करें</button></form></div>
    <div class="card"><h3 style="margin-top:0;color:#ff7a85">⚠️ Danger Zone</h3><p class="m">Bot, उसका कोड और Logs हमेशा के लिए हट जाएँगे।</p><?= bd_btn('delete', $id, '🗑️ Bot हटाएँ', 'r', 'पक्का? यह वापस नहीं आएगा') ?></div>
  <?php endif; ?>
<?php endif; ?>
</div></body></html>
