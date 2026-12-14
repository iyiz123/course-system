#!/bin/bash
# keepalived 状态变化记录：MASTER / BACKUP / FAULT
STATE="$1"
LOG=/var/log/keepalived-notify.log
VIP=192.168.200.20
HOST=$(hostname)
TS=$(date '+%F %T')
case "$STATE" in
    master) MSG="成为 MASTER，持有 VIP $VIP" ;;
    backup) MSG="切换为 BACKUP，释放 VIP $VIP" ;;
    fault)  MSG="进入 FAULT（haproxy 探活连续失败）" ;;
    *)      MSG="未知状态 $STATE" ;;
esac
echo "$TS $HOST $MSG" >> "$LOG"
# 只保留最近 500 行，避免长期运行后无限增长
tail -n 500 "$LOG" > "$LOG.tmp" 2>/dev/null && mv "$LOG.tmp" "$LOG"
exit 0
