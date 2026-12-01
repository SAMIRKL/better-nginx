#!/usr/bin/env python3
"""
Integration tests for better-nginx-agent against the docker sandbox
(real nginx 1.24 + php-fpm 8.3). Run with: scripts/sandbox-test.sh

Every test restarts nothing itself; the script recreates the container first so
each run starts from the same fixture state.
"""
import hashlib
import json
import subprocess
import sys
import urllib.request

FAILED = []


def call(op, params=None):
    args = ["docker", "exec", "bn-sandbox", "/opt/bn/better-nginx-agent", "call", "-config", "/etc/better-nginx/agent.json", op]
    if params is not None:
        args.append(json.dumps(params))
    out = subprocess.run(args, capture_output=True, text=True)
    return json.loads(out.stdout)


def sh(cmd, binary=False):
    out = subprocess.run(["docker", "exec", "bn-sandbox", "sh", "-c", cmd], capture_output=True).stdout
    return out if binary else out.decode("utf-8", "replace")


def http(host, path="/", port=8080):
    req = urllib.request.Request(f"http://127.0.0.1:{port}{path}", headers={"Host": host})
    try:
        with urllib.request.urlopen(req, timeout=5) as r:
            return r.status, r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()


def check(name, cond, detail=""):
    print(("  ok   " if cond else "  FAIL ") + name + ("" if cond else f"  -> {detail}"))
    if not cond:
        FAILED.append(name)


def sha(s):
    return hashlib.sha256(s.encode()).hexdigest()


SITE = "/etc/nginx/better-nginx/sites/t.conf"
# same name the panel uses (ManagedLayout::HOOK_NAME)
HOOK = "/etc/nginx/conf.d/zz-better-nginx.conf"
# byte for byte what ManagedLayout::hookContent() writes, so the panel sees it as its own
HOOK_CONTENT = (
    "# Managed by Better Nginx. Loads the upstreams and websites created in the panel.\n"
    "# Removing this file turns all of them off; the panel offers to put it back.\n"
    "include /etc/nginx/better-nginx/upstreams/*.conf;\n"
    "include /etc/nginx/better-nginx/sites/*.conf;\n"
)
GOOD = 'server { listen 80; server_name t.test; return 200 "managed ok\\n"; }\n'


def test_detection():
    print("detection")
    st = call("nginx.status")["data"]
    check("nginx found", st["install"]["found"])
    check("version 1.24", st["install"]["build"]["version"].startswith("1.24"), st["install"]["build"]["version"])
    check("error_log read from nginx.conf", st["install"]["error_log"] == "/var/log/nginx/error.log", st["install"].get("error_log"))
    php = call("php.last")["data"]
    pools = sorted(p["name"] for f in php["fpm"] for p in f["pools"])
    check("both fpm pools", pools == ["shop", "www"], pools)
    check("listeners alive", all(p["listener"]["exists"] for f in php["fpm"] for p in f["pools"]))
    info = call("agent.info")["data"]
    check("/var/log not opened as a root", "/var/log" not in info["roots"]["log"], info["roots"]["log"])


def test_policy():
    print("policy")
    r = call("file.read", {"path": "/etc/shadow"})
    check("shadow denied", not r["ok"] and r["error"]["code"] == "path_denied", r)
    r = call("file.read", {"path": "/etc/ssl/bn-test/shop.test.key"})
    check("private key never returned", not r["ok"], r)
    r = call("file.read", {"path": "/etc/nginx/../shadow"})
    check("traversal denied", not r["ok"], r)
    r = call("log.read", {"path": "/var/log/dpkg.log"})
    check("other logs in /var/log denied", not r["ok"], r)
    r = call("config.deploy", {"target": "nginx", "changes": [{"path": "/etc/cron.d/x", "action": "write", "content": "x", "expected_sha256": None}]})
    check("write outside roots denied", not r["ok"] and r["error"]["code"] == "path_denied", r)
    r = call("service.control", {"unit": "ssh", "action": "stop"})
    check("non allowlisted unit refused", not r["ok"], r)
    r = call("no.such.op")
    check("unknown op refused", not r["ok"] and r["error"]["code"] == "unknown_op", r)


def test_deploy_pipeline():
    print("deploy pipeline")
    r = call("config.deploy", {"target": "nginx", "reload": True, "changes": [
        {"path": SITE, "action": "write", "content": GOOD, "expected_sha256": ""},
        {"path": HOOK, "action": "write", "content": HOOK_CONTENT, "expected_sha256": ""},
    ]})["data"]
    check("good deploy succeeded", r["status"] == "succeeded", r)
    check("site live", http("t.test") == (200, "managed ok\n"), http("t.test"))

    r = call("config.deploy", {"target": "nginx", "reload": True, "changes": [
        {"path": SITE, "action": "write", "content": "server { listen 80; server_name t.test; locat / {}\n", "expected_sha256": sha(GOOD)},
    ]})["data"]
    check("broken config -> failed_test", r["status"] == "failed_test", r["status"])
    check("restored", r["restore_status"] == "restored" and r["restore_test"]["ok"], r)
    check("file content restored", sh(f"cat {SITE}") == GOOD)
    check("site still live", http("t.test")[0] == 200)

    r = call("config.deploy", {"target": "nginx", "reload": True, "changes": [
        {"path": SITE, "action": "write", "content": "x", "expected_sha256": "0" * 64},
    ]})["data"]
    check("stale hash -> conflict, nothing written", r["status"] == "conflict" and sh(f"cat {SITE}") == GOOD, r)

    # passes nginx -t but bind() fails on reload: must not be reported as success
    r = call("config.deploy", {"target": "nginx", "reload": True, "changes": [
        {"path": SITE, "action": "write", "content": "server { listen 9001; server_name t.test; return 200 clash; }\n"},
    ]})["data"]
    check("bind failure -> failed_reload", r["status"] == "failed_reload", r["status"])
    check("emerg lines reported", any("bind()" in w for w in (r.get("warnings") or [])), r.get("warnings"))
    check("restored after failed reload", sh(f"cat {SITE}") == GOOD and http("t.test") == (200, "managed ok\n"))

    r = call("config.deploy", {"target": "nginx", "test_only": True, "changes": [
        {"path": SITE, "action": "write", "content": GOOD.replace("managed ok", "dry")},
    ]})["data"]
    check("test_only leaves disk alone", r["status"] == "tested" and sh(f"cat {SITE}") == GOOD, r)


def test_control():
    print("nginx control")
    r = call("nginx.control", {"action": "reload"})
    check("reload ok", r["ok"] and r["data"]["running"], r)
    r = call("nginx.control", {"action": "restart"})
    check("restart ok", r["ok"] and r["data"]["running"], r)
    check("blog still served", http("blog.test")[1].startswith("blog ok"))
    r = call("php.reload", {"binary": "/usr/sbin/php-fpm8.3"})
    check("php-fpm reload", r["ok"] and r["data"]["ok"], r)
    check("php still answers after reload", http("api.test", "/shop/") == (200, "shop ok"), http("api.test", "/shop/"))


def test_backup_restore():
    print("backup / restore")
    b = call("backup.create", {"components": ["nginx", "php"], "note": "it"})["data"]
    check("backup created", b["id"].startswith("bn-") and len(b["manifest"]["files"]) > 10, b.get("id"))
    sh("rm /etc/nginx/sites-enabled/api.test && echo '# hand edit' >> /etc/nginx/sites-available/blog.test")
    r = call("backup.restore", {"id": b["id"], "component": "nginx"})["data"]
    check("restore succeeded", r["deploy"]["status"] == "succeeded", r)
    check("safety backup taken first", r["safety_backup"] is not None)
    check("symlink back", sh("readlink /etc/nginx/sites-enabled/api.test").strip() == "/etc/nginx/sites-available/api.test")
    check("hand edit reverted", "# hand edit" not in sh("cat /etc/nginx/sites-available/blog.test"))
    check("api.test served again", http("api.test", "/shop/")[0] == 200)
    raw = sh(f"cat /var/lib/better-nginx/backups/{b['id']}.bnbk", binary=True)
    check("archive is encrypted", raw.startswith(b"BNBK1\n") and b"server_name" not in raw and b"ustar" not in raw)


def test_logs():
    print("logs")
    http("blog.test", "/bn-marker-123")
    log = "/var/log/nginx/blog.access.log"
    r = call("log.read", {"path": log, "lines": 50, "filter": {"text": "bn-marker-123"}})["data"]
    check("text filter finds the request", len(r["lines"]) == 1 and "bn-marker-123" in r["lines"][0]["text"], r)
    r = call("log.read", {"path": log, "lines": 50, "filter": {"status": "5xx"}})["data"]
    check("no match -> empty list, not null", r["lines"] == [], r["lines"])
    # follow from the end: only new lines come back
    end = r["end_offset"]
    http("blog.test", "/bn-marker-456")
    r = call("log.read", {"path": log, "mode": "follow", "after": end})["data"]
    check("follow returns only the new line", [("bn-marker-456" in l["text"]) for l in r["lines"]] == [True], r["lines"])


if __name__ == "__main__":
    for t in [test_detection, test_policy, test_deploy_pipeline, test_control, test_backup_restore, test_logs]:
        t()
    print()
    if FAILED:
        print(f"{len(FAILED)} failed: {', '.join(FAILED)}")
        sys.exit(1)
    print("all sandbox integration checks passed")
