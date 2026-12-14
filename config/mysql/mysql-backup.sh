#!/bin/bash
# 教务选课系统 每日全备：mysqldump + gzip，保留 7 天
# 异地副本：推一份到 edu-lb01 的 /var/backups/remote-course（3-2-1 的第二个 1）
set -uo pipefail
DIR=/var/backups/mysql
KEEP=7
LOG=/var/log/mysql-backup.log
REMOTE_HOST=192.168.200.21
REMOTE_DIR=/var/backups/remote-course
REMOTE_KEEP=7

mkdir -p "$DIR"
STAMP=$(date +%Y%m%d-%H%M%S)
OUT="$DIR/course_db-$STAMP.sql.gz"

dump_ok=1
mysqldump --defaults-extra-file=/etc/mysql-backup.cnf \
  --single-transaction --set-gtid-purged=ON --routines --triggers \
  --databases course_db 2>/dev/null | gzip > "$OUT" || dump_ok=0
if [ "$dump_ok" -ne 1 ] || [ ! -s "$OUT" ]; then
    echo "$(date '+%F %T') 备份失败（mysqldump 报错或产物为空）" >> "$LOG"
    rm -f "$OUT"
    exit 1
fi

if ! gzip -t "$OUT" 2>/dev/null; then
    echo "$(date '+%F %T') 备份校验失败（gzip 损坏） $OUT" >> "$LOG"
    exit 1
fi

# 注意：不能用 grep -q 配 pipefail（grep 提前退出会让 zcat 收到 SIGPIPE 得 141）
TBL=$(gzip -dc "$OUT" 2>/dev/null | grep -c '^CREATE TABLE' || true)
if [ "${TBL:-0}" -lt 1 ]; then
    echo "$(date '+%F %T') 备份校验失败（无建表语句） $OUT" >> "$LOG"
    exit 1
fi

SIZE=$(du -h "$OUT" | cut -f1)
echo "$(date '+%F %T') 备份成功 $OUT ($SIZE, $TBL 张表)" >> "$LOG"

# ---------- 异地副本 ----------
remote_ok=1
chmod 644 "$OUT"
# db01 未装 rsync，用 scp 只推最新一份（历史副本已在远端，靠下面的清理控制留存）
sudo -H -u ops scp -q -o BatchMode=yes -o ConnectTimeout=5 \
    "$OUT" "ops@$REMOTE_HOST:$REMOTE_DIR/" >/dev/null 2>&1 || remote_ok=0
if [ "$remote_ok" -eq 1 ]; then
    echo "$(date '+%F %T') 异地副本已推送 $REMOTE_HOST:$REMOTE_DIR ($SIZE)" >> "$LOG"
else
    echo "$(date '+%F %T') 警告：异地副本推送失败（本地备份仍在 $OUT）" >> "$LOG"
fi
chmod 600 "$OUT"
chmod 755 "$DIR"

# 本地 + 异地各自保留 N 天
find "$DIR" -name 'course_db-*.sql.gz' -mtime +$KEEP -delete
sudo -H -u ops ssh -n -o BatchMode=yes -o ConnectTimeout=5 "ops@$REMOTE_HOST" \
    "find $REMOTE_DIR -name 'course_db-*.sql.gz' -mtime +$REMOTE_KEEP -delete" >/dev/null 2>&1 || true
