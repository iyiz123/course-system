#!/usr/bin/python3
# -*- coding: utf-8 -*-
"""教务选课系统 · 运维中心：采集 + 心跳 + 告警
每 60 秒触发一次，产出两个文件：
  /opt/dashboard/metrics.json  原始指标（看板渲染用）
  /opt/dashboard/alerts.json   告警清单（心跳判定结果）
"""
import json
import subprocess
import time
from concurrent.futures import ThreadPoolExecutor

OUT = "/opt/dashboard/metrics.json"
ALERT_OUT = "/opt/dashboard/alerts.json"
REDIS_PASS = "Redis@Course2026"
STATS_AUTH = "admin:Stats@2026"

LEVEL = {1: "致命", 2: "严重", 3: "警告"}

NODES = [
    ("edu-lb01",    "21",  "入口·主",   ["haproxy", "keepalived"]),
    ("edu-lb02",    "22",  "入口·备",   ["haproxy", "keepalived"]),
    ("edu-app01",   "31",  "应用",      ["nginx", "php-fpm"]),
    ("edu-app02",   "32",  "应用",      ["nginx", "php-fpm"]),
    ("edu-app03",   "33",  "应用·灰度", ["nginx", "php-fpm"]),
    ("edu-cache01", "35",  "缓存",      ["redis"]),
    ("edu-db01",    "41",  "数据·主",   ["mysqld"]),
    ("edu-db02",    "42",  "数据·从",   ["mysqld"]),
    ("edu-client",  "201", "压测",      []),
]


def run(cmd, timeout=8):
    try:
        r = subprocess.run(cmd, shell=True, capture_output=True,
                           text=True, timeout=timeout)
        return r.stdout.strip()
    except Exception:
        return ""


def ssh(ip, remote, timeout=8):
    return run("ssh -n -o BatchMode=yes -o StrictHostKeyChecking=no "
               "-o ConnectTimeout=2 ops@192.168.200.%s '%s'"
               % (ip, remote.replace("'", "'\\''")), timeout)


def node_info(node):
    name, ip, role, svcs = node
    cmds = []
    for s in svcs:
        cmds.append('printf "SVC:%s=%%s\\n" "$(systemctl is-active %s 2>/dev/null)"' % (s, s))
    if name.startswith("edu-lb"):
        cmds.append('echo "VIP:$(ip -4 addr show ens33 2>/dev/null | grep -c \'192.168.200.20/\')"')
    cmds.append('echo "LOAD:$(cut -d" " -f1 /proc/loadavg)"')
    cmds.append('echo "DISK:$(df --output=pcent / 2>/dev/null | tr -dc 0-9)"')
    cmds.append('echo "MEM:$(free -m | awk \'/Mem:/{printf "%d", $3/$2*100}\')"')
    cmds.append('sudo tail -n 3 /var/log/course-guard.log 2>/dev/null | sed "s/^/GUARD:/"')
    remote = "; ".join(cmds)

    out = run(remote) if ip == "21" else ssh(ip, remote)

    svc_state, load, disk, mem, guard, vip = [], "-", "-", "-", [], None
    for line in out.splitlines():
        if line.startswith("SVC:"):
            body = line[4:]
            if "=" in body:
                n, s = body.split("=", 1)
                if s not in ("active", "inactive", "failed"):
                    s = "unknown"
                svc_state.append({"n": n, "s": s})
        elif line.startswith("VIP:"):
            v = line[4:].strip()
            if v.isdigit():
                vip = int(v)
        elif line.startswith("LOAD:"):
            v = line[5:].strip()
            if v:
                load = v
        elif line.startswith("DISK:"):
            v = line[5:].strip()
            if v.isdigit():
                disk = v + "%"
        elif line.startswith("MEM:"):
            v = line[5:].strip()
            if v.isdigit():
                mem = v + "%"
        elif line.startswith("GUARD:"):
            guard.append(line[6:])

    return {"name": name, "ip": ip, "role": role, "svcs": svc_state,
            "load": load, "disk": disk, "mem": mem, "vip": vip,
            "up": len(svc_state) > 0, "guard": guard}


# ---------------------------------------------------------------
# 心跳判定：把指标翻译成"人能直接行动的告警"
# ---------------------------------------------------------------
def evaluate(d):
    alerts = []

    def add(level, key, title, detail, action):
        alerts.append({"level": level, "level_name": LEVEL[level],
                       "id": key, "title": title, "detail": detail,
                       "action": action})

    # ① 端到端：经入口访问一次业务接口
    code = run("curl -sk -o /dev/null -m 6 -w '%{http_code}' "
               "'https://edu.course.local/health.php' 2>/dev/null")
    if code != "200":
        add(1, "e2e", "入口链路不通",
            "经 HAProxy 访问 /health.php 返回 %s（期望 200）" % (code or "超时"),
            "先看 lb01 的 haproxy 是否 active，再看后端两台是否 UP")

    # ② 后端节点数
    hp = d["haproxy"]
    if hp["up"] == 0:
        add(1, "backend-all-down", "所有应用节点离线",
            "HAProxy 健康检查判定 0 台 UP",
            "检查 app01/app02 的 nginx 与 health.php")
    elif hp["down"] > 0:
        add(2, "backend-partial", "有应用节点离线",
            "当前 %d 台 UP、%d 台 DOWN" % (hp["up"], hp["down"]),
            "看节点矩阵哪台标红，服务恢复后 HAProxy 会自动加回")

    # ②' 入口虚拟地址（keepalived VIP）
    lbs = [n for n in d["nodes"] if n["name"].startswith("edu-lb")]
    holders = [n["name"] for n in lbs if n.get("vip")]
    if lbs and not holders:
        add(1, "vip-lost", "入口虚拟地址没有归属",
            "两台入口均未持有 192.168.200.20，客户端将无法通过域名访问",
            "两台上分别执行 systemctl status keepalived；若都 active 仍无 VIP，看 vrrp 日志是否两台都停在 BACKUP")
    elif len(holders) > 1:
        add(2, "vip-split", "入口虚拟地址出现双主",
            "同时持有 VIP 的节点：%s" % "、".join(holders),
            "在优先级较低的一台 restart keepalived；并检查两台之间的单播地址是否互通")

    # ③ 各节点服务
    for n in d["nodes"]:
        for s in n["svcs"]:
            if s["s"] == "active":
                continue
            critical = s["n"] in ("haproxy", "mysqld") or n["ip"] == "21"
            add(1 if critical else 2,
                "%s-%s" % (n["name"], s["n"]),
                "%s 的 %s 未运行" % (n["name"], s["n"]),
                "当前状态：%s" % s["s"],
                "自愈脚本会在 60 秒内尝试重启；超过 3 次未恢复需人工登录查看 journalctl -u %s" % s["n"])

    # ④ 主从复制
    rep = d["replica"]
    if rep["io"] != "Yes":
        add(2, "replica-io", "主从复制 IO 线程中断",
            "Replica_IO_Running = %s" % rep["io"],
            "登录 db02 执行 SHOW REPLICA STATUS\\G 看 Last_IO_Error")
    if rep["sql"] != "Yes":
        add(2, "replica-sql", "主从复制 SQL 线程中断",
            "Replica_SQL_Running = %s" % rep["sql"],
            "常见原因是主库有、从库没有的写操作，检查 Last_SQL_Error")
    try:
        lag = int(rep["lag"])
        if lag > 60:
            add(3, "replica-lag", "从库延迟过大",
                "Seconds_Behind_Source = %d 秒" % lag,
                "读请求可能读到旧数据，检查主库写入压力与网络")
    except Exception:
        pass

    # ⑤ 磁盘与内存
    for n in d["nodes"]:
        if n["disk"].endswith("%"):
            v = int(n["disk"][:-1])
            if v >= 85:
                add(3, "%s-disk" % n["name"], "%s 磁盘使用率 %d%%" % (n["name"], v),
                    "根分区 %s" % n["disk"],
                    "自愈会清理 nginx 缓存并轮转日志；持续不降需人工清理")
        if n["mem"].endswith("%"):
            v = int(n["mem"][:-1])
            if v >= 92:
                add(3, "%s-mem" % n["name"], "%s 内存使用率 %d%%" % (n["name"], v),
                    "已用 %s" % n["mem"],
                    "检查是否有异常进程；PHP-FPM 进程数过多会吃满内存")

    # ⑥ 缓存有效性
    r = d["redis"]
    total = r["hits"] + r["misses"]
    if total > 1000 and r["rate"] < 70:
        add(3, "redis-hit", "Redis 命中率偏低",
            "当前 %.1f%%（命中 %d / 未命中 %d）" % (r["rate"], r["hits"], r["misses"]),
            "检查缓存 key 是否被提前删除，或 TTL 设置过短")

    return alerts


def merge_alerts(alerts):
    now = time.strftime("%Y-%m-%d %H:%M:%S")
    old_active, old_recent = {}, []
    try:
        prev = json.load(open(ALERT_OUT, encoding="utf-8"))
        old_active = {a["id"]: a for a in prev.get("active", [])}
        old_recent = prev.get("recent", [])
    except Exception:
        pass

    active, new_count = [], 0
    for a in alerts:
        if a["id"] in old_active:
            a["since"] = old_active[a["id"]].get("since", now)
        else:
            a["since"] = now
            new_count += 1
        active.append(a)

    ids = {a["id"] for a in active}
    recent = list(old_recent)
    for k, v in old_active.items():
        if k not in ids:
            v["recovered"] = now
            recent.insert(0, v)
    recent = recent[:30]

    return {
        "ts": int(time.time()),
        "time": now,
        "active": sorted(active, key=lambda x: (x["level"], x["id"])),
        "recent": recent,
        "new_count": new_count,
        "p1": sum(1 for a in active if a["level"] == 1),
        "p2": sum(1 for a in active if a["level"] == 2),
        "p3": sum(1 for a in active if a["level"] == 3),
        "healthy": len(active) == 0,
    }


def main():
    t0 = time.time()
    data = {"ts": int(time.time()), "time": time.strftime("%Y-%m-%d %H:%M:%S")}

    # ---- HAProxy ----
    hp = {"req": 0, "up": 0, "down": 0, "cur": 0}
    csv = run("curl -s -u %s 'http://127.0.0.1:8404/stats;csv' 2>/dev/null" % STATS_AUTH)
    for line in csv.splitlines():
        f = line.split(",")
        if len(f) > 48 and f[1] == "BACKEND":
            try:
                hp["req"] = int(f[48])
                hp["cur"] = int(f[4])
            except Exception:
                pass
        if len(f) > 17 and f[0] == "be_app" and f[1] != "BACKEND":
            if f[17] == "UP":
                hp["up"] += 1
            elif f[17] == "DOWN":
                hp["down"] += 1
    data["haproxy"] = hp

    # ---- Redis ----
    rinfo = ssh("35", "redis-cli -a '%s' INFO 2>/dev/null" % REDIS_PASS)
    hits = misses = 0
    mem = "-"
    for line in rinfo.splitlines():
        if line.startswith("keyspace_hits:"):
            hits = int(line.split(":")[1])
        elif line.startswith("keyspace_misses:"):
            misses = int(line.split(":")[1])
        elif line.startswith("used_memory_human:"):
            mem = line.split(":")[1].strip()
    total = hits + misses
    data["redis"] = {"hits": hits, "misses": misses, "mem": mem,
                     "rate": round(hits * 100.0 / total, 1) if total else 0}

    # ---- MySQL ----
    q = ssh("41", "sudo mysql --defaults-extra-file=/etc/mysql-monitor.cnf -e \"SHOW GLOBAL STATUS LIKE 'Questions'\" 2>/dev/null | tail -n 1 | cut -f2")
    data["mysql"] = {"questions": int(q) if q.isdigit() else 0}

    # ---- 主从 ----
    rep = {"io": "-", "sql": "-", "lag": "-", "gtid": ""}
    st = ssh("42", "sudo mysql --defaults-extra-file=/etc/mysql-monitor.cnf -e \"SHOW REPLICA STATUS\\G\" 2>/dev/null")
    for line in st.splitlines():
        if ":" not in line:
            continue
        k, v = line.split(":", 1)
        k, v = k.strip(), v.strip()
        if k == "Replica_IO_Running":
            rep["io"] = v
        elif k == "Replica_SQL_Running":
            rep["sql"] = v
        elif k == "Seconds_Behind_Source":
            rep["lag"] = v
        elif k == "Executed_Gtid_Set":
            rep["gtid"] = v[:48]
    data["replica"] = rep

    # ---- 节点 ----
    with ThreadPoolExecutor(max_workers=10) as pool:
        nodes = list(pool.map(node_info, NODES))
    data["nodes"] = nodes

    logs = []
    for n in nodes:
        logs.extend(n.pop("guard", []))
    logs.sort(reverse=True)
    data["guard"] = logs[:12]

    data["sys"] = {
        "load": run("cut -d' ' -f1 /proc/loadavg"),
        "mem_pct": int(run("free -m | awk '/Mem:/{printf \"%d\", $3/$2*100}'") or 0),
    }

    # ---- 心跳判定 ----
    alerts = merge_alerts(evaluate(data))
    data["alert"] = {"p1": alerts["p1"], "p2": alerts["p2"],
                     "p3": alerts["p3"], "healthy": alerts["healthy"],
                     "new_count": alerts["new_count"]}
    data["cost"] = round(time.time() - t0, 1)

    with open(OUT, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=True, indent=1)
    with open(ALERT_OUT, "w", encoding="utf-8") as f:
        json.dump(alerts, f, ensure_ascii=True, indent=1)


if __name__ == "__main__":
    main()
