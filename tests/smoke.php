<?php
/**
 * 教务选课系统 · 冒烟测试
 *
 * 用法（在任意 app 节点上）：
 *     sudo -u nginx php /var/www/course/tests/smoke.php
 *     sudo -u nginx php /var/www/course/tests/smoke.php --verbose
 *
 * 只依赖 PHP CLI + curl 扩展，不需要 PHPUnit。
 * 退出码：0 全部通过，1 有失败项。
 */

declare(strict_types=1);

$VERBOSE = in_array('--verbose', $argv, true);
$BASE    = getenv('BASE_URL') ?: 'http://127.0.0.1';
$DB      = ['host' => '192.168.200.41', 'name' => 'course_db', 'user' => 'app', 'pass' => 'App@Course2026'];
$REDIS   = ['host' => '192.168.200.35', 'pass' => 'Redis@Course2026'];
$STRESS  = '7ed373a497b428debc5e1a77cc534252';

$pass = 0;
$fail = 0;
$fails = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $fails, $VERBOSE;
    if ($cond) {
        $pass++;
        if ($VERBOSE) printf("  \033[32m✓\033[0m %s\n", $name);
    } else {
        $fail++;
        $fails[] = $name . ($detail !== '' ? "  ($detail)" : '');
        printf("  \033[31m✗\033[0m %s%s\n", $name, $detail !== '' ? "  ($detail)" : '');
    }
}

function http(string $url, array $opt = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => $opt['headers'] ?? [],
    ]);
    if (isset($opt['method'])) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $opt['method']);
    }
    if (isset($opt['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opt['body']);
    }
    if (isset($opt['cookies'])) {
        curl_setopt($ch, CURLOPT_COOKIE, $opt['cookies']);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body === false ? '' : $body];
}

echo "\n教务选课系统 · 冒烟测试\n";
echo str_repeat('─', 54) . "\n";

/* ---------- 1. 数据库与缓存 ---------- */
echo "\n[1] 数据层\n";
try {
    $pdo = new PDO(
        "mysql:host={$DB['host']};dbname={$DB['name']};charset=utf8mb4",
        $DB['user'], $DB['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    ok('MySQL 连接', true);
    $n = (int)$pdo->query('SELECT COUNT(*) FROM course')->fetchColumn();
    ok('course 表有数据', $n > 0, "course=$n");
    $n2 = (int)$pdo->query('SELECT COUNT(*) FROM enroll')->fetchColumn();
    ok('enroll 表有数据', $n2 > 0, "enroll=$n2");
    $n3 = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    ok('users 表有数据', $n3 > 0, "users=$n3");
} catch (Throwable $e) {
    ok('MySQL 连接', false, $e->getMessage());
}

$rp = @fsockopen($REDIS['host'], 6379, $errno, $errstr, 3);
if ($rp) {
    fclose($rp);
    ok('Redis 端口可达', true);
} else {
    ok('Redis 端口可达', false, $errstr ?: 'connection refused');
}

/* ---------- 2. 页面 ---------- */
echo "\n[2] 静态页面\n";
$pages = [
    '/login.html', '/register.html', '/student.html', '/course.html', '/my.html',
    '/teacher.html', '/admin.html', '/admin-users.html', '/admin-stats.html',
    '/password.html', '/queue.html', '/index.html',
];
foreach ($pages as $p) {
    $r = http($BASE . $p);
    ok("GET $p", $r['code'] === 200, 'HTTP ' . $r['code']);
}

/* ---------- 3. 只读接口 ---------- */
echo "\n[3] 只读接口\n";
$r = http($BASE . '/api/course-list?page=1&size=5');
$j = json_decode($r['body'], true);
ok('course-list 返回 JSON', $r['code'] === 200 && is_array($j), 'HTTP ' . $r['code']);
ok('course-list 有 items', isset($j['items']) && is_array($j['items']) && count($j['items']) > 0);

$r = http($BASE . '/api/course-detail?id=1001');
$j = json_decode($r['body'], true);
ok('course-detail 返回课程', $r['code'] === 200 && ($j['item']['course_id'] ?? 0) === 1001);
ok('course-detail 含教师信息', isset($j['item']['tname'], $j['item']['dept']));

$r = http($BASE . '/health.php');
$j = json_decode($r['body'], true);
ok('health.php 正常', $r['code'] === 200 && ($j['status'] ?? '') === 'ok');

/* ---------- 4. 登录与权限 ---------- */
echo "\n[4] 登录与权限\n";
$r = http($BASE . '/api/login', [
    'method'  => 'POST',
    'headers' => ['Content-Type: application/json'],
    'body'    => json_encode(['username' => 'admin', 'password' => 'Admin@2026']),
]);
$j = json_decode($r['body'], true);
ok('管理员登录', $r['code'] === 200 && ($j['role'] ?? '') === 'admin');

$r = http($BASE . '/api/login', [
    'method'  => 'POST',
    'headers' => ['Content-Type: application/json'],
    'body'    => json_encode(['username' => 'admin', 'password' => 'wrong-password']),
]);
ok('错误密码被拒', $r['code'] === 401 || $r['code'] === 429, 'HTTP ' . $r['code']);

$r = http($BASE . '/api/enroll', [
    'method'  => 'POST',
    'headers' => ['Content-Type: application/json'],
    'body'    => json_encode(['student_id' => '20260001', 'course_id' => 1001]),
]);
ok('未登录选课被拒', $r['code'] === 401, 'HTTP ' . $r['code']);

$r = http($BASE . '/api/enroll', [
    'method'  => 'POST',
    'headers' => ['Content-Type: application/json', 'X-Stress-Key: ' . $STRESS],
    'body'    => json_encode(['student_id' => '20260001', 'course_id' => 1001]),
]);
ok('压测通道可进业务', in_array($r['code'], [200, 409], true), 'HTTP ' . $r['code']);

/* ---------- 5. 安全响应头与静态缓存 ---------- */
echo "\n[5] 响应头与缓存\n";
$ch = curl_init($BASE . '/login.html');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$raw = (string)curl_exec($ch);
curl_close($ch);
$head = strtolower($raw);
ok('X-Frame-Options 存在', str_contains($head, 'x-frame-options'));
ok('X-Content-Type-Options 存在', str_contains($head, 'x-content-type-options'));
ok('HTML 不被长缓存', str_contains($head, 'no-cache') || str_contains($head, 'max-age=0'));

$ch = curl_init($BASE . '/assets/app.css');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$raw = (string)curl_exec($ch);
curl_close($ch);
ok('CSS 有长缓存', str_contains(strtolower($raw), 'max-age=604800'));

/* ---------- 汇总 ---------- */
echo "\n" . str_repeat('─', 54) . "\n";
printf("  通过 %d 项，失败 %d 项\n", $pass, $fail);
if ($fail > 0) {
    echo "\n  失败明细：\n";
    foreach ($fails as $f) {
        echo "    - $f\n";
    }
}
echo "\n";
exit($fail > 0 ? 1 : 0);
