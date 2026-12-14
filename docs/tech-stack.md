# 技术栈清单与选型说明

## 总览

| # | 技术 | 版本 | 部署节点 | 作用 |
|---|---|---|---|---|
| 1 | HAProxy | 3.0.11 | edu-lb01、edu-lb02 | 七层负载均衡、健康检查、会话粘性、HTTPS 终止、限流与重试 |
| 2 | keepalived | 2.2.8 | edu-lb01、edu-lb02 | 单播 VRRP 维护 VIP 192.168.200.20，主备切换 0.28 秒 |
| 3 | Nginx | 1.24.0 | edu-app01~03 | 静态资源、PHP-FPM 反向代理、`fastcgi_cache` 一级缓存 |
| 4 | PHP + PHP-FPM | 8.3.31 | edu-app01~03 | 业务接口，`pm = dynamic`，`opcache` |
| 5 | phpredis | 6.0.2 | edu-app01~03 | 访问 Redis 缓存 |
| 6 | MySQL | 8.0.46 | edu-db01（主）、edu-db02（从） | 业务数据、GTID 主从复制、读写分离 |
| 7 | Redis | 7.2.14 | edu-cache01 | 二级缓存、登录限流、互斥锁、排行榜 |
| 8 | openEuler | 24.03 LTS SP4 | 全部 9 台 | 操作系统 |
| 9 | systemd | 系统自带 | 全部 9 台 | 服务拉起 `Restart=always`、定时器、drop-in |
| 10 | Bash | 系统自带 | lb01 / db01 / 各节点 | 自愈、审计、体检、主从切换脚本 |
| 11 | Python 3 | 3.x | edu-lb01 | 运维中心指标采集（SSH 远程执行 + HTTP 汇总） |
| 12 | chrony | 系统自带 | 全部 9 台 | 时间同步 |
| 13 | firewalld | 系统自带 | 全部 9 台 | 防火墙 |
| 14 | SELinux | 系统自带 | 全部 9 台 | 安全基线（Permissive） |
| 15 | logrotate | 系统自带 | app / lb / db / cache | 日志保留 10 天、压缩、轮转 |
| 16 | wrk | 4.2.0 | edu-client | 压测工具 |

## 接入层

**HAProxy 3.0.11**：`maxconn 20000`、`nbthread 2`，前端 80/443 与 8404 统计页；
`be_app` 三台后端 `cookie a/b/c` + `cookie SERVERID insert indirect` 做会话粘性，
`option httpchk GET /health.php` 健康检查（`inter 1s fall 2 rise 2`）；
`http-response set-header Strict-Transport-Security "max-age=31536000"`。
TLS 自签证书 `/etc/haproxy/certs/edu.pem`（600 权限）。

**keepalived 2.2.8**：单播 VRRP（`unicast_src_ip` + `unicast_peer`），
`virtual_router_id 51`，`chk_haproxy`（`killall -0 haproxy`，`interval 2`），
lb01 `state MASTER / priority 100`，lb02 `state BACKUP / priority 90`。

## 应用层

**Nginx 1.24.0**：`worker_connections 4096`、`worker_rlimit_nofile 65535`、gzip；
`location ~ ^/api/(courses|capacity)\.php$` 开 `fastcgi_cache course_cache`（60s）
与 `fastcgi_cache_lock on`；其余 PHP `fastcgi_cache off`；
隐藏文件 `location ~ /\.(git|svn|env|...` deny；`error_page 404 /error/404.html` 等。

**PHP 8.3.31-FPM**：`pm = dynamic`、`start_servers 20 / min_spare 10 / max_spare 20 / max_children 30`、
`request_terminate_timeout 30s`、`listen.backlog 1024`、`user/group = nginx`；
`session.cookie_httponly=1`、`cookie_samesite=Lax`、`use_strict_mode=1`、`gc_maxlifetime=7200`；
opcache 开启。

**phpredis 6.0.2**：`inc/cache.php` 的 `cache_remember()` 用 `SET NX EX 3` 抢互斥锁防击穿。

## 数据层

**MySQL 8.0.46**：GTID 主从复制（`enforce_gtid_consistency` / `gtid_mode=ON`），
`buf_MB 1024`、`max_conn 1000`、`flush_trx 2`、`slow 1`、`long_s 0.2`；
故障切换由 `/usr/local/bin/db-failover.sh`（提升从库、补写入权限、改 config、清缓存、验证）与 `db-failback.sh` 完成。

**Redis 7.2.14**：`maxmemory 1gb`、`maxmemory_policy allkeys-lru`、`appendonly yes`、`bind 192.168.200.35`；
缓存键 `course:list:*`、`course:detail:*`，登录限流 `login:fail:<md5>`。

## 系统与运维层

- **systemd**：`Restart=always`、`RestartSec=3`、`LimitNOFILE=65535` drop-in；
  `course-guard.timer`（60 秒）、`dashboard-collect.timer`（60 秒）、`dashboard-web.service`（8080）。
- **自愈脚本** `course-guard.sh`：按主机名分角色（lb / app / cache / db），
  服务不在重启、`/run/haproxy` 重建、证书 600、会话目录 1777、主从 `START REPLICA`、
  备份超 26 小时重跑、磁盘 >85% 清缓存 + logrotate、swap 回收等约 40 项检查；
  `LOG=/var/log/course-guard.log`、`MAX_RESTART=3` / `WINDOW=600` 熔断。
- **运维中心** `collect.py`：SSH 采集 9 台节点的服务状态、VIP 归属、HAProxy 请求数、
  Redis 命中率、MySQL 查询数与复制延迟；15 秒刷新页面，告警分级 P1/P2/P3。
- **审计与体检**：`course-audit.sh`（9 台并发，`--dry-run` 只读，177 项）；
  `course-check.sh`（22 项一键体检，带颜色与退出码）。
- **备份**：`/usr/local/bin/mysql-backup.sh`（mysqldump + gzip + 校验 + 保留 7 天），cron `30 2 * * *`。
- **日志**：`/etc/logrotate.d/course`，保留 10 天，nginx `USR1`、php-fpm `copytruncate`。
- **时间**：lb01 上游 `ntp.aliyun.com`，其余节点指向 `192.168.200.21`。

## 为什么没有用

| 备选 | 不用它的原因 |
|---|---|
| Nginx 直接做负载均衡 | 需要 keepalived 做 VIP，HAProxy 的健康检查和统计更直观 |
| MySQL Group Replication / InnoDB Cluster | 8.0.46 企业级部署复杂度高，主从 + 脚本切换已满足教学场景 |
| Redis Cluster | 单实例 1 GB 足够，Cluster 增加运维复杂度 |
| Kubernetes | 9 台虚拟机规模不需要编排，paas 层学习成本远大于收益 |
| Vue / React | 8 个页面原生 JS 足够，无构建依赖便于现场排障 |
| 连接池中间件 | 应用层短连接 + php-fpm 进程池已够用，MySQL 1000 连接余量充足 |
