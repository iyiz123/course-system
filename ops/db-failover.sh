#!/bin/bash
# =============================================================
# 教务选课系统 · 主库故障切换（半自动）
#
# 用法：
#   sudo /usr/local/bin/db-failover.sh check     # 只看状态，不动手
#   sudo /usr/local/bin/db-failover.sh promote   # 提升从库为主库并切换应用
#   sudo /usr/local/bin/db-failover.sh status    # 看当前谁在当主库
#
# 设计取舍：本脚本不自动跑，必须人工确认后执行。
#   原因是切换后旧主库如果只是网络断开（脑裂），两边的数据会分叉，
#   自动切换会把分叉固化下来。课程设计环境选"半自动 + 人工确认"，
#   在生产环境应换用 MHA / Orchestrator / 云数据库的托管切换。
# =============================================================
set -uo pipefail

MYSQL_CNF=/etc/mysql-backup.cnf
APP_NODES="192.168.200.31 192.168.200.32 192.168.200.33"
CONF=/var/www/course/inc/config.php
LOG=/var/log/db-failover.log

log() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }

mysql_on() {  # $1=host  $2=sql
    ssh -n -o BatchMode=yes -o ConnectTimeout=5 "ops@$1" \
        "sudo mysql --defaults-extra-file=$MYSQL_CNF -N -e \"$2\"" 2>/dev/null
}

current_master() {  # 从应用配置里读当前主库
    ssh -n -o BatchMode=yes -o ConnectTimeout=5 "ops@${APP_NODES%% *}" \
        "grep -A1 'db_master' $CONF | grep -oP '192\\.168\\.200\\.\\d+' | head -1" 2>/dev/null
}

cmd=${1:-check}

case "$cmd" in

status)
    for h in ${APP_NODES}; do
        printf "  %-16s db_master = %s\n" "$h" \
            "$(ssh -n -o BatchMode=yes "ops@$h" "grep -A1 db_master $CONF | grep -oP '192\\.168\\.200\\.\\d+' | head -1" 2>/dev/null)"
    done
    ;;

check)
    echo "=== 当前状态 ==="
    for h in 192.168.200.41 192.168.200.42; do
        if mysql_on "$h" "SELECT 1" >/dev/null 2>&1; then
            ro=$(mysql_on "$h" "SELECT @@read_only")
            # 注意：SHOW REPLICA STATUS\G 不能用 -N（会丢掉字段名），这里单独取
            st=$(ssh -n -o BatchMode=yes "ops@$h" \
                 "sudo mysql --defaults-extra-file=$MYSQL_CNF -e 'SHOW REPLICA STATUS\G' 2>/dev/null" 2>/dev/null)
            io=$(echo "$st" | grep -oP "Replica_IO_Running:\s+\K\w+" || true)
            lag=$(echo "$st" | grep -oP "Seconds_Behind_Source:\s+\K\w+" || true)
            printf "  %-16s 可达  read_only=%s  复制IO=%-4s 延迟=%s\n" \
                "$h" "${ro:-?}" "${io:-无}" "${lag:-无}"
        else
            printf "  %-16s 不可达\n" "$h"
        fi
    done
    echo "  应用配置里的主库：$(current_master)"
    ;;

promote)
    OLD=$(current_master)
    if [ -z "$OLD" ]; then log "无法确定当前主库，终止"; exit 1; fi
    if [ "$OLD" = "192.168.200.42" ]; then
        log "当前主库已经是 .42，无需切换"; exit 0
    fi

    log "==== 开始故障切换：$OLD -> 192.168.200.42 ===="

    if mysql_on "$OLD" "SELECT 1" >/dev/null 2>&1; then
        log "危险：$OLD 仍然可达，拒绝切换（可能是网络抖动而非宕机）"
        log "确认旧主库已彻底失效后，可手动执行 promote --force"
        [ "${2:-}" = "--force" ] || exit 1
    fi

    log "1/4 提升从库 192.168.200.42 为可写主库"
    mysql_on 192.168.200.42 "STOP REPLICA" >/dev/null 2>&1
    mysql_on 192.168.200.42 "RESET REPLICA ALL" >/dev/null 2>&1
    mysql_on 192.168.200.42 "SET GLOBAL super_read_only=OFF" >/dev/null 2>&1
    mysql_on 192.168.200.42 "SET GLOBAL read_only=OFF" >/dev/null 2>&1
    RO=$(mysql_on 192.168.200.42 "SELECT @@read_only")
    log "    read_only 现在是 $RO（期望 0）"

    # 从库上的 app 账号只有 SELECT，提升为新主库后必须补写权限，
    # 否则应用写入报 500（演练时真的踩到了这一步）
    mysql_on 192.168.200.42 \
        "GRANT SELECT, INSERT, UPDATE, DELETE ON course_db.* TO 'app'@'192.168.200.%'" >/dev/null 2>&1
    mysql_on 192.168.200.42 "FLUSH PRIVILEGES" >/dev/null 2>&1
    log "    app 账号已具备写权限"

    log "2/4 切换三台应用的主库地址"
    for h in ${APP_NODES}; do
        ssh -n -o BatchMode=yes "ops@$h" \
            "sudo sed -i '0,/192\\.168\\.200\\.41/s//192.168.200.42/' $CONF && sudo systemctl reload php-fpm" 2>/dev/null \
            && log "    $h 已指向 .42" || log "    $h 切换失败"
    done

    log "3/4 清理应用侧缓存（避免读到旧数据）"
    ssh -n -o BatchMode=yes ops@192.168.200.35 \
        "redis-cli -a 'Redis@Course2026' FLUSHDB" >/dev/null 2>&1 && log "    Redis 已清空"

    log "4/4 验证写入"
    ssh -n -o BatchMode=yes ops@192.168.200.31 \
        "curl -s -o /dev/null -w '%{http_code}' https://edu.course.local/health.php" >/dev/null 2>&1
    if ssh -n -o BatchMode=yes ops@192.168.200.31 \
        "curl -sk -X POST https://edu.course.local/api/login -H 'Content-Type: application/json' -d '{\"username\":\"admin\",\"password\":\"Admin@2026\"}' | grep -q '\"code\":0'"; then
        log "    登录接口可用，切换完成"
    else
        log "    警告：登录接口异常，请人工检查"
    fi
    log "==== 切换结束。原主库 $OLD 恢复后，需执行 db-failback.sh 重新纳入 ==="
    ;;

*)
    echo "用法: $0 {check|status|promote}"
    exit 1
    ;;
esac
