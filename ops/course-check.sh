#!/bin/bash
# 教务选课系统 一键体检
# 用法: sudo course-check.sh    （在 edu-lb01 上执行）
# 退出码 0=全部正常  1=存在异常
set -u
PASS=0; WARN=0; FAIL=0
ok(){   PASS=$((PASS+1)); printf "  \033[32m✓\033[0m %-34s %s\n" "$1" "$2"; }
warn(){ WARN=$((WARN+1)); printf "  \033[33m!\033[0m %-34s %s\n" "$1" "$2"; }
bad(){  FAIL=$((FAIL+1)); printf "  \033[31m✗\033[0m %-34s %s\n" "$1" "$2"; }
sshx(){ ssh -n -o BatchMode=yes -o ConnectTimeout=4 "ops@192.168.200.$1" "$2" 2>/dev/null; }

echo "================ 教务选课系统 体检报告 ================"
echo "  时间: $(date '+%F %T')   执行节点: $(hostname -s)"
echo

echo "【1】入口与后端"
E2E=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 5 https://edu.course.local/health.php)
[ "$E2E" = "200" ] && ok "入口 HTTPS /health.php" "200" || bad "入口 HTTPS /health.php" "$E2E"

UP=$(curl -s -u admin:Stats@2026 --max-time 4 'http://127.0.0.1:8404/stats;csv' 2>/dev/null \
     | awk -F, '$1=="be_app" && $2!="BACKEND" && $18=="UP"{n++} END{print n+0}')
[ "${UP:-0}" -ge 2 ] && ok "HAProxy 后端在线数" "${UP} 台" || bad "HAProxy 后端在线数" "${UP} 台"

for ip in 31 32 33; do
  n=$(sshx "$ip" "curl -s -o /dev/null -w '%{http_code}' --max-time 3 http://127.0.0.1/health.php")
  host=$(sshx "$ip" "hostname -s")
  [ "$n" = "200" ] && ok "后端 $host 自检" "200" || bad "后端 $host 自检" "${n:-无响应}"
done
echo

echo "【2】数据层"
REP=$(sshx 42 "sudo mysql --defaults-extra-file=/etc/mysql-monitor.cnf -e 'SHOW REPLICA STATUS\G' 2>/dev/null")
IO=$(echo "$REP" | awk -F': ' '/Replica_IO_Running:/{print $2}')
SQL=$(echo "$REP" | awk -F': ' '/Replica_SQL_Running:/{print $2}')
LAG=$(echo "$REP" | awk -F': ' '/Seconds_Behind_Source:/{print $2}')
[ "$IO" = "Yes" ] && ok "主从 IO 线程" "$IO" || bad "主从 IO 线程" "${IO:-读不到}"
[ "$SQL" = "Yes" ] && ok "主从 SQL 线程" "$SQL" || bad "主从 SQL 线程" "${SQL:-读不到}"
[ "${LAG:-999}" -le 60 ] 2>/dev/null && ok "主从延迟" "${LAG} 秒" || warn "主从延迟" "${LAG:-?} 秒"

QP=$(sshx 35 "redis-cli -a 'Redis@Course2026' PING 2>/dev/null | tail -1")
[ "$QP" = "PONG" ] && ok "Redis 连通" "PONG" || bad "Redis 连通" "${QP:-失败}"

RINFO=$(sshx 35 "redis-cli -a 'Redis@Course2026' INFO stats 2>/dev/null | grep -E '^keyspace_(hits|misses):'")
H=$(echo "$RINFO" | awk -F: '/^keyspace_hits:/{print $2+0}')
M=$(echo "$RINFO" | awk -F: '/^keyspace_misses:/{print $2+0}')
if [ $((H+M)) -gt 0 ]; then
  RATE=$(awk "BEGIN{printf \"%.1f\", $H*100/($H+$M)}")
  [ "${RATE%.*}" -ge 70 ] 2>/dev/null && ok "Redis 命中率" "${RATE}%" || warn "Redis 命中率" "${RATE}%"
else
  warn "Redis 命中率" "尚无流量"
fi

SQ=$(sshx 41 "sudo mysql --defaults-extra-file=/etc/mysql-monitor.cnf -N -e \"SHOW GLOBAL STATUS LIKE 'Slow_queries'\"" | awk '{print $2}')
[ "${SQ:-0}" -eq 0 ] && ok "慢查询（0.2s 阈值）" "0 条" || warn "慢查询（0.2s 阈值）" "${SQ} 条"
echo

echo "【3】资源"
d=$(df --output=pcent / | tail -1 | tr -dc '0-9')
if [ "${d:-0}" -ge 85 ]; then bad "edu-lb01 磁盘" "${d}%"; else ok "edu-lb01 磁盘" "${d}%"; fi
for ip in 31 32 33 35 41 42; do
  d=$(sshx "$ip" "df --output=pcent / | tail -1 | tr -dc '0-9'")
  h=$(sshx "$ip" "hostname -s")
  if [ "${d:-0}" -ge 85 ]; then bad "${h:-.$ip} 磁盘" "${d}%"; else ok "${h:-.$ip} 磁盘" "${d}%"; fi
done

LOAD=$(awk '{print $1}' /proc/loadavg)
awk "BEGIN{exit !($LOAD < 4)}" && ok "入口节点负载" "$LOAD" || warn "入口节点负载" "$LOAD"
echo

echo "【4】时间同步"
MAXDEV=$( { chronyc tracking 2>/dev/null | awk '/System time/{print $4}';
  for ip in 31 32 33 35 41 42; do
    sshx "$ip" "chronyc tracking 2>/dev/null | awk '/System time/{print \$4}'"
  done; } | sort -g | tail -1)
awk "BEGIN{exit !(${MAXDEV:-9} < 1)}" && ok "最大时间偏差" "${MAXDEV} 秒" || bad "最大时间偏差" "${MAXDEV} 秒"
echo

echo "【5】告警与备份"
AL=$(curl -s --max-time 4 http://127.0.0.1:8080/alerts.json 2>/dev/null | python3 -c "
import json,sys
try:
    d=json.load(sys.stdin); print(len(d.get('active',[])))
except Exception: print(-1)" 2>/dev/null)
[ "${AL:-(-1)}" = "0" ] && ok "看板活跃告警" "0 条" || warn "看板活跃告警" "${AL:-读不到} 条"

BK=$(sshx 41 "sudo ls -t /var/backups/mysql/*.sql.gz 2>/dev/null | head -1 | xargs -r sudo stat -c '%Y'")
if [ -n "$BK" ]; then
  AGE=$(( ( $(date +%s) - BK ) / 3600 ))
  [ "$AGE" -le 30 ] && ok "最近备份" "${AGE} 小时前" || warn "最近备份" "${AGE} 小时前"
else
  bad "最近备份" "没有备份文件"
fi

ERR=$(sshx 31 "sudo grep -c '\[error\]' /var/log/nginx/course_error.log 2>/dev/null | head -1")
ERR=${ERR:-0}
[ "${ERR:-0}" -eq 0 ] && ok "app01 Nginx 错误日志" "0 条" || warn "app01 Nginx 错误日志" "${ERR} 条"
echo

echo "================ 汇总 ================"
printf "  通过 %d 项   警告 %d 项   失败 %d 项\n" "$PASS" "$WARN" "$FAIL"
if [ "$FAIL" -eq 0 ]; then
  echo "  结论: 系统正常"
  exit 0
else
  echo "  结论: 存在 $FAIL 项异常，请按上面的红色项排查"
  exit 1
fi
