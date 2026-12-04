<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

function cache(): Redis {
    static $r = null;
    if ($r === null) {
        $c = cfg('redis');
        $r = new Redis();
        $r->connect($c['host'], (int)$c['port'], 1.0);
        $r->auth($c['pass']);
        $r->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_JSON);
    }
    return $r;
}

function cache_remember(string $key, int $ttl, callable $loader) {
    $GLOBALS['CACHE_STATE'] = 'MISS';
    if (!cfg('cache_enable')) {
        $GLOBALS['CACHE_STATE'] = 'OFF';
        return $loader();
    }
    try {
        $v = cache()->get($key);
        if ($v !== false) { $GLOBALS['CACHE_STATE'] = 'HIT'; return $v; }
    } catch (Throwable $e) {
        $GLOBALS['CACHE_STATE'] = 'ERROR';
        return $loader();
    }

    $lockKey = 'lock:' . $key;
    $got = false;
    try { $got = (bool)cache()->set($lockKey, '1', ['nx', 'ex' => 3]); }
    catch (Throwable $e) { $got = false; }

    if ($got) {
        try {
            $v = $loader();
            cache()->setex($key, $ttl + random_int(0, 30), $v);
            return $v;
        } finally {
            try { cache()->del($lockKey); } catch (Throwable $e) {}
        }
    }
    usleep(30000);
    try {
        $v = cache()->get($key);
        if ($v !== false) { $GLOBALS['CACHE_STATE'] = 'HIT'; return $v; }
    } catch (Throwable $e) {}
    return $loader();
}
