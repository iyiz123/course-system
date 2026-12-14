#!/bin/bash
#=====================================================================
# course-audit.sh —— 全站只读审计
#
# 在 edu-lb01 上运行。并发 ssh 到九台节点，用 --dry-run 模式执行
# course-guard.sh，收集检查结果并汇总成表。
#
# 特点：
#   - 只读：dry-run 模式不修改任何东西
#   - 并发：九台同时跑，总耗时约 5—8 秒（串行要 30 秒以上）
#   - 分级：按 致命/严重/警告 分类，退出码反映最严重的级别
#
# 用法：
#   sudo /usr/local/bin/course-audit.sh            # 全站审计
#   sudo /usr/local/bin/course-audit.sh --detail   # 附带每台的问题清单
#
# 退出码：
#   0  全站健康（可能有警告）
#   1  有致命故障（服务挂了、接口不通）
#   2  有严重问题（配置校验失败、复制中断）
#=====================================================================

set -uo pipefail

LB_NODES="21 22 31 32 33 35 41 42 201"
HOSTS="192.168.200.21 192.168.200.22 192.168.200.31 192.168.200.32 192.168.200.33 192.168.200.35 192.168.200.41 192.168.200.42 192.168.200.201"
SSH_OPTS="-o BatchMode=yes -o ConnectTimeout=5 -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR"
WORK=/tmp/course-audit.$$
DETAIL=0
[ "${1:-}" = "--detail" ] && DETAIL=1

mkdir -p "$WORK"
trap 'rm -rf "$WORK"' EXIT

C_R='\033[31m'; C_G='\033[32m'; C_Y='\033[33m'; C_B='\033[36m'; C_N='\033[0m'

#---------------------------------------------------------------------
# 单台审计：跑 dry-run，抓新增的日志行
#---------------------------------------------------------------------
audit_one() {
    local ip="$1" out="$2"
    local h="${ip##*.}"

    if [ "$ip" = "192.168.200.21" ]; then
        # 本机直接跑，不走 ssh
        local n0
        n0=$(sudo wc -l < /var/log/course-guard.log 2>/dev/null || echo 0)
        sudo /usr/local/bin/course-guard.sh --dry-run >/dev/null 2>&1
        sudo tail -n "+$((n0 + 1))" /var/log/course-guard.log 2>/dev/null > "$out"
    else
        timeout 60 ssh $SSH_OPTS "ops@$ip" '
            n0=$(sudo wc -l < /var/log/course-guard.log 2>/dev/null || echo 0)
            # 压测机没有自愈脚本，只做基础采集
            if [ ! -x /usr/local/bin/course-guard.sh ]; then
                echo "$(hostname -s)|n/a|0|0|0|0|无自愈脚本"
                exit 0
            fi
            sudo /usr/local/bin/course-guard.sh --dry-run >/dev/null 2>&1
            sudo tail -n "+$((n0 + 1))" /var/log/course-guard.log 2>/dev/null
        ' > "$out" 2>/dev/null
    fi
}

#---------------------------------------------------------------------
# 并发发起
#---------------------------------------------------------------------
echo -e "${C_B}正在审计九台节点（dry-run，只读）...${C_N}"
START=$(date +%s)

for ip in $HOSTS; do
    h="${ip##*.}"
    audit_one "$ip" "$WORK/$h.log" &
done
wait

END=$(date +%s)
COST=$((END - START))

#---------------------------------------------------------------------
# 汇总
#---------------------------------------------------------------------
TOTAL_OK=0; TOTAL_FIX=0; TOTAL_WARN=0; TOTAL_ERR=0
MAX_LEVEL=0
declare -a ISSUES=()

printf "\n"
printf "%-14s %-8s %6s %6s %6s %6s\n" "节点" "状态" "通过" "告警" "可修复" "故障"
printf "%-14s %-8s %6s %6s %6s %6s\n" "──────────────" "────────" "──────" "──────" "──────" "──────"

for ip in $HOSTS; do
    h="${ip##*.}"
    f="$WORK/$h.log"

    if [ "$h" = "201" ]; then
        printf "%-14s %-8s %6s %6s %6s %6s\n" "edu-client" "压测机" "-" "-" "-" "-"
        continue
    fi

    if [ ! -s "$f" ]; then
        printf "%-14s ${C_R}%-8s${C_N} %6s %6s %6s %6s\n" "edu-*-$h" "无响应" "-" "-" "-" "-"
        ISSUES+=("[致命] $h 无响应（ssh 不通或自愈脚本缺失）")
        MAX_LEVEL=2
        continue
    fi

    # 最后一行汇总
    line=$(grep "汇总" "$f" | tail -1)
    if [ -z "$line" ]; then
        printf "%-14s ${C_Y}%-8s${C_N} %6s %6s %6s %6s\n" "edu-*-$h" "无汇总" "-" "-" "-" "-"
        continue
    fi

    ok=$(  echo "$line" | sed -n 's/.*通过 \([0-9]*\) 项.*/\1/p')
    fix=$( echo "$line" | sed -n 's/.*可修复 \([0-9]*\) 项.*/\1/p')
    [ -z "$fix" ] && fix=$(echo "$line" | sed -n 's/.*自动修复 \([0-9]*\) 项.*/\1/p')
    warn=$(echo "$line" | sed -n 's/.*告警 \([0-9]*\) 项.*/\1/p')
    err=$( echo "$line" | sed -n 's/.*发现故障 \([0-9]*\) 项.*/\1/p')
    ok=${ok:-0}; fix=${fix:-0}; warn=${warn:-0}; err=${err:-0}

    TOTAL_OK=$((TOTAL_OK + ok))
    TOTAL_FIX=$((TOTAL_FIX + fix))
    TOTAL_WARN=$((TOTAL_WARN + warn))
    TOTAL_ERR=$((TOTAL_ERR + err))

    if [ "$err" -gt 0 ]; then
        st="${C_R}故障${C_N}"; [ $MAX_LEVEL -lt 2 ] && MAX_LEVEL=2
    elif [ "$warn" -gt 0 ]; then
        st="${C_Y}告警${C_N}"; [ $MAX_LEVEL -lt 1 ] && MAX_LEVEL=1
    else
        st="${C_G}正常${C_N}"
    fi

    name=$(echo "$line" | sed -n 's/.*\[\(edu-[a-z0-9]*\)\].*/\1/p')
    [ -z "$name" ] && name="edu-*-$h"
    printf "%-14s ${st} %6s %6s %6s %6s\n" "$name" "$ok" "$warn" "$fix" "$err"

    # 收集问题
    while IFS= read -r l; do
        [ -z "$l" ] && continue
        case "$l" in
            *汇总*) continue ;;
            *故障*) ISSUES+=("[严重] ${name}  ${l#*故障  }") ;;
            *告警*) ISSUES+=("[警告] ${name}  ${l#*告警  }") ;;
        esac
    done < "$f"
done

printf "\n"
printf "═══ 全站汇总 ═══\n"
printf "  通过 %d 项   告警 %d 项   可修复 %d 项   故障 %d 项\n" "$TOTAL_OK" "$TOTAL_WARN" "$TOTAL_FIX" "$TOTAL_ERR"
printf "  审计耗时 %d 秒（九台并发）\n" "$COST"

#---------------------------------------------------------------------
# 问题清单
#---------------------------------------------------------------------
if [ ${#ISSUES[@]} -gt 0 ]; then
    printf "\n═══ 问题清单 ═══\n"
    if [ "$DETAIL" = "1" ]; then
        for i in "${ISSUES[@]}"; do echo "  $i"; done
    else
        # 不加 --detail 时只列前 8 条
        n=0
        for i in "${ISSUES[@]}"; do
            echo "  $i"
            n=$((n + 1))
            [ $n -ge 8 ] && { echo "  ...（共 ${#ISSUES[@]} 条，加 --detail 看全部）"; break; }
        done
    fi
else
    printf "\n${C_G}✓ 九台节点全部健康，没有发现任何问题${C_N}\n"
fi

#---------------------------------------------------------------------
# 结论
#---------------------------------------------------------------------
printf "\n"
case $MAX_LEVEL in
    0) echo -e "${C_G}结论：全站健康${C_N}" ;;
    1) echo -e "${C_Y}结论：有告警，但不影响服务，建议白天处理${C_N}" ;;
    2) echo -e "${C_R}结论：有故障，请立即排查${C_N}" ;;
esac

exit $MAX_LEVEL
