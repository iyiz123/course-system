# 教务选课系统 · 高可用部署与弹性运维

> openEuler 24.03 LTS 上的「教务选课系统上线与弹性运维」实践项目。
> 9 台虚拟机组成双活入口、三台应用、主从数据库与 Redis 缓存的完整链路，
> 在提供三角色业务的同时，完成了限流排队、缓存击穿防护、主从切换与脚本化自愈。

详细选型与各层组件说明见 [docs/tech-stack.md](docs/tech-stack.md)。

## 功能

- **学生端**：浏览 200 门课程、搜索/筛选、选课（余量控制 + 冲突检测 + 学分上限）、退课、我的课表、成绩查看、改密码、自助注册
- **教师端**：工作台（名下课程与选课人次）、查看名单、录入/修改成绩（0–100 校验）、导出成绩 CSV（带 BOM）
- **管理员端**：数据概览、课程管理（增删改，容量不能小于已选人数）、用户管理（学生/教师/管理员增删改与重置密码）、三个角色各司其职
- **通用**：登录限流（5 次失败锁 5 分钟）、会话安全、统一错误页、移动端适配、可访问性标签

## 架构

```
                  VIP 192.168.200.20
              ┌─────────┴─────────┐
     edu-lb01 (MASTER)       edu-lb02 (BACKUP)
     HAProxy 3.0.11          HAProxy 3.0.11
     keepalived 2.2.8        keepalived 2.2.8
              └─────────┬─────────┘
              ┌─────────┼─────────┐
        edu-app01   edu-app02   edu-app03
        Nginx 1.24 + PHP 8.3 FPM + phpredis
              └─────────┬─────────┘
           ┌────────────┼────────────┐
     edu-cache01    edu-db01      edu-db02
     Redis 7.2.14   MySQL 8.0.46  MySQL 8.0.46
                    (主)          (从 · GTID)
```

| 主机 | IP | 角色 | 组件 |
|---|---|---|---|
| edu-lb01 | 192.168.200.21 | 入口·主（持有 VIP） | HAProxy 3.0.11 / keepalived 2.2.8 / 运维中心 |
| edu-lb02 | 192.168.200.22 | 入口·备（待命） | HAProxy 3.0.11 / keepalived 2.2.8 |
| edu-app01 | 192.168.200.31 | 应用·主 | Nginx 1.24.0 / PHP 8.3.31-FPM / phpredis |
| edu-app02 | 192.168.200.32 | 应用 | 同上 |
| edu-app03 | 192.168.200.33 | 应用（灰度） | 同上 |
| edu-cache01 | 192.168.200.35 | 缓存 | Redis 7.2.14（1 GB 上限 / allkeys-lru） |
| edu-db01 | 192.168.200.41 | 数据库·主 | MySQL 8.0.46（GTID 复制源） |
| edu-db02 | 192.168.200.42 | 数据库·从 | MySQL 8.0.46（复制副本） |
| edu-client | 192.168.200.201 | 压测机 | wrk 4.2.0 / curl |

## 技术栈

| 层 | 技术 | 作用 |
|---|---|---|
| 接入 | HAProxy 3.0.11 | 七层负载均衡、健康检查、会话粘性、HTTPS 终止、限流（20000 并发）/ 重试 / 优雅摘除 |
| 接入 | keepalived 2.2.8 | 单播 VRRP 维护 VIP 主备，实测切换 0.28 秒 |
| 应用 | Nginx 1.24.0 | 静态资源、PHP-FPM 反向代理、`fastcgi_cache` + `fastcgi_cache_lock` 两级缓存第一级 |
| 应用 | PHP 8.3.31 + PHP-FPM | 业务接口，`pm = dynamic`，`opcache` |
| 应用 | phpredis | 访问 Redis 缓存层 |
| 数据 | MySQL 8.0.46（主从 + GTID） | 业务数据、读从库、`db-failover/failback` 切换脚本 |
| 数据 | Redis 7.2.14 | 第二级缓存、登录限流计数、排行榜、互斥锁 |
| 系统 | openEuler 24.03 LTS SP4 | 9 台虚拟机操作系统 |
| 运维 | systemd | 服务拉起（`Restart=always`）、定时器、drop-in |
| 运维 | 自愈脚本 course-guard.sh | 每 60 秒巡检并自动修复（服务、权限、目录、会话、备份、磁盘…约 40 项） |
| 运维 | 看板 collect.py / index.html | lb01:8080 中文运维中心，9 节点健康矩阵、告警与自愈记录 |
| 运维 | Python 3 + PyMySQL/SSH | 指标采集 |
| 运维 | course-audit.sh / course-check.sh | 全站只读审计（177 项）与一键体检（22 项） |
| 运维 | logrotate / cron / chrony / firewalld / SELinux | 日志保留 10 天、备份定时、时钟同步、防火墙、安全基线 |

## 目录结构

```
.
├── index.html / login.html / register.html / ...   # 前端页面（原生 JS + CSS）
├── api/                                            # 24 个 PHP 接口
├── assets/                                         # app.css / common.js
├── inc/                                            # config.php / db.php / cache.php / admit.php
├── error/                                          # 404 / 500 / 502 统一错误页
├── tests/smoke.php                                 # 冒烟测试（PHP CLI + curl）
├── ops/                                            # 运维脚本（自愈、审计、体检、切换）
│   └── dashboard/                                  # 运维中心采集脚本与页面
└── config/                                         # 关键配置样本
    ├── haproxy/ keepalived/ nginx/ php-fpm/
    ├── mysql/ (schema, mysql-backup.sh) logrotate/ systemd/
```

## 部署顺序

1. **网络与基础**：9 台节点固定 IP、hosts、时间同步（chrony）
2. **数据层**：MySQL 主从（GTID 复制）、建库建表、Redis
3. **应用层**：Nginx + PHP-FPM + phpredis，部署 `/var/www/course`
4. **入口层**：HAProxy 3 台 app 后端、TLS、会话粘性；keepalived 双活 VIP
5. **运维层**：course-guard 自愈、看板、备份定时、logrotate、course-audit

业务入口：`https://edu.course.local`（需在 hosts 配 `192.168.200.21 edu.course.local`）；
绕过入口的自签证书直连：`http://192.168.200.31/`。
运维中心：`http://192.168.200.21:8080/`；HAProxy 统计：`http://192.168.200.21:8404/stats`。

## 演示账号（仅限实验环境）

| 角色 | 账号 | 密码 |
|---|---|---|
| 学生 | `20260001` | `Stu@2026` |
| 教师 | `t1001` | `Teach@2026` |
| 管理员 | `admin` | `Admin@2026` |

> ⚠️ 仓库内的所有口令、TLS 私钥与密钥均为 openEuler 课程实验环境的一次性演示值，
> 公网部署请务必全部替换。

## 开发说明

- 前端：原生 JS + fetch，无构建步骤；样式集中在 `assets/app.css`，设计令牌 `#2563EB` 主色、`#F7F8FA` 背景、12px 圆角。
- 后端：每个 `api/*.php` 独立可运行，统一 `require ../inc/db.php`、`require ../inc/cache.php`。
- 缓存：`inc/cache.php` 的 `cache_remember()` 先查 Redis，未命中时用 `SET NX EX 3` 抢互斥锁重建，防击穿；Nginx 层对只读接口 `courses.php` / `capacity.php` 开 `fastcgi_cache`（60s）。
- 选课：`api/enroll.php` 事务内锁定课程行，校验余量、冲突与学分上限，更新 `enrolled` 与 `enroll` 记录，失败 `rollBack`。
- 测试：在任意 app 节点 `sudo -u nginx php /var/www/course/tests/smoke.php`。

## 许可

课程实验项目，仅用于教学与演示。
