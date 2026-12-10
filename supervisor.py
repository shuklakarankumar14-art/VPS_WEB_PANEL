#!/usr/bin/env python3
"""BotDeck supervisor — Telegram bots को असली की तरह चलाता है (root से चलता है, हर bot अलग unprivileged user में)।
PHP (botdeck.php) सिर्फ़ /data/botdeck/queue में command फाइलें डालता है; यह उन्हें पढ़कर bot start/stop/restart/deploy करता है।"""
import os, sys, json, time, glob, shutil, signal, threading, subprocess, zipfile, re, pwd, resource

BD = os.environ.get("BOTDECK_DIR", "/data/botdeck")
RUN = os.environ.get("BOTRUN_DIR", os.path.join(os.path.dirname(BD.rstrip("/")), "botrun"))
IS_ROOT = os.geteuid() == 0
try: WW = pwd.getpwnam("www-data"); WWU, WWG = WW.pw_uid, WW.pw_gid
except KeyError: WWU = WWG = os.getuid()
MAXLOG = 1_000_000
RESERVED = {"PATH", "HOME", "PYTHONPATH", "PYTHONUNBUFFERED", "LD_PRELOAD", "LD_LIBRARY_PATH", "PYTHONHOME", "BOT_TOKEN", "ADMIN_ID"}
procs = {}          # id -> {"p":Popen,"t0":float,"fast":int}
backoff = {}        # id -> (fast_crashes, next_try)
lock = threading.Lock()

def d(*a): return os.path.join(BD, *a)
def log(i, msg):
    line = time.strftime("%H:%M:%S ") + msg.rstrip("\n") + "\n"
    f = d("logs", i + ".log")
    try:
        if os.path.exists(f) and os.path.getsize(f) > MAXLOG:
            data = open(f, "rb").read()[-MAXLOG // 2:]; open(f, "wb").write(data)
        with open(f, "a", encoding="utf-8", errors="replace") as fh: fh.write(line)
        if IS_ROOT: os.chown(f, WWU, WWG)
    except Exception as e: print("log err", e, flush=True)
def meta(i):
    try: return json.load(open(d("meta", i + ".json"), encoding="utf-8"))
    except Exception: return None
def setstate(i, **kw):
    f = d("state", i + ".json")
    try: st = json.load(open(f))
    except Exception: st = {}
    st.update(kw); tmp = f + ".tmp"
    json.dump(st, open(tmp, "w")); os.replace(tmp, f)
    if IS_ROOT: os.chown(f, WWU, WWG)
def bid_ok(i): return bool(re.fullmatch(r"b[0-9a-f]{8}", i or ""))

def prepare_dirs():
    for p in ("meta", "queue", "inbox", "state", "logs"):
        os.makedirs(d(p), exist_ok=True)
        if IS_ROOT: os.chown(d(p), WWU, WWG); os.chmod(d(p), 0o770)
    os.makedirs(RUN, exist_ok=True)
    if IS_ROOT:
        os.chown(BD, WWU, WWG); os.chmod(BD, 0o750); os.chmod(RUN, 0o711)
        parent = os.path.dirname(BD.rstrip("/"))
        try: os.chmod(parent, 0o711)
        except Exception: pass

def limits():
    resource.setrlimit(resource.RLIMIT_AS, (1 << 30, 1 << 30))
    resource.setrlimit(resource.RLIMIT_NPROC, (128, 128))
    resource.setrlimit(resource.RLIMIT_NOFILE, (512, 512))
    resource.setrlimit(resource.RLIMIT_FSIZE, (200 << 20, 200 << 20))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))

def popen(i, m, args, cwd, extra_env=None):
    env = {"PATH": "/usr/local/bin:/usr/bin:/bin", "HOME": cwd, "PYTHONUNBUFFERED": "1", "PYTHONPATH": os.path.join(cwd, ".lib"),
           "TZ": "Asia/Kolkata", "BOT_TOKEN": str(m.get("token", "")), "ADMIN_ID": str(m.get("admin_id", ""))}
    for k, v in (m.get("env") or {}).items():
        if re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]{0,40}", k) and k.upper() not in RESERVED: env[k] = str(v)[:500]
    if extra_env: env.update(extra_env)
    kw = dict(cwd=cwd, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL, start_new_session=True, close_fds=True)
    if IS_ROOT: kw.update(user=int(m["uid"]), group=int(m["uid"]), extra_groups=[], preexec_fn=limits)
    return subprocess.Popen(args, **kw)

def pump(i, p):
    for raw in iter(p.stdout.readline, b""): log(i, raw.decode("utf-8", "replace"))

def find_entry(i, m, run):
    for n in [m.get("entry") or "bot.py", "bot.py", "main.py", "app.py", "run.py"]:
        if re.fullmatch(r"[\w./-]+\.py", n) and ".." not in n and os.path.isfile(os.path.join(run, n)): return n
    return None

def start(i):
    m = meta(i)
    if not m: return
    with lock:
        if i in procs and procs[i]["p"].poll() is None: return
    run = os.path.join(RUN, i)
    if not os.path.isdir(run): setstate(i, status="failed", msg="कोई कोड deploy नहीं हुआ"); log(i, "❌ पहले Deploy टैब से कोड डालें"); return
    ent = find_entry(i, m, run)
    if not ent: setstate(i, status="failed", msg="entry फाइल नहीं मिली"); log(i, "❌ bot.py (या Settings में बताई entry फाइल) नहीं मिली"); return
    try: p = popen(i, m, ["python3", "-u", ent], run)
    except Exception as e: setstate(i, status="failed", msg=str(e)[:100]); log(i, "❌ start नहीं हुआ: %s" % e); return
    with lock: procs[i] = {"p": p, "t0": time.time()}
    setstate(i, status="running", pid=p.pid, started=int(time.time()), msg="")
    log(i, "▶️ Bot चालू हुआ (%s, pid %d)" % (ent, p.pid))
    threading.Thread(target=pump, args=(i, p), daemon=True).start()

def stop(i, quiet=False):
    with lock: e = procs.pop(i, None)
    if e and e["p"].poll() is None:
        try: os.killpg(e["p"].pid, signal.SIGTERM)
        except Exception: pass
        for _ in range(30):
            if e["p"].poll() is not None: break
            time.sleep(0.1)
        if e["p"].poll() is None:
            try: os.killpg(e["p"].pid, signal.SIGKILL)
            except Exception: pass
    backoff.pop(i, None)
    setstate(i, status="stopped", pid=0, msg="")
    if not quiet: log(i, "⏹ Bot बंद हुआ")

def safe_extract(zf, dest):
    total = 0; names = zf.namelist()
    if len(names) > 2000: raise ValueError("ZIP में बहुत ज़्यादा फाइलें")
    for n in names:
        t = os.path.realpath(os.path.join(dest, n))
        if not (t == os.path.realpath(dest) or t.startswith(os.path.realpath(dest) + os.sep)): raise ValueError("ZIP में गलत path")
    for info in zf.infolist():
        total += info.file_size
        if total > 100 << 20: raise ValueError("ZIP बहुत बड़ी (100MB से ज़्यादा)")
    zf.extractall(dest)

def deploy(i):
    m = meta(i); inbox = d("inbox", i); man = os.path.join(inbox, "deploy.json")
    if not m or not os.path.isfile(man): return
    was = i in procs and procs[i]["p"].poll() is None
    stop(i, quiet=True); setstate(i, status="deploying", msg="")
    run = os.path.join(RUN, i); os.makedirs(run, exist_ok=True)
    try:
        mf = json.load(open(man, encoding="utf-8")); log(i, "📦 Deploy शुरू…")
        if mf.get("kind") == "zip":
            with zipfile.ZipFile(os.path.join(inbox, mf["name"])) as zf: safe_extract(zf, run)
            subs = [x for x in os.listdir(run) if not x.startswith(".")]
            if len(subs) == 1 and os.path.isdir(os.path.join(run, subs[0])) and not os.path.exists(os.path.join(run, "bot.py")):
                inner = os.path.join(run, subs[0])
                for x in os.listdir(inner): shutil.move(os.path.join(inner, x), os.path.join(run, x))
        else:
            shutil.copy(os.path.join(inbox, mf["name"]), os.path.join(run, mf["name"]))
        if mf.get("req"): open(os.path.join(run, "requirements.txt"), "w", encoding="utf-8").write(mf["req"])
        if IS_ROOT:
            os.chown(run, int(m["uid"]), int(m["uid"])); os.chmod(run, 0o700)
            for r, ds, fs in os.walk(run):
                for x in ds + fs: os.chown(os.path.join(r, x), int(m["uid"]), int(m["uid"]))
        req = os.path.join(run, "requirements.txt")
        if os.path.isfile(req):
            setstate(i, status="installing"); log(i, "📥 requirements install हो रहे हैं…")
            p = popen(i, m, ["python3", "-m", "pip", "install", "--no-cache-dir", "--break-system-packages", "--target", os.path.join(run, ".lib"), "-r", "requirements.txt"], run, {"PIP_DISABLE_PIP_VERSION_CHECK": "1"})
            t = threading.Thread(target=pump, args=(i, p), daemon=True); t.start()
            try: p.wait(timeout=420)
            except subprocess.TimeoutExpired: os.killpg(p.pid, signal.SIGKILL); log(i, "⌛ pip install timeout")
            t.join(2)
            log(i, "✅ install पूरा" if p.returncode == 0 else "⚠️ install में दिक्कत (कोड फिर भी चलाकर देखेंगे)")
        log(i, "✅ Deploy पूरा")
    except Exception as e:
        log(i, "❌ Deploy fail: %s" % e); setstate(i, status="failed", msg=str(e)[:100]); return
    finally:
        shutil.rmtree(inbox, ignore_errors=True)
    setstate(i, status="stopped")
    if was or m.get("desired") == "running": start(i)

def delete(i):
    stop(i, quiet=True)
    shutil.rmtree(os.path.join(RUN, i), ignore_errors=True); shutil.rmtree(d("inbox", i), ignore_errors=True)
    for p in (d("state", i + ".json"), d("logs", i + ".log")):
        try: os.remove(p)
        except Exception: pass

def handle(cmd):
    op, i = cmd.get("op"), cmd.get("id")
    if not bid_ok(i): return
    if op == "start": start(i)
    elif op == "stop": stop(i)
    elif op == "restart": stop(i, quiet=True); log(i, "🔄 Restart…"); start(i)
    elif op == "deploy": deploy(i)
    elif op == "delete": delete(i)

def watch():
    with lock: items = list(procs.items())
    for i, e in items:
        rc = e["p"].poll()
        if rc is None: continue
        with lock: procs.pop(i, None)
        up = time.time() - e["t0"]; m = meta(i)
        log(i, "💥 Bot बंद हो गया (exit %s, %d सेकंड चला)" % (rc, up))
        fast, _ = backoff.get(i, (0, 0)); fast = fast + 1 if up < 15 else 0
        if not m or m.get("desired") != "running": setstate(i, status="stopped", pid=0); continue
        if fast >= 8: setstate(i, status="crashed", pid=0, msg="बार-बार crash"); log(i, "❌ बार-बार crash — auto-restart बंद। कोड ठीक करके Restart दबाएँ।"); backoff.pop(i, None); continue
        wait = min(60, 2 ** fast); backoff[i] = (fast, time.time() + wait)
        setstate(i, status="restarting", pid=0); log(i, "⏳ %d सेकंड में auto-restart…" % wait)
    for i, (fast, t) in list(backoff.items()):
        if time.time() >= t and i not in procs:
            m = meta(i)
            if m and m.get("desired") == "running": start(i)
            else: backoff.pop(i, None)

def boot():
    prepare_dirs()
    for f in glob.glob(d("state", "*.json")):                    # पुराने बचे processes साफ़ करें
        try:
            st = json.load(open(f)); pid = int(st.get("pid") or 0)
            if pid > 1 and os.path.exists("/proc/%d" % pid) and b"python" in open("/proc/%d/cmdline" % pid, "rb").read(): os.killpg(pid, signal.SIGKILL)
        except Exception: pass
    for f in glob.glob(d("meta", "*.json")):
        i = os.path.basename(f)[:-5]; m = meta(i)
        if m and bid_ok(i) and m.get("desired") == "running": log(i, "🔁 Server restart के बाद Bot दोबारा चालू"); start(i)
        elif bid_ok(i): setstate(i, status="stopped", pid=0)

def main():
    boot(); print("[BotDeck] supervisor चालू (root=%s)" % IS_ROOT, flush=True)
    signal.signal(signal.SIGTERM, lambda *a: (_ for _ in ()).throw(SystemExit))
    try:
        while True:
            for f in sorted(glob.glob(d("queue", "*.json"))):
                try: cmd = json.load(open(f, encoding="utf-8"))
                except Exception: cmd = {}
                try: os.remove(f)
                except Exception: pass
                try: handle(cmd)
                except Exception as e: print("cmd err", e, flush=True)
            watch(); time.sleep(1)
    finally:
        for i in list(procs): stop(i, quiet=True)

if __name__ == "__main__": main()
