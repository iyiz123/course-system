#!/bin/bash
# =============================================================
# 教务选课系统 · 主库回切
#
# 语义（重要，第一版写反过）：
#   回切 = 让【原主库】重新成为主库，把【切换期间的主库】降为从库，
#          然后把应用配置指回原主库。
#   第一版误写成"把原主库降为从库，再把应用指回去"，
#   结果应用连上了一台 read_only=ON 的库，写入全部 500。
#
# 前提：db-failover.sh promote 之后 .42 在当主库；.41 已修好并启动。
# 用法：sudo /usr/local/bin/db-failback.sh
# =============================================================
set -uo pipefail
CNF=/etc/mysql-backup.cnf
ORIG=192.168.200.41     # 原主库，回切后重新当主库
CUR=192.168.200.42      # 切换期间的主库，回切后变从库
APPS="192.168.200.31 192.168.200.32 192.168.200.33"
CONF=/var/www/course/inc/config.php
LOG=/var/log/db-failover.log

log() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
sql() { ssh -n -o BatchMode=yes -o ConnectTimeout=5 "ops@$1" \
        "sudo mysql --defaults-extra-file=$CNF -e \"$2\"" 2>/dev/null; }
val() { ssh -n -o BatchMode=yes -o ConnectTimeout=5 "ops@$1" \
        "sudo mysql --defaults-extra-file=$CNF -N -e \"$2\"" 2>/dev/null | tr -d ' \r\n'; }

log "==== 开始回切：$ORIG 重新当主库，$CUR 降为从库 ===="

# 1 原主库必须已启动
if ! sql "$ORIG" "SELECT 1" >/dev/null 2>&1; then
    log "1/5 $ORIG 上的 mysqld 未运行，尝试启动"
    ssh -n -o BatchMode=yes "ops@$ORIG" "sudo systemctl start mysqld" 2>/dev/null
    sleep 6
    sql "$ORIG" "SELECT 1" >/dev/null 2>&1 || { log "启动失败，终止（应用仍指向 $CUR，业务未受影响）"; exit 1; }
fi
log "1/5 $ORIG 的 mysqld 可达"

# 2 核对两边行数，不一致就不要回切
C1=$(val "$ORIG" "SELECT COUNT(*) FROM course_db.enroll")
C2=$(val "$CUR"  "SELECT COUNT(*) FROM course_db.enroll")
log "2/5 enroll 行数 $ORIG=$C1  $CUR=$C2"
if [ "${C1:-0}" != "${C2:-0}" ]; then
    log "    两边行数不一致，回切有丢数据风险，已终止。请先人工比对或全量重导。"
    exit 1
fi

# 3 原主库提升为可写，并补授 app 写权限
sql "$ORIG" "SET GLOBAL super_read_only=OFF" >/dev/null 2>&1
sql "$ORIG" "SET GLOBAL read_only=OFF" >/dev/null 2>&1
sql "$ORIG" "GRANT SELECT, INSERT, UPDATE, DELETE ON course_db.* TO 'app'@'192.168.200.%'" >/dev/null 2>&1
sql "$ORIG" "FLUSH PRIVILEGES" >/dev/null 2>&1
log "3/5 $ORIG read_only=$(val "$ORIG" 'SELECT @@read_only')（期望 0）"

# 4 把切换期间的主库降为从库
sql "$ORIG" "CREATE USER IF NOT EXISTS 'repl'@'$CUR' IDENTIFIED BY 'Repl@Course2026'" >/dev/null 2>&1
sql "$ORIG" "GRANT REPLICATION SLAVE ON *.* TO 'repl'@'$CUR'" >/dev/null 2>&1
sql "$CUR"  "STOP REPLICA" >/dev/null 2>&1
sql "$CUR"  "RESET REPLICA ALL" >/dev/null 2>&1
sql "$CUR"  "SET GLOBAL read_only=ON" >/dev/null 2>&1
sql "$CUR"  "CHANGE REPLICATION SOURCE TO \
    SOURCE_HOST='$ORIG', SOURCE_PORT=3306, \
    SOURCE_USER='repl', SOURCE_PASSWORD='Repl@Course2026', \
    SOURCE_AUTO_POSITION=1, GET_SOURCE_PUBLIC_KEY=1" >/dev/null 2>&1
sql "$CUR"  "START REPLICA" >/dev/null 2>&1
log "4/5 $CUR 已重建为从库"

# 5 等复制起来 + 应用配置指回
for i in $(seq 1 20); do
    st=$(ssh -n -o BatchMode=yes "ops@$CUR" \
         "sudo mysql --defaults-extra-file=$CNF -e 'SHOW REPLICA STATUS\\G' 2>/dev/null" 2>/dev/null)
    io=$(echo "$st" | grep -oP 'Replica_IO_Running:\s+\K\w+' || true)
    sq=$(echo "$st" | grep -oP 'Replica_SQL_Running:\s+\K\w+' || true)
    if [ "$io" = "Yes" ] && [ "$sq" = "Yes" ]; then
        log "    $CUR 复制已起来（IO=Yes SQL=Yes，约 $((i*2)) 秒）"
        break
    fi
    [ "$i" = "20" ] && log "    警告：40 秒内复制未起来（IO=$io SQL=$sq），请查 Last_IO_Error"
    sleep 2
done

for h in ${APPS}; do
    ssh -n -o BatchMode=yes "ops@$h" \
        "sudo sed -i '0,/192\\.168\\.200\\.42/s//192.168.200.41/' $CONF && sudo systemctl reload php-fpm" 2>/dev/null \
        && log "5/5 $h 已指回 $ORIG" || log "5/5 $h 切换失败"
done

ssh -n -o BatchMode=yes ops@192.168.200.35 \
    "redis-cli -a 'Redis@Course2026' FLUSHDB" >/dev/null 2>&1

log "==== 回切完成 ===="
