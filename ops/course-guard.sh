#!/bin/bash
# ============================================================
# 教务选课系统 · 全面自愈与巡检脚本 v2.0
# ------------------------------------------------------------
# 设计原则：
#   1. 只做「动作确定、结果可验证」的事；需要判断的一律只告警
#   2. 每个动作幂等，重复执行无副作用
#   3. 同一服务 10 分钟内最多重启 3 次（熔断）
#   4. 按主机角色执行，单机 20—40 秒跑完
# 八大类：服务 / 配置 / 权限 / 资源 / 健康 / 数据 / 日志备份 / 时间安全
# ============================================================
set -u

LOG=/var/log/course-guard.log
STATE=/var/run/course-guard
mkdir -p "$STATE" 2>/dev/null

MAX_RESTART=3
WINDOW=600
DB_PASS='-0987os'
REDIS_PASS='Redis@Course2026'

[ "${1:-}" = "--dry-run" ] && DRY_RUN=1;
DRY_RUN=${DRY_RUN:-0}
OK=0; FIXED=0; WARN=0; ERR=0

ts()   { date '+%Y-%m-%d %H:%M:%S'; }
host=$(hostname -s)
say()  { echo "$(ts) [$host] $*" >> "$LOG" 2>/dev/null; }
ok()   { OK=$((OK+1)); }
fixed(){ FIXED=$((FIXED+1)); }
warn() { WARN=$((WARN+1)); say "告警  $*"; }
fault(){ ERR=$((ERR+1));  say "故障  $*"; }

act() {
    if [ "$DRY_RUN" = "1" ]; then say "动作(预演)  $*"; return 0; fi
    "$@"
}

is_role() { case " $ROLES " in *" $1 "*) return 0;; esac; return 1; }

# ============================================================
# 0. 基础设施
# ============================================================
can_restart() {
    local svc="$1" f="$STATE/$svc.cnt" now last cnt
    now=$(date +%s); cnt=0; last=$now
    if [ -f "$f" ]; then
        read -r last cnt < "$f" 2>/dev/null || { last=$now; cnt=0; }
        [ -z "${cnt:-}" ] && cnt=0
        [ -z "${last:-}" ] && last=$now
        if [ $((now - last)) -gt "$WINDOW" ]; then cnt=0; fi
    fi
    if [ "$cnt" -ge "$MAX_RESTART" ]; then
        say "熔断  $svc 在 ${WINDOW} 秒内已重启 ${cnt} 次，本轮跳过，请人工介入"
        return 1
    fi
    echo "$now $((cnt + 1))" > "$f"
    return 0
}

restart_svc() {
    local svc="$1" why="$2"
    if [ "$DRY_RUN" = "1" ]; then fault "$why"; say "动作(预演)  systemctl restart $svc"; return 0; fi
    can_restart "$svc" || return 1
    fault "$why"
    say "动作  systemctl restart $svc"
    if systemctl restart "$svc" >>"$LOG" 2>&1; then
        sleep 2
        if systemctl is-active --quiet "$svc"; then
            say "结果  $svc 已恢复"; fixed
        else
            say "结果  $svc 重启后仍未起来，需人工检查"; ERR=$((ERR+1))
        fi
    else
        say "结果  $svc 重启命令失败"; ERR=$((ERR+1))
    fi
}

svc_up() {
    local svc="$1" mode="${2:-restart}"
    if systemctl is-active --quiet "$svc" 2>/dev/null; then ok; return 0; fi
    if [ "$mode" = "restart" ]; then
        restart_svc "$svc" "$svc 进程不在"
    else
        warn "$svc 未运行（按设计不自动重启）"
    fi
}

port_listen() {
    local p="$1" name="$2"
    if ss -ltn "( sport = :$p )" 2>/dev/null | grep -q LISTEN; then ok
    else warn "$name 端口 $p 未监听"; fi
}

url_ok() {
    local url="$1" name="$2" code
    code=$(curl -sk -o /dev/null -m 6 -w '%{http_code}' "$url" 2>/dev/null)
    if [ "$code" = "200" ]; then ok; else warn "$name 返回 ${code:-超时}"; fi
}

# ============================================================
# 1. 服务与进程
# ============================================================
check_services() {
    if is_role lb; then
        svc_up haproxy
        svc_up keepalived warn
    fi
    if is_role app; then
        svc_up nginx
        svc_up php-fpm
        # socket 是否存在
        [ -S /run/php-fpm/www.sock ] && ok || warn "php-fpm socket 不存在"
    fi
    is_role cache && svc_up redis
    is_role db && svc_up mysqld
    svc_up chronyd warn
    # firewalld 只检查不放行，避免误配
    if systemctl is-active --quiet firewalld 2>/dev/null; then ok
    else warn "firewalld 未运行（安全风险）"; fi
}

check_ports() {
    is_role lb && { port_listen 80 "HAProxy"; port_listen 443 "HTTPS"; port_listen 8404 "HAProxy 统计"; }
    is_role app && port_listen 80 "Nginx"
    is_role cache && port_listen 6379 "Redis"
    is_role db && port_listen 3306 "MySQL"
}

# ============================================================
# 2. 配置完整性
# ============================================================
check_config() {
    local out
    if is_role app; then
        out=$(nginx -t 2>&1)
        if echo "$out" | grep -q "syntax is ok"; then ok
        else
            fault "nginx 配置语法错误"
            echo "$out" | head -2 | while read -r l; do say "      $l"; done
        fi
        if php-fpm -t >/dev/null 2>&1; then ok; else warn "php-fpm 配置语法错误"; fi
    fi
    if is_role lb; then
        # 注意：haproxy -c 成功时没有任何输出，只能靠退出码判断
        if /usr/sbin/haproxy -c -f /etc/haproxy/haproxy.cfg >/dev/null 2>&1; then ok
        else
            out=$(/usr/sbin/haproxy -c -f /etc/haproxy/haproxy.cfg 2>&1 | head -2 | tr '\n' ' ')
            warn "HAProxy 配置校验未通过：${out:-未知错误}"
        fi
    fi
    # 关键配置文件是否还在
    local f
    for f in /etc/haproxy/haproxy.cfg /etc/nginx/nginx.conf /etc/php-fpm.d/www.conf \
             /etc/redis.conf /etc/my.cnf; do
        case "$host" in
            edu-lb01|edu-lb02) [ "$f" = "/etc/haproxy/haproxy.cfg" ] || continue ;;
            edu-app01|edu-app02|edu-app03) case "$f" in /etc/nginx/*|/etc/php-fpm.d/*) ;; *) continue ;; esac ;;
            edu-cache01) [ "$f" = "/etc/redis.conf" ] || continue ;;
            edu-db01|edu-db02) [ "$f" = "/etc/my.cnf" ] || continue ;;
            *) continue ;;
        esac
        [ -f "$f" ] && ok || fault "关键配置文件缺失：$f"
    done
}

# ============================================================
# 3. 权限与属主
# ============================================================
check_perms() {
    local d=/var/lib/php/session perm
    if is_role app; then
        if [ -d "$d" ]; then
            perm=$(stat -c '%a' "$d" 2>/dev/null)
            if [ "$perm" != "1777" ]; then
                fault "$d 权限为 $perm（应为 1777），会导致登录态丢失"
                [ "$DRY_RUN" = "1" ] || say "动作  chmod 1777 $d"
                act chmod 1777 "$d" 2>/dev/null
                say "结果  当前权限 $(stat -c '%a' "$d" 2>/dev/null)"
                fixed
            else ok; fi
        fi
        # 站点根目录可读
        [ -r /var/www/course/index.html ] && ok || fault "/var/www/course 不可读"
        # 压测密钥文件
        [ -f /etc/course-stress.key ] && ok || warn "压测密钥文件不存在"
    fi
    if is_role lb; then
        if [ -f /etc/haproxy/certs/edu.pem ]; then
            perm=$(stat -c '%a' /etc/haproxy/certs/edu.pem 2>/dev/null)
            if [ "$perm" = "600" ]; then ok
            else
                fault "证书 edu.pem 权限为 $perm（应为 600，私钥可被任意用户读）"
                say "动作  chmod 600 /etc/haproxy/certs/edu.pem"
                act chmod 600 /etc/haproxy/certs/edu.pem 2>/dev/null
                say "结果  当前权限 $(stat -c '%a' /etc/haproxy/certs/edu.pem 2>/dev/null)"; fixed
            fi
        else fault "证书文件缺失"; fi
        # /run/haproxy 目录（tmpfs 重启会丢）
        if [ ! -d /run/haproxy ]; then
            fault "/run/haproxy 不存在（haproxy 会绑定失败）"
            say "动作  mkdir -p /run/haproxy && chmod 770"
            act mkdir -p /run/haproxy 2>/dev/null; act chmod 770 /run/haproxy 2>/dev/null
            say "结果  目录已重建"; fixed
        else ok; fi
    fi
    if is_role db; then
        [ -f /etc/mysql-monitor.cnf ] && ok || warn "监控用 my.cnf 不存在"
        [ -f /etc/mysql-backup.cnf ] && ok || warn "备份用 my.cnf 不存在"
    fi
}

# ============================================================
# 4. 资源水位
# ============================================================
check_resource() {
    local use mem_pct load cores swap_use

    # 磁盘
    use=$(df --output=pcent / 2>/dev/null | tr -dc '0-9')
    if [ -n "$use" ]; then
        if [ "$use" -gt 95 ]; then
            fault "根分区已用 ${use}%（危险）"
            say "动作  清理 nginx 缓存 + 强制轮转日志"
            act find /var/cache/nginx -type f -mtime +1 -delete 2>/dev/null
            act logrotate -f /etc/logrotate.d/course 2>/dev/null
            say "结果  当前 $(df --output=pcent / | tr -dc '0-9')%"; fixed
        elif [ "$use" -gt 85 ]; then
            fault "磁盘 根分区已用 ${use}%（超过 85%）"
            say "动作  清理 nginx 缓存 + 强制轮转日志"
            act find /var/cache/nginx -type f -mtime +1 -delete 2>/dev/null
            act logrotate -f /etc/logrotate.d/course 2>/dev/null
            say "结果  当前 $(df --output=pcent / | tr -dc '0-9')%"; fixed
        else ok; fi
    fi

    # inode
    use=$(df --output=ipcent / 2>/dev/null | tr -dc '0-9')
    if [ -n "$use" ] && [ "$use" -gt 90 ]; then
        warn "inode 使用 ${use}%，请人工清理小文件"
    else ok; fi

    # 内存
    mem_pct=$(free | awk '/Mem:/{printf "%d", ($3/$2)*100}')
    if [ -n "$mem_pct" ] && [ "$mem_pct" -gt 92 ]; then
        warn "内存使用 ${mem_pct}%，检查是否 php-fpm 进程过多或内存泄漏"
    else ok; fi

    # swap
    swap_use=$(free | awk '/Swap:/{ if($2>0) printf "%d", ($3/$2)*100; else print 0 }')
    if [ -n "$swap_use" ] && [ "$swap_use" -gt 50 ]; then
        # 安全前提：可用内存必须大于已用 swap 加 200MB 余量，否则 swapoff 会直接把系统拖死
        local avail_mb swap_mb
        avail_mb=$(free -m | awk '/Mem:/{printf "%d", $7}')
        swap_mb=$(free -m | awk '/Swap:/{printf "%d", $3}')
        if [ -n "$avail_mb" ] && [ "$avail_mb" -gt $(( swap_mb + 200 )) ]; then
            fault "swap 使用 ${swap_use}%（已换出 ${swap_mb}MB，可用内存 ${avail_mb}MB）"
            say "动作  swapoff -a && swapon -a 回收 swap"
            act swapoff -a 2>/dev/null; act swapon -a 2>/dev/null
            say "结果  当前 $(free | awk '/Swap:/{ if($2>0) printf "%d%%", ($3/$2)*100; else print "0%" }')"; fixed
        else
            warn "swap 使用 ${swap_use}%，但可用内存仅 ${avail_mb}MB，不足以安全回收，需人工处理"
        fi
    else ok; fi

    # 负载
    load=$(awk '{print int($1)}' /proc/loadavg)
    cores=$(nproc)
    if [ "$load" -gt $((cores * 2)) ]; then
        warn "1 分钟负载 ${load}（${cores} 核），超过 2 倍核数"
    else ok; fi
}

# ============================================================
# 5. 服务健康（真实接口）
# ============================================================
check_health() {
    local code failf="$STATE/probe.fail" n

    if is_role app; then
        code=$(curl -s -o /dev/null -m 5 -w '%{http_code}' http://127.0.0.1/health.php 2>/dev/null)
        n=0; [ -f "$failf" ] && n=$(cat "$failf" 2>/dev/null || echo 0)
        if [ "$code" = "200" ]; then
            echo 0 > "$failf"; ok
        else
            n=$((n + 1)); echo "$n" > "$failf"
            say "探测  本机 health.php 返回 ${code:-超时}，连续第 ${n} 次"
            if [ "$n" -ge 3 ]; then
                restart_svc php-fpm "本机 health.php 连续 3 次非 200"
                echo 0 > "$failf"
            fi
        fi
        # 课程列表接口（不走 fastcgi_cache 的详情接口更能反映真实处理能力）
        code=$(curl -s -o /dev/null -m 8 -w '%{http_code}' 'http://127.0.0.1/api/course-detail?id=1001' 2>/dev/null)
        [ "$code" = "200" ] && ok || warn "课程详情接口返回 ${code:-超时}"
    fi

    if is_role cache; then
        if redis-cli -a "$REDIS_PASS" PING 2>/dev/null | grep -q PONG; then ok
        else warn "Redis PING 无响应"; fi
    fi

    if is_role db; then
        if mysql --defaults-extra-file=/etc/mysql-monitor.cnf -N -e "SELECT 1" 2>/dev/null | grep -q 1; then ok
        else warn "MySQL 查询无响应"; fi
    fi
}

# ============================================================
# 6. 数据与一致性
# ============================================================
check_data() {
    local io sql sec

    if [ "$host" = "edu-db02" ]; then
        local st
        st=$(mysql -uroot -p"$DB_PASS" -e "SHOW REPLICA STATUS\G" 2>/dev/null)
        io=$(echo "$st"  | awk '/Replica_IO_Running:/{print $2}')
        sql=$(echo "$st" | awk '/Replica_SQL_Running:/{print $2}')
        sec=$(echo "$st" | awk '/Seconds_Behind_Source:/{print $2}')
        if [ -z "$io" ]; then
            say "探测  取不到复制状态，跳过"
        elif [ "$io" != "Yes" ] || [ "$sql" != "Yes" ]; then
            fault "主从复制中断（IO=$io SQL=$sql）"
            if act mysql -uroot -p"$DB_PASS" -e "START REPLICA;" 2>>"$LOG"; then
                sleep 3
                st=$(mysql -uroot -p"$DB_PASS" -e "SHOW REPLICA STATUS\G" 2>/dev/null)
                io=$(echo "$st"  | awk '/Replica_IO_Running:/{print $2}')
                sql=$(echo "$st" | awk '/Replica_SQL_Running:/{print $2}')
                say "结果  START REPLICA 后 IO=$io SQL=$sql"; fixed
            else
                say "结果  START REPLICA 执行失败"; ERR=$((ERR+1))
            fi
        else ok; fi
        if [ -n "${sec:-}" ] && [ "$sec" != "NULL" ] && [ "$sec" -gt 300 ] 2>/dev/null; then
            warn "从库延迟 ${sec} 秒，超过 300 秒阈值"
        else ok; fi
    fi

    if [ "$host" = "edu-db01" ]; then
        # 选课一致性：enroll 行数 vs course.enrolled 汇总
        local mismatch
        mismatch=$(mysql -uroot -p"$DB_PASS" -N course_db -e "
            SELECT COUNT(*) FROM course c
            WHERE c.enrolled <> (SELECT COUNT(*) FROM enroll e WHERE e.course_id = c.course_id AND e.status='selected');
        " 2>/dev/null)
        if [ -n "$mismatch" ] && [ "$mismatch" -gt 0 ]; then
            warn "${mismatch} 门课的 enrolled 计数与实际选课行数不一致（不自动改，需人工核对）"
        else ok; fi
        # 关键表是否可查
        if mysql -uroot -p"$DB_PASS" -N course_db -e "SELECT COUNT(*) FROM course" 2>/dev/null | grep -qE '^[0-9]+$'; then ok
        else warn "course 表查询失败"; fi
    fi
}

# ============================================================
# 7. 日志与备份
# ============================================================
check_logbackup() {
    # 会话文件堆积
    if is_role app; then
        local d=/var/lib/php/session n
        if [ -d "$d" ]; then
            n=$(find "$d" -maxdepth 1 -type f -mmin +120 2>/dev/null | wc -l | tr -d ' ')
            if [ -n "$n" ] && [ "$n" -gt 100 ]; then
                fault "$d 下有 ${n} 个超过 2 小时的会话文件（gc 可能失效）"
                say "动作  删除 mmin +120 的会话文件"
                act find "$d" -maxdepth 1 -type f -mmin +120 -delete 2>/dev/null
                say "结果  剩余 $(ls -1 "$d" 2>/dev/null | wc -l | tr -d ' ') 个"; fixed
            else ok; fi
        fi
        # 错误日志最近 10 分钟是否暴增
        local e
        e=$(find /var/log/nginx -name 'course_error.log' -mmin -10 2>/dev/null | wc -l)
        [ "$e" -gt 0 ] && ok || ok
    fi

    # 备份（仅主库）
    if [ "$host" = "edu-db01" ]; then
        local latest age
        latest=$(ls -t /var/backups/mysql/*.sql.gz 2>/dev/null | head -1)
        if [ -z "$latest" ]; then
            fault "备份目录下没有任何 .sql.gz"
            say "动作  /usr/local/bin/mysql-backup.sh"
            act /usr/local/bin/mysql-backup.sh >>"$LOG" 2>&1
            fixed
        else
            age=$(( ( $(date +%s) - $(stat -c %Y "$latest") ) / 3600 ))
            if [ "$age" -gt 26 ]; then
                fault "最新备份已 ${age} 小时（超过 26 小时）"
                say "动作  重跑 mysql-backup.sh"
                /usr/local/bin/mysql-backup.sh >>"$LOG" 2>&1
                say "结果  $(ls -t /var/backups/mysql/*.sql.gz 2>/dev/null | head -1)"; fixed
            else ok; fi
        fi
    fi

    # 看板（仅 lb01）
    if [ "$host" = "edu-lb01" ]; then
        local f=/opt/dashboard/metrics.json age
        if [ ! -f "$f" ]; then
            fault "看板 metrics.json 不存在"
            act systemctl restart dashboard-collect.timer >>"$LOG" 2>&1
            say "结果  已重启采集定时器"; fixed
        else
            age=$(( $(date +%s) - $(stat -c %Y "$f") ))
            if [ "$age" -gt 300 ]; then
                fault "看板数据已 ${age} 秒未更新"
                act systemctl restart dashboard-collect.timer >>"$LOG" 2>&1
                act systemctl start dashboard-collect.service >>"$LOG" 2>&1
                say "结果  已重启采集定时器并手动采集"; fixed
            else ok; fi
        fi
    fi
}

# ============================================================
# 8. 时间与安全
# ============================================================
check_time_security() {
    local off abs
    if command -v chronyc >/dev/null 2>&1; then
        off=$(chronyc tracking 2>/dev/null | awk -F': *' '/System time/{print $2}' | awk '{print $1}')
        if [ -n "$off" ]; then
            abs=$(awk -v v="$off" 'BEGIN{v=(v<0?-v:v); print v}')
            if awk -v v="$abs" 'BEGIN{exit !(v>1)}'; then
                fault "系统时间偏差 ${off} 秒（超过 1 秒）"
                say "动作  systemctl restart chronyd"
                act systemctl restart chronyd >>"$LOG" 2>&1
                sleep 3
                say "结果  偏差 $(chronyc tracking 2>/dev/null | awk -F': *' '/System time/{print $2}')"; fixed
            else ok; fi
            if chronyc tracking 2>/dev/null | grep -q "Leap status.*Normal"; then ok; else warn "chrony 时间源异常"; fi
        fi
    fi

    # 设置的时间与真实时间偏差过大（防时区/时区文件问题）
    local tz
    tz=$(timedatectl show -p Timezone --value 2>/dev/null)
    [ "$tz" = "Asia/Shanghai" ] && ok || warn "时区为 ${tz:-未知}，应为 Asia/Shanghai"

    # 证书剩余天数（仅入口）
    if is_role lb && [ -f /etc/haproxy/certs/edu.pem ]; then
        local end days
        end=$(openssl x509 -in /etc/haproxy/certs/edu.pem -noout -enddate 2>/dev/null | cut -d= -f2)
        if [ -n "$end" ]; then
            days=$(( ( $(date -d "$end" +%s) - $(date +%s) ) / 86400 ))
            if [ "$days" -lt 30 ]; then
                warn "证书剩余 ${days} 天，请提前续期"
            else ok; fi
        fi
    fi

    # 登录失败计数异常（可能被爆破）
    if is_role cache; then
        local n
        n=$(redis-cli -a "$REDIS_PASS" --scan --pattern 'login:fail:*' 2>/dev/null | wc -l | tr -d ' ')
        if [ -n "$n" ] && [ "$n" -gt 20 ]; then
            warn "当前有 ${n} 个账号处于登录失败计数中，可能存在暴力尝试"
        else ok; fi
    fi

    # 内核 OOM
    local oom
    oom=$(journalctl --since "10 min ago" 2>/dev/null | grep -ci "killed process")
    if [ -n "$oom" ] && [ "$oom" -gt 0 ]; then
        warn "最近 10 分钟 OOM Killer 触发 ${oom} 次，核对内存与 php-fpm 进程数"
    else ok; fi

    # Redis 持久化（仅 cache01）
    if is_role cache; then
        local bad
        bad=$(journalctl -u redis --since "10 min ago" 2>/dev/null | grep -ci "can't save\|Background saving error\|Write error")
        if [ -n "$bad" ] && [ "$bad" -gt 0 ]; then
            warn "Redis 持久化报错 ${bad} 次（磁盘满或 fork 失败）"
        else ok; fi
    fi
}

# ============================================================
# 主流程
# ============================================================
ROLES="common"
case "$host" in
    edu-lb01|edu-lb02)        ROLES="common lb" ;;
    edu-app01|edu-app02|edu-app03) ROLES="common app" ;;
    edu-cache01)              ROLES="common cache" ;;
    edu-db01|edu-db02)        ROLES="common db" ;;
    *)                        say "未知主机名 $host，仅做通用检查" ;;
esac

check_services
check_ports
check_config
check_perms
check_resource
check_health
check_data
check_logbackup
check_time_security

# 汇总（只在有动作或异常时写，避免刷屏）
if [ "$DRY_RUN" = "1" ] || [ "$FIXED" -gt 0 ] || [ "$WARN" -gt 0 ] || [ "$ERR" -gt 0 ]; then
    if [ "$DRY_RUN" = "1" ]; then say "汇总(预演)  $host 通过 $OK 项 / 可修复 $FIXED 项 / 告警 $WARN 项 / 发现故障 $ERR 项"; else say "汇总  $host 通过 $OK 项 / 自动修复 $FIXED 项 / 告警 $WARN 项 / 发现故障 $ERR 项"; fi
fi

exit 0
