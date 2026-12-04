<?php
declare(strict_types=1);

/**
 * 固定窗口限速：同一时间窗内最多 $limit 次。
 * key 带窗口序号，过期时间给 2 秒，天然自动清理。
 */
function admit_allow(string $bucket, int $limit = 200, int $windowMs = 1000): bool
{
    if (!function_exists('cache')) {
        require_once __DIR__ . '/cache.php';
    }
    $r = cache();
    if (!$r) {
        return true;              // Redis 不可用时不限流，优先保可用
    }
    $win = (int)floor(microtime(true) * 1000 / $windowMs);
    $key = "admit:{$bucket}:{$win}";
    $n   = (int)$r->incr($key);
    if ($n === 1) {
        $r->expire($key, max(2, (int)ceil($windowMs / 1000) + 1));
    }
    return $n <= $limit;
}
